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
final class ForeignKeySettingTest extends TestCase
{
    /**
     * @return iterable<string, array{string|null, list<array{string|null, string}>}>
     */
    public static function providerWorkflows(): iterable
    {
        $schema = [
            [null, 'CREATE TABLE parents (id INTEGER PRIMARY KEY)'],
            [null, 'CREATE TABLE children (id INTEGER PRIMARY KEY, parent_id INTEGER REFERENCES parents(id) ON DELETE CASCADE ON UPDATE CASCADE)'],
            [null, 'CREATE TABLE notes (id INTEGER PRIMARY KEY)'],
            [null, 'INSERT INTO parents (id) VALUES (1)'],
            [null, 'INSERT INTO children (id, parent_id) VALUES (1, 1)'],
            [null, 'INSERT INTO notes (id) VALUES (1)'],
        ];
        $workflows = [
            'orphan insert' => [[null, 'INSERT INTO children (id, parent_id) VALUES (2, 99)']],
            'orphan update' => [[null, 'UPDATE children SET parent_id = 99 WHERE id = 1']],
            'cascading delete' => [[null, 'DELETE FROM parents WHERE id = 1']],
            'cascading key update' => [[null, 'UPDATE parents SET id = 5 WHERE id = 1']],
            // SQLite reports the rows the last write changed for a statement that changes none, so one is written first.
            'REFERENCES column with a non-NULL default on a populated table' => [
                [null, 'DELETE FROM notes WHERE id = 0'],
                [null, 'ALTER TABLE notes ADD COLUMN parent_id INTEGER DEFAULT 99 REFERENCES parents(id)'],
            ],
        ];
        foreach (['default' => null, 'OFF' => 'PRAGMA foreign_keys = OFF', 'ON' => 'PRAGMA foreign_keys = ON'] as $label => $setting) {
            foreach ($workflows as $name => $steps) {
                yield "$name, foreign_keys $label" => [$setting, [...$schema, ...$steps]];
            }
        }
        yield 'setting changed on the wrapped connection between statements' => [null, [
            ...$schema,
            [null, 'INSERT INTO children (id, parent_id) VALUES (2, 99)'],
            ['PRAGMA foreign_keys = ON', 'INSERT INTO children (id, parent_id) VALUES (5, 1)'],
            [null, 'UPDATE children SET id = 7 WHERE id = 2'],
            [null, 'INSERT INTO children (id, parent_id) VALUES (3, 98)'],
            [null, 'INSERT INTO children (id, parent_id) VALUES (6, 99)'],
            ['PRAGMA foreign_keys = OFF', 'INSERT INTO children (id, parent_id) VALUES (4, 97)'],
        ]];
    }

    /**
     * @param list<array{string|null, string}> $steps
     */
    #[DataProvider('providerWorkflows')]
    public function testZtdFollowsTheSettingOfTheWrappedConnection(?string $setting, array $steps): void
    {
        $options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC];
        $reads = ['parents' => 'SELECT * FROM parents', 'children' => 'SELECT * FROM children', 'notes' => 'SELECT * FROM notes'];
        $native = new PDO('sqlite::memory:', null, null, $options);
        $native->exec($setting ?? 'SELECT 1');
        $raw = new PDO('sqlite::memory:', null, null, $options);
        $raw->exec($setting ?? 'SELECT 1');

        self::assertSame(Workflow::run($native, $native, $steps, $reads), Workflow::run($raw, ZtdPdo::fromPdo($raw), $steps, $reads));
        self::assertSame(['{"COUNT(*)":0}'], PostgreSqlParity::rows($raw, "SELECT COUNT(*) FROM sqlite_master WHERE type = 'table'"));
    }

    public function testZtdChecksPhysicalTablesWhileTheSettingIsOn(): void
    {
        $raw = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
        $raw->exec('PRAGMA foreign_keys = ON');
        $raw->exec('CREATE TABLE parents (id INTEGER PRIMARY KEY)');
        $raw->exec('CREATE TABLE children (id INTEGER PRIMARY KEY, parent_id INTEGER REFERENCES parents(id))');
        $ztd = ZtdPdo::fromPdo($raw);
        $ztd->exec('INSERT INTO parents (id) VALUES (1)');

        self::assertSame(['error', 'failed'], PostgreSqlParity::outcome($ztd, 'INSERT INTO children (id, parent_id) VALUES (2, 99)', true));
        $raw->exec('PRAGMA foreign_keys = OFF');
        self::assertSame(['changed', 1], PostgreSqlParity::outcome($ztd, 'INSERT INTO children (id, parent_id) VALUES (2, 99)', true));
        self::assertSame(['{"id":2,"parent_id":99}'], PostgreSqlParity::rows($ztd, 'SELECT * FROM children'));
    }
}
