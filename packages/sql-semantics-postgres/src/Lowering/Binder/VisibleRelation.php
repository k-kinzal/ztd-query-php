<?php

declare(strict_types=1);

namespace SqlSemantics\Platform\PostgreSql\Lowering\Binder;

use SqlSemantics\Binding\ColumnResolutionKind;
use SqlSemantics\Binding\Field;
use SqlSemantics\Binding\RowShape;
use SqlSemantics\Binding\TableReference;
use SqlSemantics\Schema\TableDeclaration;
use SqlSemantics\Span;

/**
 * One relation currently visible in a PostgreSQL query's FROM/JOIN scope.
 *
 * @visibility SqlSemantics\Platform\PostgreSql\Lowering
 */
final class VisibleRelation
{
    /**
     * Creates a visible relation entry inside a lexical scope.
     *
     * @param array<string, true> $hiddenColumns Column names coalesced by `USING`/`NATURAL JOIN`, hidden from unqualified lookup and `*` expansion
     */
    public function __construct(
        public readonly string $alias,
        public readonly RowShape $shape,
        public readonly ?TableReference $tableRef = null,
        public readonly bool $nullable = false,
        public readonly ?TableDeclaration $tableDecl = null,
        public readonly array $hiddenColumns = [],
    ) {
    }

    /**
     * Returns a copy whose columns are widened to nullable (for outer join null-producing sides).
     */
    public function asNullable(): self
    {
        if ($this->nullable) {
            return $this;
        }
        $widenedFields = [];
        foreach ($this->shape->fields as $field) {
            $widenedFields[] = Scope::widenNullability($field);
        }

        return new self($this->alias, new RowShape($widenedFields, $this->shape->complete), $this->tableRef, true, $this->tableDecl, $this->hiddenColumns);
    }

    /**
     * Returns a copy with additional columns hidden from unqualified lookup and unqualified `*` expansion.
     *
     * @param list<string> $columns
     */
    public function withHiddenColumns(array $columns): self
    {
        if ($columns === []) {
            return $this;
        }
        $hidden = $this->hiddenColumns;
        foreach ($columns as $col) {
            $hidden[$col] = true;
        }

        return new self($this->alias, $this->shape, $this->tableRef, $this->nullable, $this->tableDecl, $hidden);
    }

    /**
     * Reports whether a column is hidden from unqualified resolution on this relation (coalesced by `USING`/`NATURAL JOIN`).
     */
    public function isHiddenColumn(string $columnName): bool
    {
        return isset($this->hiddenColumns[$columnName]);
    }

    /**
     * Builds the `RowShape` exposed by a declared table or view.
     */
    public static function shapeOf(TableDeclaration $decl): RowShape
    {
        $fields = [];
        $fallbackSpan = $decl->span ?? new Span(0, 0);
        foreach ($decl->columns as $col) {
            $fields[] = new Field($col->name, $col->span ?? $fallbackSpan, $col->type, $col->nullability, $decl, $col);
        }

        return new RowShape($fields, $decl->complete);
    }

    /**
     * Determines the `ColumnResolutionKind` for a column resolved against this visible relation.
     */
    public function resolutionKindFor(string $columnName): ColumnResolutionKind
    {
        if ($this->tableDecl !== null) {
            if ($this->tableDecl->findColumns($columnName, false) === [] && $this->tableDecl->hasImplicitColumn($columnName, false)) {
                return ColumnResolutionKind::Implicit;
            }

            return ColumnResolutionKind::Declared;
        }
        if ($this->tableRef !== null && $this->tableRef->cte !== null) {
            return ColumnResolutionKind::CommonTable;
        }

        return ColumnResolutionKind::Derived;
    }
}
