<?php

declare(strict_types=1);

namespace SqlSemantics\Platform\MySql\Lowering\Binder;

use function array_map;
use function count;

use SqlSemantics\Binding\CteDefinition;
use SqlSemantics\Binding\Field;
use SqlSemantics\Nullability;
use SqlSemantics\Schema\Catalog;

use function strtolower;

/**
 * Lexical binding scope holding the schema catalog, visible CTEs, visible FROM relations, and outer subquery scope.
 *
 * Table/alias qualifiers compare with exact case (`lower_case_table_names = 0`), while column names
 * compare ASCII case-insensitively per MySQL's column naming rules.
 *
 * @visibility SqlSemantics\Platform\MySql\Lowering
 */
final class Scope
{
    /**
     * Creates a lexical scope for MySQL name binding.
     *
     * @param array<string, CteDefinition> $ctes
     * @param list<VisibleRelation> $relations
     */
    public function __construct(
        public readonly Catalog $catalog,
        public readonly array $ctes = [],
        public readonly array $relations = [],
        public readonly ?self $parent = null,
        public readonly ?int $scopeId = null,
    ) {
    }

    /**
     * Returns a copy of this scope tagged with `$scopeId`.
     */
    public function withScopeId(int $scopeId): self
    {
        return new self($this->catalog, $this->ctes, $this->relations, $this->parent, $scopeId);
    }

    /**
     * Returns a new scope with an additional CTE visible by name (MySQL CTE names compare ASCII case-insensitively).
     */
    public function withCte(CteDefinition $cte): self
    {
        $ctes = $this->ctes;
        $ctes[strtolower($cte->name)] = $cte;

        return new self($this->catalog, $ctes, $this->relations, $this->parent, $this->scopeId);
    }

    /**
     * Returns a new scope with an additional visible relation.
     */
    public function withRelation(VisibleRelation $relation): self
    {
        $relations = $this->relations;
        $relations[] = $relation;

        return new self($this->catalog, $this->ctes, $relations, $this->parent, $this->scopeId);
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
            $this->scopeId,
        );
    }

    /**
     * Creates a child scope for a subquery that inherits catalog and CTEs and keeps this scope as outer parent.
     */
    public function child(?int $scopeId = null): self
    {
        return new self($this->catalog, $this->ctes, [], $this, $scopeId);
    }

    /**
     * Creates a non-LATERAL derived-table scope inheriting CTEs and outer parent scopes without sibling FROM relations.
     */
    public function withoutSiblings(?int $scopeId = null): self
    {
        return new self($this->catalog, $this->ctes, [], $this->parent, $scopeId ?? $this->scopeId);
    }

    /**
     * Looks up a CTE by name (ASCII case-insensitive in MySQL).
     */
    public function findCte(string $name): ?CteDefinition
    {
        return $this->ctes[strtolower($name)] ?? null;
    }

    /**
     * Reports whether a relation alias is already bound in the current FROM clause.
     */
    public function hasLocalAlias(string $alias): bool
    {
        foreach ($this->relations as $rel) {
            if ($rel->alias === $alias) {
                return true;
            }
        }

        return false;
    }

    /**
     * Resolves a qualifier (`t` in `t.col`) in this scope or enclosing correlated scopes.
     *
     * @return array{VisibleRelation, bool}|null `[relation, isOuter]`
     */
    public function findQualifier(string $qualifier): ?array
    {
        foreach ($this->relations as $rel) {
            if ($rel->alias === $qualifier) {
                return [$rel, false];
            }
        }
        if ($this->parent !== null) {
            $outer = $this->parent->findQualifier($qualifier);
            if ($outer !== null) {
                return [$outer[0], true];
            }
        }

        return null;
    }

    /**
     * Looks up an unqualified column name across all visible relations in the current scope, then outer scopes.
     *
     * @return array{status: 'unique'|'ambiguous'|'missing'|'open', relation: ?VisibleRelation, field: ?Field, outer: bool}
     */
    public function resolveUnqualifiedColumn(string $name, bool $isOuter = false): array
    {
        $lower = strtolower($name);
        $matches = [];
        $hasIncomplete = false;
        foreach ($this->relations as $rel) {
            if (isset($rel->hiddenUnqualified[$lower])) {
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
     * Finds a column in one visible relation using MySQL ASCII case-insensitive column matching.
     */
    public static function findFieldInRelation(VisibleRelation $rel, string $columnName): ?Field
    {
        $needle = strtolower($columnName);
        foreach ($rel->shape->fields as $field) {
            if ($field->name !== null && strtolower($field->name) === $needle) {
                return $rel->nullable ? self::widenNullability($field) : $field;
            }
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
