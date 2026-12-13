<?php

declare(strict_types=1);

namespace Tests\Integration\PostgreSql;

use Container\Endpoint;
use Container\PostgreSqlRelease;
use PDO;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Large;
use PHPUnit\Framework\TestCase;
use Tests\Fake\PostgreSqlParity;
use Tests\Fake\Workflow;
use ZtdQuery\Adapter\Pdo\ZtdPdo;

/**
 * @requires extension pdo_pgsql
 * @group integration
 * @group postgres
 */
#[CoversNothing]
#[Large]
final class AbortedTransactionTest extends TestCase
{
    /**
     * @return iterable<string, array{bool, list<array{string|null, string}>}>
     */
    public static function providerWorkflows(): iterable
    {
        $after = ["INSERT INTO customers VALUES (4, 'd@example.test')", 'SELECT COUNT(*) AS n FROM customers'];
        $workflows = [
            '#620 primary key duplicate, then commit()' => ['beginTransaction()', "INSERT INTO customers VALUES (2, 'b@example.test')", "INSERT INTO customers VALUES (1, 'other@example.test')", ...$after, 'commit()'],
            '#620 UNIQUE duplicate through a prepared statement' => ['beginTransaction()', "INSERT INTO customers VALUES (2, 'b@example.test')", "prepare: INSERT INTO customers VALUES (3, 'a@example.test')", ...$after, 'commit()'],
            '#620 NOT NULL violation through exec()' => ['beginTransaction()', "INSERT INTO customers VALUES (2, 'b@example.test')", 'exec: INSERT INTO customers VALUES (3, NULL)', ...$after, 'commit()'],
            '#620 error from the server' => ['beginTransaction()', "INSERT INTO customers VALUES (2, 'b@example.test')", 'SELECT 1 / 0 AS n', ...$after, 'commit()'],
            'rolled back after the error' => ['beginTransaction()', "INSERT INTO customers VALUES (2, 'b@example.test')", "INSERT INTO customers VALUES (1, 'x')", 'rollBack()', ...$after],
            'SQL COMMIT after the error' => ['BEGIN', "INSERT INTO customers VALUES (2, 'b@example.test')", "INSERT INTO customers VALUES (1, 'x')", 'COMMIT', ...$after],
            'END after the error' => ['START TRANSACTION', "INSERT INTO customers VALUES (2, 'b@example.test')", "INSERT INTO customers VALUES (1, 'x')", 'END'],
            'ABORT after the error' => ['BEGIN', "INSERT INTO customers VALUES (2, 'b@example.test')", "INSERT INTO customers VALUES (1, 'x')", 'ABORT', ...$after],
            'rolled back to a savepoint taken before the error' => ['beginTransaction()', "INSERT INTO customers VALUES (2, 'b@example.test')", 'SAVEPOINT s', "INSERT INTO customers VALUES (3, 'c@example.test')", "INSERT INTO customers VALUES (1, 'x')", 'ROLLBACK TO SAVEPOINT s', ...$after, 'commit()'],
            'savepoint statements after the error' => ['beginTransaction()', 'SAVEPOINT s', "INSERT INTO customers VALUES (1, 'x')", 'SAVEPOINT t', 'RELEASE SAVEPOINT s', 'ROLLBACK TO SAVEPOINT t', 'ROLLBACK TO SAVEPOINT s', "INSERT INTO customers VALUES (2, 'b@example.test')", 'commit()'],
            'error inside a savepoint released before it' => ['beginTransaction()', 'SAVEPOINT s', "INSERT INTO customers VALUES (2, 'b@example.test')", 'RELEASE SAVEPOINT s', "INSERT INTO customers VALUES (1, 'x')", 'ROLLBACK TO SAVEPOINT s', 'commit()'],
            'error outside a transaction' => ["INSERT INTO customers VALUES (1, 'x')", ...$after],
            'a second transaction after the aborted one' => ['beginTransaction()', "INSERT INTO customers VALUES (1, 'x')", 'commit()', 'beginTransaction()', ...$after, 'commit()'],
        ];
        foreach ($workflows as $name => $steps) {
            $steps = array_map(static fn (string $step): array => [null, $step], $steps);
            yield "$name, session tables" => [false, $steps];
            yield "$name, physical tables" => [true, $steps];
        }
    }

    /**
     * @param list<array{string|null, string}> $steps
     */
    #[DataProvider('providerWorkflows')]
    public function testZtdAbortsTheTransactionWhenPostgreSqlDoes(bool $physical, array $steps): void
    {
        $endpoint = \Testcontainers\Testcontainers::run(PostgreSqlRelease::fromEnvironment())->getData(Endpoint::class);
        $options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false];
        $schema = 'CREATE TABLE customers (id INTEGER PRIMARY KEY, email VARCHAR(100) NOT NULL UNIQUE)';
        $seed = "INSERT INTO customers VALUES (1, 'a@example.test')";
        $reads = ['customers' => 'SELECT * FROM customers'];
        $native = new PDO($endpoint->dsn(), $endpoint->username, $endpoint->password, $options);
        $nativeSchema = PostgreSqlParity::schema($native);
        $raw = new PDO($endpoint->dsn(), $endpoint->username, $endpoint->password, $options);
        $ztdSchema = PostgreSqlParity::schema($raw);

        try {
            $native->exec($schema);
            $native->exec($seed);
            $expected = Workflow::run($native, $native, $steps, $reads);
            $raw->exec($physical ? $schema : 'SELECT 1');
            $ztd = ZtdPdo::fromPdo($raw);
            $ztd->exec($physical ? 'SELECT 1' : $schema);
            $ztd->exec($seed);
            $actual = Workflow::run($raw, $ztd, $steps, $reads);
            $physicalRows = $physical ? PostgreSqlParity::rows($raw, 'SELECT * FROM customers') : [];
        } finally {
            $native->exec(sprintf('DROP SCHEMA IF EXISTS "%s" CASCADE', $nativeSchema));
            $raw->exec(sprintf('DROP SCHEMA IF EXISTS "%s" CASCADE', $ztdSchema));
        }

        self::assertSame($expected, $actual);
        self::assertSame([], $physicalRows);
    }
}
