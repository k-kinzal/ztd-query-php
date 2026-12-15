<?php

declare(strict_types=1);

namespace ZtdQuery\Platform\Sqlite\Schema\Create;

use ZtdQuery\Platform\Sqlite\Sql\Analysis\ColumnNames;
use ZtdQuery\Platform\Sqlite\Sql\Analysis\SqliteStatementAnalyzer;
use ZtdQuery\Schema\Key\TableIndex;
use ZtdQuery\Schema\TableDefinition;

/**
 * Reads the index a `CREATE INDEX` statement stored in the database declares.
 *
 * An index over plain columns of the table, without COLLATE or WHERE, is modeled. Any other index is opaque: ZTD
 * knows its name, but not which rows it orders or refuses. A statement ZTD cannot analyze is taken as an opaque
 * unique index, so that no write to the table is simulated on keys ZTD may not know.
 *
 * @visibility ZtdQuery\Platform\Sqlite
 */
final class DeclaredIndex
{
    /**
     * Binds the analyzer.
     */
    public function __construct(
        private SqliteStatementAnalyzer $analyzer = new SqliteStatementAnalyzer(),
    ) {
    }

    /**
     * Returns the index a stored `CREATE INDEX` statement declares on a table.
     *
     * @example A unique index over one column
     *     $table = new \ZtdQuery\Schema\TableDefinition(['id', 'u'], [], ['id'], [], []);
     *     (new \ZtdQuery\Platform\Sqlite\Schema\Create\DeclaredIndex())->of('t_u', 'CREATE UNIQUE INDEX t_u ON t (u)', $table)->isKey() // => true
     */
    public function of(string $name, string $sql, TableDefinition $table): TableIndex
    {
        $declaration = $this->analyzer->analyze($sql)?->schemaEffects()[0]->index ?? null;
        if ($declaration === null) {
            return TableIndex::opaque($name, true);
        }
        $columns = [];
        foreach ($declaration->columns as $entry) {
            $column = ColumnNames::declared($table, $entry);
            if ($column === null) {
                return TableIndex::opaque($name, $declaration->unique);
            }
            $columns[] = $column;
        }
        if ($columns === [] || $declaration->whereExpression !== null) {
            return TableIndex::opaque($name, $declaration->unique);
        }

        return new TableIndex($name, $columns, $declaration->unique);
    }
}
