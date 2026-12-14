<?php

declare(strict_types=1);

namespace ZtdQuery\Platform\MySql\Schema;

use ZtdQuery\Platform\MySql\Sql\MySqlIdentifierQuoter;
use ZtdQuery\Schema\TableDefinition;

/**
 * The columns InnoDB keeps a table's rows in order of: the order a statement that reads the whole table meets them.
 *
 * InnoDB stores a table's rows in its clustered index: the primary key; without one, the first UNIQUE index whose
 * columns are all NOT NULL; without that, a hidden row ID that grows with each insert. MySQL lists a table's keys
 * with the primary key first, then the UNIQUE keys whose columns are all NOT NULL, each class in declaration order,
 * so the first such key the table declares is the one. A statement that scans the table, such as an UPDATE or DELETE
 * without ORDER BY whose condition no other index serves, or the copy ALTER TABLE makes, meets the rows in that
 * order: an UPDATE refuses the first row that breaks a constraint in it, and a LIMIT keeps the first rows of it. A
 * row whose key an UPDATE changes moves to its new place. Under the hidden row ID, rows keep the order they were
 * inserted in, which is the order the session holds them in.
 *
 * @visibility ZtdQuery\Platform\MySql
 *
 * @example The primary key, else the first UNIQUE key whose columns are all NOT NULL
 *     \ZtdQuery\Platform\MySql\Schema\ClusteredIndex::columns(['id'], ['uk' => ['k']], ['id', 'k']) // => ['id']
 *     \ZtdQuery\Platform\MySql\Schema\ClusteredIndex::columns([], ['a' => ['j'], 'b' => ['k']], ['k']) // => ['k']
 *     \ZtdQuery\Platform\MySql\Schema\ClusteredIndex::columns([], ['a' => ['j']], []) // => []
 */
final class ClusteredIndex
{
    /**
     * Returns the columns of the clustered index, in key order, or an empty list when rows are kept in insertion order.
     *
     * @param list<string> $primaryKey Columns of the primary key, in key order
     * @param array<array-key, array<int, string>> $uniqueKeys Columns of each UNIQUE key other than the primary key, in declaration order
     * @param array<int, string> $notNullColumns Columns declared NOT NULL
     *
     * @return list<string>
     */
    public static function columns(array $primaryKey, array $uniqueKeys, array $notNullColumns): array
    {
        if ($primaryKey !== []) {
            return $primaryKey;
        }
        $notNull = array_flip(array_map('strtolower', $notNullColumns));
        foreach ($uniqueKeys as $columns) {
            if ($columns === []) {
                continue;
            }
            foreach ($columns as $column) {
                if (!isset($notNull[strtolower($column)])) {
                    continue 2;
                }
            }
            return array_values($columns);
        }
        return [];
    }

    /**
     * Returns the columns of the clustered index of a table, or an empty list when rows are kept in insertion order.
     *
     * @return list<string>
     */
    public static function of(TableDefinition $definition): array
    {
        return self::columns($definition->primaryKeys, $definition->uniqueConstraints, $definition->notNullColumns);
    }

    /**
     * Returns ` ORDER BY` with each column of the clustered index, qualified by the name the statement reads the
     * table's rows under, or an empty string when the rows are read in the order the session holds them.
     *
     * The columns are qualified so that they name the table's columns, not a column of the select list of the same
     * name.
     *
     * @param list<string> $columns Columns of the clustered index
     * @param string $qualifier The quoted name the statement reads the table's rows under
     */
    public static function orderBy(array $columns, string $qualifier): string
    {
        $quoter = new MySqlIdentifierQuoter();
        $terms = array_map(static fn (string $column): string => $qualifier . '.' . $quoter->quote($column), $columns);
        return $terms === [] ? '' : ' ORDER BY ' . implode(', ', $terms);
    }
}
