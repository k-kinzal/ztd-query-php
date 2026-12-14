<?php

declare(strict_types=1);

namespace ZtdQuery\Platform\MySql\Rewrite\Shadow;

use RuntimeException;
use SqlSemantics\TypeHint;
use ZtdQuery\Platform\CastRenderer;
use ZtdQuery\Platform\IdentifierQuoter;
use ZtdQuery\Platform\MySql\Rewrite\GeneratedColumn\MySqlGeneratedColumnProjector;
use ZtdQuery\Platform\MySql\Sql\Value\YearColumn;
use ZtdQuery\Platform\ValueRenderer;
use ZtdQuery\Schema\ColumnDeclaration;
use ZtdQuery\Schema\ColumnTypeFamily;

/**
 * Serializes arbitrary fixture rows through the public ValueRenderer contract into a table CTE.
 *
 * @visibility public
 * @example Render a fixture table without accessing a database
 *     $rows = new \ZtdQuery\Platform\MySql\Rewrite\Shadow\CteRows(
 *         new \ZtdQuery\Platform\MySql\Sql\Value\MySqlCastRenderer(),
 *         new \ZtdQuery\Platform\MySql\Rewrite\GeneratedColumn\MySqlGeneratedColumnProjector(),
 *         new \ZtdQuery\Platform\MySql\Sql\MySqlIdentifierQuoter(),
 *         new \ZtdQuery\Platform\MySql\Sql\Value\MySqlValueRenderer());
 *     $rows->generateCte('users', [['id' => 1]], ['id'], [], []) // => '`users` AS (SELECT CAST(1 AS SIGNED) AS `id`)'
 */
final class CteRows
{
    /**
     * Configure the dependencies used by this operation.
     */
    public function __construct(private CastRenderer $castRenderer, private MySqlGeneratedColumnProjector $generatedColumnProjector, private IdentifierQuoter $quoter, private ValueRenderer $valueRenderer)
    {
    }
    /**
     * Generate a CTE fragment for a single table.
     *
     * @param string $tableName
     * @param array<int, array<string, mixed>> $rows
     * @param array<int, string> $columns
     * @param array<string, ColumnDeclaration> $columnTypes
     * @param array<string, string> $generatedExpressions
     * @return string
     * @throws RuntimeException
     */
    public function generateCte(
        string $tableName,
        array $rows,
        array $columns,
        array $columnTypes,
        array $generatedExpressions,
    ): string {
        $quotedTable = $this->quoter->quote($tableName);

        if ($rows === []) {
            if ($columns === []) {
                throw new RuntimeException("Cannot shadow table '$tableName' with empty data (columns unknown).");
            }
            return $this->wrapCte($quotedTable, $this->typed($this->emptySelect($columns, $columnTypes), $columns, $columnTypes), $columns, $generatedExpressions);
        }
        $ctes = [];
        foreach ($rows as $row) {
            $selects = [];
            foreach ($columns !== [] ? $columns : array_keys($row) as $column) {
                $value = $this->formatValue($row[$column] ?? null, $columnTypes[$column] ?? null);
                $selects[] = $value . ' AS ' . $this->quoter->quote($column);
            }
            $ctes[] = 'SELECT ' . implode(', ', $selects);
        }
        $columns = $columns !== [] ? $columns : array_keys($rows[0]);
        return $this->wrapCte(
            $quotedTable,
            $this->typed(implode(' UNION ALL ', $ctes), $columns, $columnTypes),
            $columns,
            $generatedExpressions,
        );
    }

    /**
     * Returns the rows of a table holding a YEAR column as a union, so that the column reads as YEAR.
     *
     * MySQL reads a value cast to YEAR in a derived table or CTE of a single SELECT as an integer: it compares with a
     * two-digit year as with any integer, and the driver gives 0 rather than `0000`. A column of a union is a YEAR
     * column, so the rows of such a table are joined to an empty SELECT of the table's types.
     *
     * The empty SELECT casts a subquery to YEAR, which keeps MySQL from pushing a condition on a YEAR column down into
     * the rows. To push one, MySQL copies the column's expression by printing it and parsing the text again, and
     * before 8.2.0 it prints `CAST(x AS YEAR)` as `cast_as_year(x)`, which parses as a call to a stored function. It
     * pushes no condition on a column whose expression holds a subquery in any SELECT of the union.
     *
     * @param array<int, string> $columns
     * @param array<string, ColumnDeclaration> $columnTypes
     */
    public function typed(string $baseSql, array $columns, array $columnTypes): string
    {
        $year = new YearColumn();
        foreach ($columns as $column) {
            if ($year->matches($columnTypes[$column] ?? null)) {
                $selects = [];
                foreach ($columns as $typed) {
                    $type = $columnTypes[$typed] ?? new ColumnDeclaration(ColumnTypeFamily::STRING, 'VARCHAR');
                    $null = $year->matches($type) ? $this->castRenderer->renderCast('(SELECT NULL)', $type) : $this->castRenderer->renderNullCast($type);
                    $selects[] = $null . ' AS ' . $this->quoter->quote($typed);
                }

                return $baseSql . ' UNION ALL SELECT ' . implode(', ', $selects) . ' FROM DUAL WHERE 0';
            }
        }
        return $baseSql;
    }

    /**
     * @param array<int, string> $columns
     * @param array<string, string> $generatedExpressions
     */
    public function wrapCte(
        string $quotedTable,
        string $baseSql,
        array $columns,
        array $generatedExpressions,
    ): string {
        $sql = $this->generatedColumnProjector->project($baseSql, $columns, $generatedExpressions);

        return "$quotedTable AS ($sql)";
    }

    /**
     * Renders a value of a column, writing a SET value's members once each and in the order the type declares them,
     * as MySQL stores them.
     */
    public function formatValue(mixed $val, ?ColumnDeclaration $type = null): string
    {
        if ($type !== null && is_scalar($val) && $type->family === ColumnTypeFamily::STRING) {
            $val = self::setValue((string) $val, $type->nativeType) ?? $val;
        }
        return $this->valueRenderer->renderValue($val, $type);
    }

    /**
     * Returns a SET value with its members in declared order, or null when the type is not SET or the value holds
     * something other than members.
     */
    public static function setValue(string $value, string $nativeType): ?string
    {
        if (!str_starts_with(strtoupper(ltrim($nativeType, " \n\r\t\v\x00")), 'SET') || $value === '') {
            return null;
        }
        $members = TypeHint::fromDeclaredType($nativeType)->enumValues;
        $held = [];
        foreach (explode(',', $value) as $part) {
            $index = array_search(strtolower($part), array_map('strtolower', $members), true);
            if ($index === false) {
                return null;
            }
            $held[$index] = $members[$index];
        }
        ksort($held);
        return implode(',', $held);
    }

    /**
     * @param array<int, string> $columns
     * @param array<string, ColumnDeclaration> $columnTypes
     */
    public function emptySelect(array $columns, array $columnTypes): string
    {
        $selects = [];
        foreach ($columns as $column) {
            $type = $columnTypes[$column] ?? new ColumnDeclaration(ColumnTypeFamily::STRING, 'VARCHAR');
            $selects[] = $this->castRenderer->renderNullCast($type) . ' AS ' . $this->quoter->quote($column);
        }
        return 'SELECT ' . implode(', ', $selects) . ' FROM DUAL WHERE 0';
    }
}
