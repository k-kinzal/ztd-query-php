<?php

declare(strict_types=1);

namespace ZtdQuery\Platform\MySql\Shadow\Mutation\Table\Alter;

use SqlSemantics\Nullability;
use SqlSemantics\Schema\ColumnDeclaration;
use SqlSemantics\Schema\SchemaEffect;
use SqlSemantics\Schema\TableDeclaration;
use SqlSemantics\TypeCategory;
use ZtdQuery\Platform\CastRenderer;
use ZtdQuery\Platform\MySql\Schema\ClusteredIndex;
use ZtdQuery\Platform\MySql\Sql\MySqlIdentifierQuoter;
use ZtdQuery\Platform\MySql\Sql\Value\ColumnStorage;
use ZtdQuery\Schema\TableDefinition;

/**
 * Projects the rows of a table onto the columns an ALTER TABLE leaves it with.
 *
 * A kept column reads its value under its old name, cast to its new type when the statement redefines it. An added
 * column reads its default; an AUTO_INCREMENT one numbers the rows from 1; without either, NULL, or, when it is NOT NULL, the implicit default MySQL fills existing
 * rows with: 0 for numbers, the empty string for strings, the first member of an ENUM, the JSON null, midnight for
 * a TIME and the zero timestamp for a TIMESTAMP. A DATE, a DATETIME and a spatial column have no implicit default a
 * strict server accepts, so they read NULL, which the NOT NULL column then refuses. A generated column reads NULL,
 * as its value is computed whenever the table is read.
 *
 * MySQL copies the rows in the order of the table's clustered index before the change ({@see ClusteredIndex}), so
 * they are read in that order: the first of them that the changed table refuses is the one MySQL reports, and an
 * added AUTO_INCREMENT column numbers them in that order.
 *
 * @visibility ZtdQuery\Platform\MySql
 */
final class AlteredTable
{
    private MySqlIdentifierQuoter $quoter;

    /**
     * Binds the renderer of casts.
     */
    public function __construct(private CastRenderer $castRenderer)
    {
        $this->quoter = new MySqlIdentifierQuoter();
    }

    /**
     * Returns the SELECT of the rows the table holds after the change, read from the table before it in the order
     * MySQL copies them.
     *
     * @param TableDefinition $definition What the table declares after the change
     * @param TableDefinition|null $before What the table declared before the change, whose clustered index orders the copy
     */
    public function select(SchemaEffect $effect, TableDeclaration $altered, TableDefinition $definition, string $sourceTable, ?TableDefinition $before = null): string
    {
        $source = $this->quoter->quote($sourceTable);
        $order = $before === null ? '' : ClusteredIndex::orderBy(ClusteredIndex::of($before), $source);
        $selects = [];
        foreach ($altered->columns as $column) {
            $selects[] = $this->value($effect, $column, $definition, $order) . ' AS ' . $this->quoter->quote($column->name);
        }
        return 'SELECT ' . implode(', ', $selects) . ' FROM ' . $source . $order;
    }

    /**
     * Returns the value a column of the changed table holds for an existing row.
     *
     * @param string $order The ORDER BY the rows are copied in, which numbers the rows of an added AUTO_INCREMENT column
     */
    public function value(SchemaEffect $effect, ColumnDeclaration $column, TableDefinition $definition, string $order = ''): string
    {
        $type = $definition->typedColumns[$column->name] ?? null;
        if ($column->generated) {
            return 'NULL';
        }
        $old = $this->oldName($effect, $column->name);
        if ($old === null && $column->autoIncrement) {
            return 'ROW_NUMBER() OVER (' . ltrim($order, ' ') . ')';
        }
        if ($old === null && $column->defaultExpression === null && $this->isTimestamp($column)) {
            return $column->nullability === Nullability::NonNull ? "'0000-00-00 00:00:00'" : 'NULL';
        }
        if ($old === null) {
            $value = $column->defaultExpression ?? ($column->nullability === Nullability::NonNull ? $this->implicitDefault($column) : 'NULL');
            return $type === null ? '(' . $value . ')' : (new ColumnStorage($this->castRenderer))->render('(' . $value . ')', $type);
        }
        $value = $this->quoter->quote($old);
        $redefined = false;
        foreach (array_keys($effect->redefinedColumns) as $name) {
            $redefined = $redefined || strcasecmp($name, $old) === 0;
        }
        return $redefined && $type !== null ? (new ColumnStorage($this->castRenderer))->render($value, $type) : $value;
    }

    /**
     * Returns the name a column of the changed table had before the change, or null when the change adds it.
     */
    public function oldName(SchemaEffect $effect, string $column): ?string
    {
        foreach ($effect->renamedColumns as $old => $new) {
            if (strcasecmp($new, $column) === 0) {
                return $old;
            }
        }
        foreach ($effect->addedColumns as $added) {
            if (strcasecmp($added->name, $column) === 0) {
                return null;
            }
        }
        return $column;
    }

    /**
     * Returns the value MySQL fills a NOT NULL column without a default with.
     */
    public function implicitDefault(ColumnDeclaration $column): string
    {
        $members = $column->type->enumValues;
        $declared = strtoupper(ltrim($column->type->declaredType ?? '', " \n\r\t\v\x00"));
        if ($members !== [] && str_starts_with($declared, 'ENUM')) {
            return "X'" . bin2hex($members[0]) . "'";
        }
        if (preg_match('/^(GEOMETRY|GEOMCOLLECTION|GEOMETRYCOLLECTION|POINT|LINESTRING|POLYGON|MULTIPOINT|MULTILINESTRING|MULTIPOLYGON)\b/', $declared) === 1) {
            return 'NULL';
        }
        if (preg_match('/^TIME\b/', $declared) === 1) {
            return "'00:00:00'";
        }
        return match ($column->type->category) {
            TypeCategory::Integer, TypeCategory::Float, TypeCategory::Numeric, TypeCategory::Boolean => '0',
            TypeCategory::Text, TypeCategory::Blob => "''",
            TypeCategory::Json => "'null'",
            TypeCategory::DateTime, TypeCategory::Null, TypeCategory::Unknown => 'NULL',
        };
    }

    /**
     * Reports whether a column is a TIMESTAMP, whose implicit default reads as the zero timestamp rather than as
     * the NULL a cast of it would give.
     */
    public function isTimestamp(ColumnDeclaration $column): bool
    {
        return preg_match('/^TIMESTAMP\b/', strtoupper(ltrim($column->type->declaredType ?? '', " \n\r\t\v\x00"))) === 1;
    }
}
