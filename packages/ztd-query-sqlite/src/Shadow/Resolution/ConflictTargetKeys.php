<?php

declare(strict_types=1);

namespace ZtdQuery\Platform\Sqlite\Shadow\Resolution;

use ZtdQuery\Exception\Database\DatabaseError;
use ZtdQuery\Exception\InvalidStatementException;
use ZtdQuery\Exception\UnsupportedSqlException;

/**
 * Picks the keys an upsert's conflict target names.
 *
 * `ON CONFLICT (columns)` applies to the one uniqueness constraint over exactly those columns: a row that collides
 * on any other key is an error, not a conflict the upsert resolves. Without a target, every key counts.
 *
 * The keys are the PRIMARY KEY, the UNIQUE constraints and the unique indexes the session knows, which are every key
 * the table has: a target that matches none of them is refused, as SQLite refuses it. A target term that is not a
 * plain column, such as one with a COLLATE clause, is refused as not simulated, because whether it matches a key
 * depends on the collation of the key.
 *
 * @visibility ZtdQuery\Platform\Sqlite
 */
final class ConflictTargetKeys
{
    /**
     * The message SQLite gives for a conflict target that matches no key.
     */
    public const NO_MATCH = 'ON CONFLICT clause does not match any PRIMARY KEY or UNIQUE constraint';

    /**
     * Returns the keys a conflict is looked for on.
     *
     * @param array<string, array<int, string>> $declared Keys the table has, by name
     * @param list<string> $target Columns the conflict target names, or none
     * @param string $sql The statement, for the refusal
     * @return array<string, array<int, string>>
     *
     * @throws InvalidStatementException When the target matches none of the keys
     * @throws UnsupportedSqlException When a target term is not a plain column
     */
    public function of(array $declared, array $target, string $sql): array
    {
        if ($target === []) {
            return $declared;
        }
        foreach ($target as $term) {
            if (preg_match('/\A[A-Za-z_][A-Za-z0-9_$]*\z/', $term) !== 1) {
                throw UnsupportedSqlException::notSimulated($sql, 'ON CONFLICT target with an expression or COLLATE');
            }
        }
        $wanted = self::normalized($target);
        $matches = array_filter($declared, static fn (array $columns): bool => self::normalized($columns) === $wanted);
        if ($matches === []) {
            throw new InvalidStatementException($sql, 'conflict_target', self::NO_MATCH, new DatabaseError('HY000', 1, self::NO_MATCH));
        }

        return $matches;
    }

    /**
     * Returns the columns of a key in a form that compares as SQLite compares names: in any order and any case.
     *
     * A column named twice stays twice: SQLite matches a target to a key only when both name as many columns.
     *
     * @param array<int, string> $columns
     * @return list<string>
     */
    public static function normalized(array $columns): array
    {
        $names = array_map('strtolower', array_values($columns));
        sort($names);

        return $names;
    }
}
