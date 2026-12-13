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
final class DeferredForeignKeyTest extends TestCase
{
    /**
     * @return iterable<string, array{bool, string, list<array{string|null, string}>}>
     */
    public static function providerWorkflows(): iterable
    {
        $deferred = 'DEFERRABLE INITIALLY DEFERRED';
        $workflows = [
            '#1513 child first, then parent, then commit' => [$deferred, ['beginTransaction()', 'INSERT INTO items VALUES (2, 2)', 'SELECT * FROM items', 'INSERT INTO orders VALUES (2)', 'commit()']],
            '#1513 orphan at commit ends the transaction' => [$deferred, ['beginTransaction()', 'INSERT INTO orders VALUES (3)', 'INSERT INTO items VALUES (2, 2)', 'commit()', 'INSERT INTO orders VALUES (4)']],
            'parent first' => [$deferred, ['beginTransaction()', 'INSERT INTO orders VALUES (2)', 'INSERT INTO items VALUES (2, 2)', 'commit()']],
            'autocommit orphan' => [$deferred, ['INSERT INTO items VALUES (2, 2)']],
            'orphan at SQL COMMIT' => [$deferred, ['BEGIN', 'INSERT INTO items VALUES (2, 2)', 'COMMIT', 'INSERT INTO orders VALUES (4)']],
            'orphan at SQL END' => [$deferred, ['START TRANSACTION', 'INSERT INTO items VALUES (2, 2)', 'END']],
            'orphan fixed by an update before commit' => [$deferred, ['beginTransaction()', 'INSERT INTO items VALUES (2, 2)', 'UPDATE items SET order_id = 1 WHERE id = 2', 'commit()']],
            'parent deleted in a transaction' => [$deferred, ['beginTransaction()', 'DELETE FROM orders WHERE id = 1', 'SELECT * FROM items', 'commit()']],
            'parent deleted and put back' => [$deferred, ['beginTransaction()', 'DELETE FROM orders WHERE id = 1', 'INSERT INTO orders VALUES (1)', 'commit()']],
            'parent deleted ON DELETE RESTRICT' => ['ON DELETE RESTRICT ' . $deferred, ['beginTransaction()', 'DELETE FROM orders WHERE id = 1', 'rollBack()']],
            'parent deleted ON DELETE CASCADE' => ['ON DELETE CASCADE ' . $deferred, ['beginTransaction()', 'DELETE FROM orders WHERE id = 1', 'SELECT * FROM items', 'commit()']],
            'rolled back to a savepoint' => [$deferred, ['beginTransaction()', 'SAVEPOINT a', 'INSERT INTO items VALUES (2, 2)', 'ROLLBACK TO SAVEPOINT a', 'commit()']],
            'savepoint released' => [$deferred, ['beginTransaction()', 'SAVEPOINT a', 'INSERT INTO items VALUES (2, 2)', 'RELEASE SAVEPOINT a', 'commit()']],
            'DEFERRABLE alone' => ['DEFERRABLE', ['beginTransaction()', 'INSERT INTO items VALUES (2, 2)', 'rollBack()']],
            'INITIALLY DEFERRED alone' => ['INITIALLY DEFERRED', ['beginTransaction()', 'INSERT INTO items VALUES (2, 2)', 'INSERT INTO orders VALUES (2)', 'commit()']],
            'DEFERRABLE INITIALLY IMMEDIATE' => ['DEFERRABLE INITIALLY IMMEDIATE', ['beginTransaction()', 'INSERT INTO items VALUES (2, 2)', 'rollBack()']],
        ];
        foreach ($workflows as $name => [$timing, $steps]) {
            $steps = array_map(static fn (string $step): array => [null, $step], $steps);
            yield "$name, session tables" => [false, $timing, $steps];
            yield "$name, physical tables" => [true, $timing, $steps];
        }
    }

    /**
     * @param list<array{string|null, string}> $steps
     */
    #[DataProvider('providerWorkflows')]
    public function testZtdChecksDeferredForeignKeysWhenPostgreSqlDoes(bool $physical, string $timing, array $steps): void
    {
        $endpoint = \Testcontainers\Testcontainers::run(PostgreSqlRelease::fromEnvironment())->getData(Endpoint::class);
        $options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false];
        $schema = "CREATE TABLE orders (id INTEGER PRIMARY KEY); CREATE TABLE items (id INTEGER PRIMARY KEY, order_id INTEGER NOT NULL REFERENCES orders(id) $timing)";
        $reads = ['orders' => 'SELECT * FROM orders', 'items' => 'SELECT * FROM items'];
        $native = new PDO($endpoint->dsn(), $endpoint->username, $endpoint->password, $options);
        $nativeSchema = PostgreSqlParity::schema($native);
        $raw = new PDO($endpoint->dsn(), $endpoint->username, $endpoint->password, $options);
        $ztdSchema = PostgreSqlParity::schema($raw);

        try {
            $native->exec($schema);
            $native->exec('INSERT INTO orders VALUES (1)');
            $native->exec('INSERT INTO items VALUES (1, 1)');
            $expected = Workflow::run($native, $native, $steps, $reads);
            $raw->exec($physical ? $schema : 'SELECT 1');
            $ztd = ZtdPdo::fromPdo($raw);
            $ztd->exec($physical ? 'SELECT 1' : $schema);
            $ztd->exec('INSERT INTO orders VALUES (1)');
            $ztd->exec('INSERT INTO items VALUES (1, 1)');
            $actual = Workflow::run($raw, $ztd, $steps, $reads);
            $physicalRows = $physical ? PostgreSqlParity::rows($raw, 'SELECT * FROM items') : [];
        } finally {
            $native->exec(sprintf('DROP SCHEMA IF EXISTS "%s" CASCADE', $nativeSchema));
            $raw->exec(sprintf('DROP SCHEMA IF EXISTS "%s" CASCADE', $ztdSchema));
        }

        self::assertSame($expected, $actual);
        self::assertSame([], $physicalRows);
    }

    public function testAPreparedChildInsertIsCheckedAtCommit(): void
    {
        $endpoint = \Testcontainers\Testcontainers::run(PostgreSqlRelease::fromEnvironment())->getData(Endpoint::class);
        $options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false];
        $raw = new PDO($endpoint->dsn(), $endpoint->username, $endpoint->password, $options);
        $schema = PostgreSqlParity::schema($raw);

        try {
            $ztd = ZtdPdo::fromPdo($raw);
            $ztd->exec('CREATE TABLE orders (id INTEGER PRIMARY KEY)');
            $ztd->exec('CREATE TABLE items (id INTEGER PRIMARY KEY, order_id INTEGER NOT NULL REFERENCES orders(id) DEFERRABLE INITIALLY DEFERRED)');
            $ztd->beginTransaction();
            $insert = $ztd->prepare('INSERT INTO items (id, order_id) VALUES (?, ?)');
            self::assertNotFalse($insert);
            $insert->bindValue(1, 2, PDO::PARAM_INT);
            $insert->bindValue(2, 2, PDO::PARAM_INT);
            $inserted = $insert->execute();
            $ztd->exec('INSERT INTO orders VALUES (2)');
            $committed = $ztd->commit();
            $items = PostgreSqlParity::rows($ztd, 'SELECT * FROM items');
        } finally {
            $raw->exec(sprintf('DROP SCHEMA IF EXISTS "%s" CASCADE', $schema));
        }

        self::assertTrue($inserted);
        self::assertTrue($committed);
        self::assertSame(['{"id":2,"order_id":2}'], $items);
    }
}
