<?php

declare(strict_types=1);

namespace SqlSemantics\Platform\Sqlite\Lowering\Binder;

use function array_map;
use function array_values;
use function count;

use SqlSemantics\Binding\CteDefinition;
use SqlSemantics\Binding\Field;
use SqlSemantics\Binding\TableResolutionKind;
use SqlSemantics\Nullability;
use SqlSemantics\Platform\Sqlite\Lowering\NameCodec;
use SqlSemantics\Schema\Catalog;
use SqlSemantics\Span;
use SqlSemantics\TypeCategory;
use SqlSemantics\TypeHint;

/**
 * Lexical binding scope holding the schema catalog, visible CTEs, visible FROM relations, and outer subquery scope.
 *
 * @visibility SqlSemantics\Platform\Sqlite\Lowering
 */
final class Scope
{
    /**
     * Creates a lexical scope for SQLite name binding.
     *
     * @param array<string, CteDefinition> $ctes
     * @param list<VisibleRelation> $relations
     */
    public function __construct(
        public readonly Catalog $catalog,
        public readonly array $ctes = [],
        public readonly array $relations = [],
        public readonly ?self $parent = null,
        public readonly ?int $id = null,
    ) {
    }

    /**
     * Returns a new scope with an additional CTE visible by normalized name.
     */
    public function withCte(CteDefinition $cte): self
    {
        $ctes = $this->ctes;
        $ctes[NameCodec::normalize($cte->name)] = $cte;

        return new self($this->catalog, $ctes, $this->relations, $this->parent, $this->id);
    }

    /**
     * Returns a new scope with an additional visible relation.
     */
    public function withRelation(VisibleRelation $relation): self
    {
        $relations = $this->relations;
        $relations[] = $relation;

        return new self($this->catalog, $this->ctes, $relations, $this->parent, $this->id);
    }

    /**
     * Returns a new scope with all currently visible relations marked nullable (for RIGHT/FULL joins).
     */
    public function withAllRelationsNullable(): self
    {
        return new self(
            $this->catalog,
            $this->ctes,
            array_map(static fn (VisibleRelation $rel): VisibleRelation => $rel->asNullable(), $this->relations),
            $this->parent,
            $this->id,
        );
    }

    /**
     * Creates a child scope for a subquery that inherits catalog and CTEs and keeps this scope as outer parent.
     */
    public function child(?int $id = null): self
    {
        return new self($this->catalog, $this->ctes, [], $this, $id ?? $this->id);
    }

    /**
     * Creates a detached scope for a non-LATERAL derived table in FROM (inherits catalog and CTEs only, no sibling or outer relations).
     */
    public function detached(?int $id = null): self
    {
        return new self($this->catalog, $this->ctes, [], null, $id ?? $this->id);
    }

    /**
     * Returns a copy with coalesced columns hidden on all relations added at or after `$fromIndex`.
     *
     * @param list<string> $columns
     */
    public function hideColumnsFrom(int $fromIndex, array $columns): self
    {
        if ($columns === [] || $fromIndex >= count($this->relations)) {
            return $this;
        }
        $relations = $this->relations;
        for ($i = $fromIndex, $n = count($relations); $i < $n; ++$i) {
            $relations[$i] = $relations[$i]->withHiddenColumns($columns);
        }

        return new self($this->catalog, $this->ctes, array_values($relations), $this->parent, $this->id);
    }

    /**
     * Returns a copy of this scope tagged with `$id`.
     */
    public function withId(?int $id): self
    {
        return new self($this->catalog, $this->ctes, $this->relations, $this->parent, $id);
    }

    /**
     * Looks up a CTE by name in this scope.
     */
    public function findCte(string $name): ?CteDefinition
    {
        return $this->ctes[NameCodec::normalize($name)] ?? null;
    }

    /**
     * Reports whether a relation alias is already bound in the current FROM clause.
     */
    public function hasLocalAlias(string $alias): bool
    {
        $key = NameCodec::normalize($alias);
        foreach ($this->relations as $rel) {
            if (NameCodec::normalize($rel->alias) === $key) {
                return true;
            }
        }

        return false;
    }

    /**
     * Resolves a qualifier (`t` in `t.col`, or `s.t` in `s.t.col`) in this scope or enclosing correlated scopes.
     *
     * @param string|null $schema Schema named before the qualifier, or null when the reference names none
     * @return array{VisibleRelation, bool}|null `[relation, isOuter]`
     */
    public function findQualifier(string $qualifier, ?string $schema = null): ?array
    {
        $key = NameCodec::normalize($qualifier);
        foreach ($this->relations as $rel) {
            if (NameCodec::normalize($rel->alias) === $key && ($schema === null || $this->inSchema($rel, $schema))) {
                return [$rel, false];
            }
        }
        if ($this->parent !== null) {
            $outer = $this->parent->findQualifier($qualifier, $schema);
            if ($outer !== null) {
                return [$outer[0], true];
            }
        }

        return null;
    }

    /**
     * Answers whether a schema-qualified reference (`s.t.col`) can name a relation.
     *
     * SQLite matches a table, aliased or not, in the schema it belongs to (its own qualifier, else the schema its
     * declaration lives in), comparing names case-insensitively: `main.users.id` and `main.u.id` name
     * `FROM users u`, while a CTE or a derived table cannot be named with a schema. A table whose schema is not
     * known is accepted.
     */
    public function inSchema(VisibleRelation $rel, string $schema): bool
    {
        $ref = $rel->tableRef;
        if ($ref === null || $ref->resolution === TableResolutionKind::CommonTable) {
            return false;
        }
        $relSchema = $ref->name->schema ?? $ref->declaration?->name->schema ?? ($ref->declaration !== null ? $this->catalog->defaultSchema : null);

        return $relSchema === null || NameCodec::normalize($relSchema) === NameCodec::normalize($schema);
    }

    /**
     * Looks up an unqualified column name across all visible relations in the current scope, then outer scopes.
     *
     * @return array{status: 'unique'|'ambiguous'|'missing'|'open', relation: ?VisibleRelation, field: ?Field, outer: bool}
     */
    public function resolveUnqualifiedColumn(string $name, bool $isOuter = false): array
    {
        $matches = [];
        $hasIncomplete = false;
        foreach ($this->relations as $rel) {
            if ($rel->qualifiedOnly || $rel->isHiddenColumn($name)) {
                continue;
            }
            $field = self::findFieldInRelation($rel, $name);
            if ($field !== null) {
                $matches[] = [$rel, $field];
            } elseif (!$rel->shape->complete) {
                $hasIncomplete = true;
            }
        }
        if (count($matches) === 1) {
            return ['status' => 'unique', 'relation' => $matches[0][0], 'field' => $matches[0][1], 'outer' => $isOuter];
        }
        if (count($matches) > 1) {
            return ['status' => 'ambiguous', 'relation' => null, 'field' => null, 'outer' => $isOuter];
        }
        if ($this->parent !== null) {
            $parentResult = $this->parent->resolveUnqualifiedColumn($name, true);
            if ($parentResult['status'] !== 'missing') {
                return $parentResult;
            }
        }
        if ($hasIncomplete) {
            return ['status' => 'open', 'relation' => null, 'field' => null, 'outer' => $isOuter];
        }

        return ['status' => 'missing', 'relation' => null, 'field' => null, 'outer' => $isOuter];
    }

    /**
     * Finds a column (including implicit columns such as SQLite `rowid`) in a single visible relation.
     */
    public static function findFieldInRelation(VisibleRelation $rel, string $columnName): ?Field
    {
        $key = NameCodec::normalize($columnName);
        foreach ($rel->shape->fields as $field) {
            if ($field->name !== null && NameCodec::normalize($field->name) === $key) {
                return $rel->nullable ? self::widenNullability($field) : $field;
            }
        }
        if ($rel->tableDecl !== null && $rel->tableDecl->hasImplicitColumn($columnName, true)) {
            return new Field(
                $columnName,
                $rel->tableDecl->span ?? new Span(0, 0),
                new TypeHint(TypeCategory::Integer, 'INTEGER'),
                $rel->nullable ? Nullability::Nullable : Nullability::NonNull,
                $rel->tableDecl,
                null,
            );
        }

        return null;
    }

    /**
     * Returns a copy of a field widened to nullable for an outer-joined relation.
     */
    public static function widenNullability(Field $field): Field
    {
        return new Field(
            $field->name,
            $field->span,
            $field->type,
            Nullability::Nullable,
            $field->sourceTable,
            $field->sourceColumn,
            $field->fromStar,
            $field->qualifier,
        );
    }
}
