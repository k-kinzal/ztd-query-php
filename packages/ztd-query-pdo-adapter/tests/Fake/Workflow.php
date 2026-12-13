<?php

declare(strict_types=1);

namespace Tests\Fake;

use PDO;
use RuntimeException;

/**
 * Runs the same statements on two connections and describes what each statement and the final tables came to, for
 * comparing ZtdPdo with the server statement by statement.
 */
final class Workflow
{
    /**
     * Runs each step and answers its outcome, then the rows each query reads.
     *
     * A step is a statement to run on the connection under test, optionally after a statement run directly on the
     * connection it wraps, which is how an application changes a setting ZTD does not see.
     *
     * @param PDO $raw Connection the session is held on
     * @param PDO $pdo Connection the statements are run through: the same connection, or ZtdPdo wrapping it
     * @param list<array{string|null, string}> $steps Statement run on the raw connection first, or null, and the statement
     * @param array<string, string> $reads Queries that read the final state, by name
     *
     * @throws RuntimeException When a read returns no statement.
     * @return array{list<array{string, mixed}>, array<string, list<string>>}
     */
    public static function run(PDO $raw, PDO $pdo, array $steps, array $reads): array
    {
        $outcomes = [];
        foreach ($steps as [$direct, $sql]) {
            if ($direct !== null) {
                $raw->exec($direct);
            }
            $outcomes[] = PostgreSqlParity::outcome($pdo, $sql, true);
        }
        $rows = [];
        foreach ($reads as $name => $sql) {
            $rows[$name] = PostgreSqlParity::rows($pdo, $sql);
        }

        return [$outcomes, $rows];
    }
}
