<?php

declare(strict_types=1);

namespace ZtdQuery\Platform\MySql\Shadow\Write;

use ZtdQuery\Schema\Key\CandidateKeySet;
use ZtdQuery\Schema\TableDefinition;
use ZtdQuery\Shadow\Row\RowMatch;
use ZtdQuery\Shadow\Write\ReplaceCounting;

/**
 * How MySQL counts the rows an INSERT, REPLACE or INSERT ... ON DUPLICATE KEY UPDATE affects.
 *
 * An inserted row counts 1. An ON DUPLICATE KEY UPDATE that changes the row it collides with counts 2, and one that
 * leaves it as it was counts 0.
 *
 * A REPLACE counts the row it writes and each row it deletes. MySQL looks for the row's collisions in the order it
 * keeps the table's keys: the primary key, then the UNIQUE keys whose columns are all NOT NULL, then the other UNIQUE
 * keys, each class in declaration order. It deletes the row the first collision is with and tries again, except when
 * the collision is on the last UNIQUE key of that order and no foreign key references the table: then it updates the
 * row in place, which counts 1 more when it changes the row and nothing when the row was already the same. So
 * replacing a row of a table with one key by an identical row counts 1, by a changed row 2, and the same in a table
 * with two keys counts 2 either way.
 *
 * @phpstan-import-type Row from TableDefinition
 *
 * @visibility ZtdQuery\Platform\MySql
 *
 * @example A REPLACE that changes the row it collides with on the table's only key
 *     (new \ZtdQuery\Platform\MySql\Shadow\Write\MySqlRowCounting(new \ZtdQuery\Schema\TableDefinition(['id', 'v'], [], ['id'], ['id'], [])))->replaced(['id' => 1, 'v' => 'b'], [['id' => 1, 'v' => 'a']]) // => 2
 */
final class MySqlRowCounting implements ReplaceCounting
{
    private CandidateKeySet $keys;

    private RowMatch $match;

    /**
     * Binds the table the rows are written to and whether a foreign key of a table references it.
     */
    public function __construct(TableDefinition $definition, private bool $referenced = false)
    {
        $this->keys = new CandidateKeySet(self::keyOrder($definition));
        $this->match = new RowMatch();
    }

    /**
     * Returns the table's primary and UNIQUE keys in the order MySQL keeps them.
     *
     * @return array<string, array<int, string>>
     *
     * @example
     *     \ZtdQuery\Platform\MySql\Shadow\Write\MySqlRowCounting::keyOrder(new \ZtdQuery\Schema\TableDefinition(['id', 'e', 'f'], [], ['id'], ['id', 'f'], ['e' => ['e'], 'f' => ['f']])) // => ['PRIMARY' => ['id'], 'f' => ['f'], 'e' => ['e']]
     */
    public static function keyOrder(TableDefinition $definition): array
    {
        $notNull = array_fill_keys(array_map('strtolower', $definition->notNullColumns), true);
        $primary = $definition->primaryKeys === [] ? [] : ['PRIMARY' => $definition->primaryKeys];
        $complete = [];
        $nullable = [];
        foreach ($definition->uniqueConstraints as $name => $columns) {
            $allNotNull = array_diff_key(array_fill_keys(array_map('strtolower', $columns), true), $notNull) === [];
            if ($allNotNull) {
                $complete[$name] = $columns;
            } else {
                $nullable[$name] = $columns;
            }
        }

        return $primary + $complete + $nullable;
    }

    /**
     * Returns 1: MySQL counts each row it inserts once.
     *
     * @example
     *     (new \ZtdQuery\Platform\MySql\Shadow\Write\MySqlRowCounting(new \ZtdQuery\Schema\TableDefinition(['id'], [], ['id'], ['id'], [])))->inserted(['id' => 1]) // => 1
     */
    public function inserted(array $row): int
    {
        return 1;
    }

    /**
     * Returns the rows a REPLACE of the row deletes, and the row it writes, as MySQL counts them.
     *
     * @example
     *     (new \ZtdQuery\Platform\MySql\Shadow\Write\MySqlRowCounting(new \ZtdQuery\Schema\TableDefinition(['id', 'v'], [], ['id'], ['id'], [])))->replaced(['id' => 1, 'v' => 'a'], [['id' => 1, 'v' => 'a']]) // => 1
     */
    public function replaced(array $row, array $existingRows): int
    {
        $keyNames = array_keys($this->keys->keys());
        $lastKey = $keyNames === [] ? null : $keyNames[count($keyNames) - 1];
        $deleted = 0;
        while (($conflict = $this->keys->findConflict($row, $existingRows)) !== null) {
            if ($conflict->keyName === $lastKey && !$this->referenced) {
                return $deleted + ($this->match->sameRow($existingRows[$conflict->rowIndex], $row) ? 1 : 2);
            }
            unset($existingRows[$conflict->rowIndex]);
            $deleted++;
        }

        return $deleted + 1;
    }

    /**
     * Returns 2 for an update that changes the row, and 0 for one that leaves it as it was.
     *
     * @example
     *     (new \ZtdQuery\Platform\MySql\Shadow\Write\MySqlRowCounting(new \ZtdQuery\Schema\TableDefinition(['id'], [], ['id'], ['id'], [])))->updated(['id' => 1], ['id' => 1]) // => 0
     */
    public function updated(array $before, array $after): int
    {
        return $this->match->sameRow($before, $after) ? 0 : 2;
    }
}
