<?php

declare(strict_types=1);

namespace ZtdQuery\Platform\Sqlite\Sql\Analysis;

use ZtdQuery\Schema\TableDefinition;

/**
 * Finds the column of a table a statement names, comparing names as SQLite does: ASCII letters in any case.
 *
 * @visibility ZtdQuery\Platform\Sqlite
 */
final class ColumnNames
{
    /**
     * Returns the column of a table a name names, as the table spells it, or null when it names none.
     *
     * @example Names compare in any case
     *     $table = new \ZtdQuery\Schema\TableDefinition(['Code'], [], [], [], []);
     *     \ZtdQuery\Platform\Sqlite\Sql\Analysis\ColumnNames::declared($table, 'CODE') // => 'Code'
     */
    public static function declared(TableDefinition $table, string $name): ?string
    {
        foreach ($table->columns as $column) {
            if (strcasecmp($column, $name) === 0) {
                return $column;
            }
        }

        return null;
    }
}
