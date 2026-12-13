<?php

declare(strict_types=1);

namespace Tests\Fake;

use PDO;
use PDOException;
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
     * connection it wraps, which is how an application changes a setting ZTD does not see. `beginTransaction()`,
     * `commit()` and `rollBack()` call those methods. A transaction statement or method is described by whether it
     * failed and whether a transaction is open after it, because the count of changed rows a driver reports for one
     * is left over from the last write. A SELECT is described by the rows it reads, any other statement by the count
     * of rows it changed. A statement is run with `query()`, or with `exec()` or `prepare()` and `execute()` when it is
     * written after `exec: ` or `prepare: `.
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
            $method = preg_match('/^(exec|prepare): (.*)$/s', $sql, $match) === 1 ? $match[1] : 'query';
            $sql = $match[2] ?? $sql;
            $outcomes[] = preg_match('/^\s*(?:BEGIN|START|COMMIT|END|ROLLBACK|ABORT|SAVEPOINT|RELEASE|beginTransaction\(\)|commit\(\)|rollBack\(\))/i', $sql) === 1
                ? self::transaction($pdo, $sql)
                : PostgreSqlParity::outcomeBy($pdo, $method, $sql, [], preg_match('/^\s*SELECT\b/i', $sql) !== 1);
        }
        $rows = [];
        foreach ($reads as $name => $sql) {
            $rows[$name] = PostgreSqlParity::rows($pdo, $sql);
        }

        return [$outcomes, $rows];
    }

    /**
     * Runs a transaction statement or method, and answers whether it failed and whether a transaction is open after it.
     *
     * @return array{string, bool}
     */
    public static function transaction(PDO $pdo, string $sql): array
    {
        try {
            $result = match ($sql) {
                'beginTransaction()' => $pdo->beginTransaction(),
                'commit()' => $pdo->commit(),
                'rollBack()' => $pdo->rollBack(),
                default => $pdo->exec($sql) !== false,
            };
            $outcome = $result ? 'ok' : 'failed';
        } catch (PDOException) {
            $outcome = 'error';
        }

        return [$outcome, $pdo->inTransaction()];
    }
}
