<?php

declare(strict_types=1);

namespace SqlSemantics\Platform\MySql\Lowering\Binder;

use SqlSemantics\Overlay\Binding\ColumnResolutionKind;
use SqlSemantics\Overlay\Binding\Field;
use SqlSemantics\Overlay\Binding\RowShape;
use SqlSemantics\Overlay\Binding\TableReference;
use SqlSemantics\Overlay\Schema\TableDeclaration;
use SqlSemantics\Overlay\Span;

/**
 * One relation currently visible in a MySQL query's FROM/JOIN scope.
 *
 * @visibility SqlSemantics\Platform\MySql\Lowering
 */
final class VisibleRelation
{
    /**
     * Creates a visible relation entry inside a lexical scope.
     *
     * @param array<string, true> $hiddenUnqualified Lowercase column names coalesced by `USING` or `NATURAL JOIN`.
     */
    public function __construct(
        public readonly string $alias,
        public readonly RowShape $shape,
        public readonly ?TableReference $tableRef = null,
        public readonly bool $nullable = false,
        public readonly ?TableDeclaration $tableDecl = null,
        public readonly array $hiddenUnqualified = [],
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

        return new self($this->alias, new RowShape($widenedFields, $this->shape->complete), $this->tableRef, true, $this->tableDecl, $this->hiddenUnqualified);
    }

    /**
     * Returns a copy hiding the given lowercase column names from unqualified lookup and `SELECT *`.
     *
     * @param array<string, true> $lowerNames
     */
    public function hidingUnqualified(array $lowerNames): self
    {
        if ($lowerNames === []) {
            return $this;
        }

        return new self($this->alias, $this->shape, $this->tableRef, $this->nullable, $this->tableDecl, $this->hiddenUnqualified + $lowerNames);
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
            return ColumnResolutionKind::Declared;
        }
        if ($this->tableRef !== null && $this->tableRef->cte !== null) {
            return ColumnResolutionKind::CommonTable;
        }

        return ColumnResolutionKind::Derived;
    }
}
