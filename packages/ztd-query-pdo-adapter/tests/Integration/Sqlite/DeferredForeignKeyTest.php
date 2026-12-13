<?php

declare(strict_types=1);

namespace Tests\Integration\Sqlite;

use PDO;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Large;
use PHPUnit\Framework\TestCase;
use Tests\Fake\PostgreSqlParity;
use Tests\Fake\Workflow;
use ZtdQuery\Adapter\Pdo\ZtdPdo;

/**
 * @requires extension pdo_sqlite
 */
#[CoversNothing]
#[Large]
final class DeferredForeignKeyTest extends TestCase
{
    /**
     * @return iterable<string, array{string, bool, string, list<array{string|null, string}>}>
     */
    public static function providerWorkflows(): iterable
    {
        $deferred = 'DEFERRABLE INITIALLY DEFERRED';
        $workflows = [
            '#678 child first, then parent, then commit' => [$deferred, ['beginTransaction()', 'INSERT INTO items (id, order_id) VALUES (2, 2)', 'SELECT * FROM items', 'INSERT INTO orders (id) VALUES (2)', 'commit()']],
            'parent first' => [$deferred, ['beginTransaction()', 'INSERT INTO orders (id) VALUES (2)', 'INSERT INTO items (id, order_id) VALUES (2, 2)', 'commit()']],
            'orphan at commit, repaired, committed again' => [$deferred, ['beginTransaction()', 'INSERT INTO items (id, order_id) VALUES (2, 2)', 'commit()', 'INSERT INTO orders (id) VALUES (2)', 'commit()']],
            'orphan at commit, rolled back' => [$deferred, ['beginTransaction()', 'INSERT INTO items (id, order_id) VALUES (2, 2)', 'commit()', 'rollBack()']],
            'orphan at SQL COMMIT' => [$deferred, ['BEGIN', 'INSERT INTO items (id, order_id) VALUES (2, 2)', 'COMMIT', 'ROLLBACK']],
            'orphan at SQL END' => [$deferred, ['BEGIN', 'INSERT INTO items (id, order_id) VALUES (2, 2)', 'END', 'INSERT INTO orders (id) VALUES (2)', 'END']],
            'autocommit orphan' => [$deferred, ['INSERT INTO items (id, order_id) VALUES (2, 2)']],
            'orphan update fixed before commit' => [$deferred, ['beginTransaction()', 'INSERT INTO items (id, order_id) VALUES (2, 2)', 'UPDATE items SET order_id = 1 WHERE id = 2', 'commit()']],
            'immediate statement while a deferred key dangles' => [$deferred, ['beginTransaction()', 'INSERT INTO items (id, order_id) VALUES (2, 2)', 'UPDATE items SET order_id = 1 WHERE id = 1', 'commit()', 'rollBack()']],
            'parent deleted in a transaction' => [$deferred, ['beginTransaction()', 'DELETE FROM orders WHERE id = 1', 'SELECT * FROM items', 'commit()', 'rollBack()']],
            'parent deleted and put back' => [$deferred, ['beginTransaction()', 'DELETE FROM orders WHERE id = 1', 'INSERT INTO orders (id) VALUES (1)', 'commit()']],
            'parent deleted ON DELETE RESTRICT' => ['ON DELETE RESTRICT ' . $deferred, ['beginTransaction()', 'DELETE FROM orders WHERE id = 1', 'rollBack()']],
            'parent deleted ON DELETE CASCADE' => ['ON DELETE CASCADE ' . $deferred, ['beginTransaction()', 'DELETE FROM orders WHERE id = 1', 'SELECT * FROM items', 'commit()']],
            'savepoint begins the transaction, release commits it' => [$deferred, ['SAVEPOINT a', 'INSERT INTO items (id, order_id) VALUES (2, 2)', 'RELEASE a', 'ROLLBACK']],
            'nested savepoint released' => [$deferred, ['BEGIN', 'SAVEPOINT a', 'INSERT INTO items (id, order_id) VALUES (2, 2)', 'RELEASE a', 'COMMIT', 'ROLLBACK']],
            'rolled back to a savepoint' => [$deferred, ['beginTransaction()', 'SAVEPOINT a', 'INSERT INTO items (id, order_id) VALUES (2, 2)', 'ROLLBACK TO a', 'commit()']],
            'DEFERRABLE alone' => ['DEFERRABLE', ['beginTransaction()', 'INSERT INTO items (id, order_id) VALUES (2, 2)', 'rollBack()']],
            'DEFERRABLE INITIALLY IMMEDIATE' => ['DEFERRABLE INITIALLY IMMEDIATE', ['beginTransaction()', 'INSERT INTO items (id, order_id) VALUES (2, 2)', 'INSERT INTO orders (id) VALUES (2)', 'INSERT INTO items (id, order_id) VALUES (2, 2)', 'commit()']],
            'NOT DEFERRABLE INITIALLY DEFERRED' => ['NOT DEFERRABLE INITIALLY DEFERRED', ['beginTransaction()', 'INSERT INTO items (id, order_id) VALUES (2, 2)', 'rollBack()']],
            'deferred, foreign_keys off' => [$deferred, [[null, 'beginTransaction()'], [null, 'INSERT INTO items (id, order_id) VALUES (2, 2)'], [null, 'commit()']], 'PRAGMA foreign_keys = OFF'],
        ];
        foreach ($workflows as $name => $workflow) {
            [$timing, $steps] = $workflow;
            $setting = $workflow[2] ?? 'PRAGMA foreign_keys = ON';
            $steps = array_map(static fn (array|string $step): array => is_array($step) ? $step : [null, $step], $steps);
            yield "$name, session tables" => [$setting, false, $timing, $steps];
            yield "$name, physical tables" => [$setting, true, $timing, $steps];
        }
        yield 'deferral declared on a later column applies to the last foreign key' => ['PRAGMA foreign_keys = ON', false, ', note INTEGER DEFERRABLE INITIALLY DEFERRED', [
            [null, 'beginTransaction()'], [null, 'INSERT INTO items (id, order_id) VALUES (2, 2)'], [null, 'INSERT INTO orders (id) VALUES (2)'], [null, 'commit()'],
        ]];
    }

    /**
     * @param list<array{string|null, string}> $steps
     */
    #[DataProvider('providerWorkflows')]
    public function testZtdChecksDeferredForeignKeysWhenSqliteDoes(string $setting, bool $physical, string $timing, array $steps): void
    {
        $options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC];
        $schema = "CREATE TABLE orders (id INTEGER PRIMARY KEY); CREATE TABLE items (id INTEGER PRIMARY KEY, order_id INTEGER REFERENCES orders(id) $timing)";
        $seed = 'INSERT INTO orders (id) VALUES (1); INSERT INTO items (id, order_id) VALUES (1, 1)';
        $reads = ['orders' => 'SELECT * FROM orders', 'items' => 'SELECT * FROM items'];
        $native = new PDO('sqlite::memory:', null, null, $options);
        $native->exec($setting);
        $native->exec($schema);
        $native->exec($seed);
        $raw = new PDO('sqlite::memory:', null, null, $options);
        $raw->exec($setting);
        $raw->exec($physical ? $schema : 'SELECT 1');
        $ztd = ZtdPdo::fromPdo($raw);
        $ztd->exec($physical ? 'SELECT 1' : $schema);
        $ztd->exec($seed);

        self::assertSame(Workflow::run($native, $native, $steps, $reads), Workflow::run($raw, $ztd, $steps, $reads));
        self::assertSame($physical ? ['{"id":1}'] : [], PostgreSqlParity::rows($raw, "SELECT 1 AS id FROM sqlite_master WHERE name = 'items'"));
        self::assertSame([], $physical ? PostgreSqlParity::rows($raw, 'SELECT * FROM items') : []);
    }
}
