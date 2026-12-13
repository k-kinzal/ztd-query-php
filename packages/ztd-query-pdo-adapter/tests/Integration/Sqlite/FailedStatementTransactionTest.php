<?php

declare(strict_types=1);

namespace Tests\Integration\Sqlite;

use PDO;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Large;
use PHPUnit\Framework\TestCase;
use Tests\Fake\Workflow;
use ZtdQuery\Adapter\Pdo\ZtdPdo;

/**
 * @requires extension pdo_sqlite
 */
#[CoversNothing]
#[Large]
final class FailedStatementTransactionTest extends TestCase
{
    /**
     * @return iterable<string, array{list<array{string|null, string}>}>
     */
    public static function providerWorkflows(): iterable
    {
        $after = ["INSERT INTO customers VALUES (4, 'd@example.test')", 'SELECT COUNT(*) AS n FROM customers'];
        $workflows = [
            'primary key duplicate, then commit()' => ['beginTransaction()', "INSERT INTO customers VALUES (2, 'b@example.test')", "INSERT INTO customers VALUES (1, 'other@example.test')", ...$after, 'commit()'],
            'UNIQUE duplicate through a prepared statement' => ['beginTransaction()', "prepare: INSERT INTO customers VALUES (3, 'a@example.test')", ...$after, 'commit()'],
            'NOT NULL violation through exec(), then SQL COMMIT' => ['BEGIN', 'exec: INSERT INTO customers VALUES (3, NULL)', ...$after, 'COMMIT'],
            'savepoint statements after the error' => ['beginTransaction()', 'SAVEPOINT s', "INSERT INTO customers VALUES (1, 'x')", 'SAVEPOINT t', 'RELEASE t', "INSERT INTO customers VALUES (2, 'b@example.test')", 'commit()'],
        ];
        foreach ($workflows as $name => $steps) {
            yield $name => [array_map(static fn (string $step): array => [null, $step], $steps)];
        }
    }

    /**
     * @param list<array{string|null, string}> $steps
     */
    #[DataProvider('providerWorkflows')]
    public function testZtdLetsTheTransactionGoOnAfterAFailedStatementAsSqliteDoes(array $steps): void
    {
        $options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC];
        $schema = 'CREATE TABLE customers (id INTEGER PRIMARY KEY, email VARCHAR(100) NOT NULL UNIQUE)';
        $seed = "INSERT INTO customers VALUES (1, 'a@example.test')";
        $reads = ['customers' => 'SELECT * FROM customers'];
        $native = new PDO('sqlite::memory:', null, null, $options);
        $native->exec($schema);
        $native->exec($seed);
        $ztd = ZtdPdo::fromPdo(new PDO('sqlite::memory:', null, null, $options));
        $ztd->exec($schema);
        $ztd->exec($seed);

        self::assertSame(Workflow::run($native, $native, $steps, $reads), Workflow::run($ztd, $ztd, $steps, $reads));
    }
}
