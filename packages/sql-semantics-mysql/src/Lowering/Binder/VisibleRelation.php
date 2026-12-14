<?php

declare(strict_types=1);

namespace SqlSemantics\Platform\MySql\Lowering\Binder;

use SqlParser\Parser\Node;
use SqlSemantics\Binding\ColumnResolutionKind;
use SqlSemantics\Binding\Field;
use SqlSemantics\Binding\RowShape;
use SqlSemantics\Binding\TableReference;
use SqlSemantics\Nullability;
use SqlSemantics\Platform\MySql\Lowering\NameCodec;
use SqlSemantics\Platform\MySql\Lowering\TypeMapper;
use SqlSemantics\Schema\TableDeclaration;
use SqlSemantics\Span;
use SqlSemantics\TypeHint;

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
     * @param bool                $rowAlias          Whether the relation is the row alias of `INSERT ... AS alias`, naming the incoming row.
     */
    public function __construct(
        public readonly string $alias,
        public readonly RowShape $shape,
        public readonly ?TableReference $tableRef = null,
        public readonly bool $nullable = false,
        public readonly ?TableDeclaration $tableDecl = null,
        public readonly array $hiddenUnqualified = [],
        public readonly bool $rowAlias = false,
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

        return new self($this->alias, new RowShape($widenedFields, $this->shape->complete), $this->tableRef, true, $this->tableDecl, $this->hiddenUnqualified, $this->rowAlias);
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

        return new self($this->alias, $this->shape, $this->tableRef, $this->nullable, $this->tableDecl, $this->hiddenUnqualified + $lowerNames, $this->rowAlias);
    }

    /**
     * Builds the row alias of `INSERT ... VALUES (...) AS alias [(col, ...)]` or `INSERT ... SET ... AS alias` (MySQL 8.0.19 and later).
     *
     * The alias names the incoming row. Its columns are the inserted columns, those of the column list or the
     * assignments, or every column of the target when the statement names none; a column alias renames the inserted
     * column at its position. Each column stands for the target column it inserts, so a reference to it binds to that
     * column of the target's declaration.
     *
     * @param list<string> $columnAliases Column aliases declared after the row alias, in order.
     * @param list<string> $insertedColumns Columns named by the column list or the assignments, in order.
     */
    public static function rowAlias(string $alias, array $columnAliases, array $insertedColumns, self $target): self
    {
        $sources = $insertedColumns;
        if ($sources === []) {
            foreach ($target->shape->fields as $field) {
                $sources[] = (string) $field->name;
            }
        }
        $fields = [];
        $fallbackSpan = $target->tableRef->span ?? new Span(0, 0);
        foreach ($columnAliases !== [] ? $columnAliases : $sources as $idx => $name) {
            $source = isset($sources[$idx]) ? Scope::findFieldInRelation($target, $sources[$idx]) : null;
            $fields[] = $source !== null
                ? new Field($name, $source->span, $source->type, $source->nullability, $source->sourceTable, $source->sourceColumn)
                : new Field($name, $fallbackSpan, TypeHint::unknown(), Nullability::Unknown);
        }
        $complete = $columnAliases !== [] || $insertedColumns !== [] || $target->shape->complete;

        return new self($alias, new RowShape($fields, $complete), $target->tableRef, false, $target->tableDecl, [], true);
    }

    /**
     * Builds the relation of `JSON_TABLE(...) AS alias` from its `columns_clause`.
     *
     * The relation has one column per `jt_column` that names one, in written order, with the columns of each
     * `NESTED PATH` flattened in place. A `FOR ORDINALITY` column is a `BIGINT`, as the server reports it; a `PATH` or `EXISTS PATH` column
     * has its declared type. Every column can be NULL (a missing path, a nested path without rows), so nullability is
     * left unknown.
     */
    public static function jsonTable(string $alias, ?Node $columnsClause): self
    {
        $fields = [];
        $pending = $columnsClause !== null ? [$columnsClause] : [];
        while ($pending !== []) {
            $item = array_pop($pending);
            $list = $item->name === 'columns_clause' ? NameCodec::firstChild($item, ['columns_list']) : null;
            $nested = NameCodec::firstChild($item, ['columns_clause']);
            $ident = NameCodec::firstChild($item, ['ident']);
            if ($list !== null) {
                array_push($pending, ...array_reverse(NameCodec::flattenList($list, ['jt_column'])));
            } elseif ($nested !== null) {
                $pending[] = $nested;
            } elseif ($ident !== null) {
                $typeNode = NameCodec::firstChild($item, ['type']);
                $type = TypeMapper::fromDeclaredType($typeNode !== null ? $typeNode->toString() : 'BIGINT');
                $fields[] = new Field(NameCodec::ident($ident), NameCodec::spanOf($ident), $type, Nullability::Unknown);
            }
        }

        return new self($alias, new RowShape($fields, $columnsClause !== null));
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
