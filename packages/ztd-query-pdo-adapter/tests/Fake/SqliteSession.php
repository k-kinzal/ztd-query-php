<?php

declare(strict_types=1);

namespace Tests\Fake;

use PDO;
use PDOException;

/**
 * Runs SQLite statements one at a time and records what each comes to, for comparing ZtdPdo with SQLite.
 */
final class SqliteSession
{
    /**
     * Opens an empty in-memory database that throws on failure.
     */
    public static function connect(): PDO
    {
        return new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    }

    /**
     * Runs statements that must succeed.
     *
     * @param list<string> $statements
     * @throws PDOException When a statement fails.
     */
    public static function run(PDO $pdo, array $statements): void
    {
        foreach ($statements as $sql) {
            $pdo->exec($sql);
        }
    }

    /**
     * Runs statements in turn, and returns what each comes to, keyed by its position and text.
     *
     * A statement comes to the sorted rows of a query, the number of rows a write changes, `ran` for a schema or
     * transaction statement, or `refused`. The count PDO reports for a schema statement is left out: SQLite reports
     * the count of the write before it. Only the refusal is recorded, not its message, because ZTD reports in its
     * own words what it refuses.
     *
     * @param list<string> $statements
     * @return array<string, int|string|list<string>>
     */
    public static function replay(PDO $pdo, array $statements): array
    {
        $outcomes = [];
        foreach ($statements as $position => $sql) {
            $outcomes[($position + 1) . '. ' . $sql] = self::outcome($pdo, $sql);
        }

        return $outcomes;
    }

    /**
     * Returns what one statement comes to, as replay() records it.
     *
     * @return int|string|list<string>
     */
    public static function outcome(PDO $pdo, string $sql): int|string|array
    {
        try {
            if (str_starts_with($sql, 'SELECT')) {
                return PostgreSqlParity::rows($pdo, $sql);
            }
            $changed = $pdo->exec($sql);

            return preg_match('/\A(INSERT|REPLACE|UPDATE|DELETE)\b/', $sql) === 1 ? (int) $changed : 'ran';
        } catch (PDOException) {
            return 'refused';
        }
    }
}
