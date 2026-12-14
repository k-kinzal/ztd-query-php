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
use Tests\Fake\ErrorShape;
use Tests\Fake\PostgreSqlParity;
use ZtdQuery\Adapter\Pdo\ZtdPdo;

/**
 * @requires extension pdo_pgsql
 * @group integration
 * @group postgres
 */
#[CoversNothing]
#[Large]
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
            'syntax error on a later line' => "SELECT 1\nFROM t\nWHERE WHERE",
            'table that already exists' => 'CREATE TABLE t (id INT)',
            'value for a GENERATED ALWAYS identity column' => "INSERT INTO g (id, name) VALUES (1, 'x')",
            'UPDATE of a GENERATED ALWAYS identity column' => 'UPDATE g SET id = 2',
        ]);
    }

    #[DataProvider('providerStatements')]
    public function testZtdFailsAsPostgreSqlFails(string $sql, int $mode, string $method): void
    {
        $endpoint = \Testcontainers\Testcontainers::run(PostgreSqlRelease::fromEnvironment())->getData(Endpoint::class);
        $options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION];
        $native = new PDO($endpoint->dsn(), $endpoint->username, $endpoint->password, $options);
        $nativeSchema = PostgreSqlParity::schema($native);
        $raw = new PDO($endpoint->dsn(), $endpoint->username, $endpoint->password, $options);
        $ztdSchema = PostgreSqlParity::schema($raw);
        $schema = [
            'CREATE TABLE t (id INT PRIMARY KEY, k INT UNIQUE, name TEXT NOT NULL)',
            'CREATE TABLE c (id INT PRIMARY KEY, pid INT REFERENCES t (id))',
            'CREATE TABLE g (id INT GENERATED ALWAYS AS IDENTITY, name TEXT)',
        ];
        $rows = ["INSERT INTO t VALUES (1, 10, 'a')", 'INSERT INTO c VALUES (1, 1)'];

        try {
            ErrorShape::run($native, [...$schema, ...$rows]);
            ErrorShape::run($raw, $schema);
            $ztd = ZtdPdo::fromPdo($raw);
            ErrorShape::run($ztd, $rows);

            self::assertSame(ErrorShape::of($native, $mode, $method, $sql), ErrorShape::of($ztd, $mode, $method, $sql));
            $physical = $raw->query('SELECT COUNT(*) FROM t');
            self::assertNotFalse($physical);
            self::assertSame(0, (int) $physical->fetchColumn());
        } finally {
            $native->exec(sprintf('DROP SCHEMA IF EXISTS "%s" CASCADE', $nativeSchema));
            $raw->exec(sprintf('DROP SCHEMA IF EXISTS "%s" CASCADE', $ztdSchema));
        }
    }
}
