<?php

declare(strict_types=1);

namespace SqlSemantics\Platform\Sqlite\Lowering\Binder;

use function array_unique;
use function array_values;
use function in_array;

use SqlSemantics\Binding\ColumnResolutionKind;
use SqlSemantics\Binding\Field;
use SqlSemantics\Binding\RowShape;
use SqlSemantics\Binding\TableReference;
use SqlSemantics\Platform\Sqlite\Lowering\NameCodec;
use SqlSemantics\Schema\TableDeclaration;
use SqlSemantics\Span;

/**
 * One relation currently visible in a query's FROM/JOIN scope.
 *
 * @visibility SqlSemantics\Platform\Sqlite\Lowering
 */
final class VisibleRelation
{
    /**
     * Creates a visible relation entry inside a lexical scope.
     *
     * @param list<string> $hiddenColumns Normalized column names hidden from unqualified lookup and `SELECT *` due to USING/NATURAL JOIN coalescing.
     * @param bool $qualifiedOnly Whether the relation is reached only through its qualifier, as the `excluded` row of an upsert is.
     */
    public function __construct(
        public readonly string $alias,
        public readonly RowShape $shape,
        public readonly ?TableReference $tableRef = null,
        public readonly bool $nullable = false,
        public readonly ?TableDeclaration $tableDecl = null,
        public readonly array $hiddenColumns = [],
        public readonly bool $qualifiedOnly = false,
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

        return new self($this->alias, $this->shape, $this->tableRef, true, $this->tableDecl, $this->hiddenColumns, $this->qualifiedOnly);
    }

    /**
     * Returns a copy with additional normalized column names hidden from unqualified lookup and `SELECT *`.
     *
     * @param list<string> $columns
     */
    public function withHiddenColumns(array $columns): self
    {
        if ($columns === []) {
            return $this;
        }
        $merged = $this->hiddenColumns;
        foreach ($columns as $col) {
            $merged[] = NameCodec::normalize($col);
        }

        return new self($this->alias, $this->shape, $this->tableRef, $this->nullable, $this->tableDecl, array_values(array_unique($merged)), $this->qualifiedOnly);
    }

    /**
     * Reports whether `$columnName` is coalesced away from unqualified lookup and `SELECT *`.
     */
    public function isHiddenColumn(string $columnName): bool
    {
        return in_array(NameCodec::normalize($columnName), $this->hiddenColumns, true);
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
            if ($this->tableDecl->findColumns($columnName, true) === [] && $this->tableDecl->hasImplicitColumn($columnName, true)) {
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
