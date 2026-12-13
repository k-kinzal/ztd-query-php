<?php

declare(strict_types=1);

namespace ZtdQuery\Adapter\Mysqli\Session;

use ZtdQuery\Platform\MySql\Schema\MySqlResultField;
use ZtdQuery\Rewrite\RewritePlan;
use ZtdQuery\Schema\TableDefinitionRegistry;

/**
 * The column metadata the server would send for the columns a read takes as they are from session tables.
 *
 * Each such column is reported with its table's type, length, flags and decimals, with the table
 * as its original table and the table's database as its database. Its name, its alias and the
 * table alias are the ones the server sends, since the CTE that stands for the table has the
 * table's name and the columns' names.
 *
 * @visibility ZtdQuery\Adapter\Mysqli
 */
final class ResultColumns
{
    /**
     * The properties to report for each result column of the read by position, null for a column to report as the server does.
     *
     * @param int $characterBytes The most bytes a character of the connection's result character set takes.
     *
     * @return list<array<string, int|string>|null>
     */
    public function of(RewritePlan $plan, TableDefinitionRegistry $tables, int $characterBytes): array
    {
        $field = new MySqlResultField();
        $columns = [];
        foreach ($plan->resultColumns() as $origin) {
            $table = $origin === null ? null : $tables->get($origin->table);
            $described = $origin === null || $table === null ? null : $field->of($table, $origin->column, $characterBytes);
            $columns[] = $origin === null || $described === null ? null : array_filter(
                [...$described, 'orgtable' => $origin->table, 'db' => $origin->database ?? ''],
                static fn (int|string|null $value): bool => $value !== null,
            );
        }

        return $columns;
    }
}
