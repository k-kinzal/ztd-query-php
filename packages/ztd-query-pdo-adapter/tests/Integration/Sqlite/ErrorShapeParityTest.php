<?php

declare(strict_types=1);

namespace Tests\Integration\Sqlite;

use PDO;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Medium;
use PHPUnit\Framework\TestCase;
use Tests\Fake\ErrorShape;
use ZtdQuery\Adapter\Pdo\ZtdPdo;

#[CoversNothing]
#[Medium]
final class ErrorShapeParityTest extends TestCase
{
    /**
     * @return array<string, array{string, int, string}>
     */
    public static function providerStatements(): array
    {
        return ErrorShape::cases([
            'repeated primary key' => "INSERT INTO t VALUES (1, 20, 'x')",
            'repeated UNIQUE value' => "INSERT INTO t VALUES (2, 10, 'x')",
            'NULL into a NOT NULL column' => 'INSERT INTO t VALUES (3, 30, NULL)',
            'UPDATE to NULL in a NOT NULL column' => 'UPDATE t SET name = NULL WHERE id = 1',
            'child row without its parent' => 'INSERT INTO c VALUES (2, 99)',
            'parent row a child names' => 'DELETE FROM t WHERE id = 1',
            'syntax error in a read' => 'SELEC 1',
            'syntax error in a write' => "INSERT INTO t (id, name VALUES (3, 'x')",
            'statement that ends too early' => 'SELECT 1 FROM',
            'string never closed' => "SELECT 'abc",
            'table that already exists' => 'CREATE TABLE t (id INT)',
            'STRICT column given text' => "INSERT INTO s VALUES (1, 'high')",
            'STRICT column given text on the second row' => "INSERT INTO s VALUES (1, 5), (2, 'high')",
            'STRICT column given text on the second row of a query' => "INSERT INTO s SELECT 1, 5 UNION ALL SELECT 2, 'high'",
            'rowid given text on the second row' => "INSERT INTO t VALUES (5, 50, 'x'), ('six', 60, 'y')",
        ]);
    }

    #[DataProvider('providerStatements')]
    public function testZtdFailsAsSqliteFails(string $sql, int $mode, string $method): void
    {
        $schema = [
            'PRAGMA foreign_keys = ON',
            'CREATE TABLE t (id INTEGER PRIMARY KEY, k INT UNIQUE, name TEXT NOT NULL)',
            'CREATE TABLE c (id INTEGER PRIMARY KEY, pid INT REFERENCES t (id))',
            'CREATE TABLE s (id INTEGER PRIMARY KEY, v INTEGER) STRICT',
        ];
        $rows = ["INSERT INTO t VALUES (1, 10, 'a')", 'INSERT INTO c VALUES (1, 1)'];
        $native = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        ErrorShape::run($native, [...$schema, ...$rows]);
        $raw = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        ErrorShape::run($raw, $schema);
        $ztd = ZtdPdo::fromPdo($raw);
        ErrorShape::run($ztd, $rows);

        self::assertSame(ErrorShape::of($native, $mode, $method, $sql), ErrorShape::of($ztd, $mode, $method, $sql));
    }
}
