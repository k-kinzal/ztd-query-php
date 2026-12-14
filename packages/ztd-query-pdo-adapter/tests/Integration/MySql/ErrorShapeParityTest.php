<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

use Container\Endpoint;
use Container\MySqlRelease;
use PDO;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Large;
use PHPUnit\Framework\TestCase;
use Tests\Fake\ErrorShape;
use ZtdQuery\Adapter\Pdo\ZtdPdo;

/**
 * @requires extension pdo_mysql
 * @group integration
 * @group mysql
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
            'table that already exists' => 'CREATE TABLE t (id INT)',
            'DELETE target naming no table' => 'DELETE x FROM t',
        ]);
    }

    #[DataProvider('providerStatements')]
    public function testZtdFailsAsMySqlFails(string $sql, int $mode, string $method): void
    {
        $endpoint = \Testcontainers\Testcontainers::run(MySqlRelease::fromEnvironment())->getData(Endpoint::class);
        $options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION];
        $nativeDatabase = 'ztd_' . bin2hex(random_bytes(8));
        $ztdDatabase = 'ztd_' . bin2hex(random_bytes(8));
        $native = new PDO($endpoint->dsn(), $endpoint->username, $endpoint->password, $options);
        $raw = new PDO($endpoint->dsn(), $endpoint->username, $endpoint->password, $options);
        $schema = [
            'CREATE TABLE t (id INT PRIMARY KEY, k INT UNIQUE, name VARCHAR(20) NOT NULL) ENGINE=InnoDB',
            'CREATE TABLE c (id INT PRIMARY KEY, pid INT, FOREIGN KEY (pid) REFERENCES t (id)) ENGINE=InnoDB',
        ];
        $rows = ["INSERT INTO t VALUES (1, 10, 'a')", 'INSERT INTO c VALUES (1, 1)'];

        try {
            ErrorShape::run($native, [sprintf('CREATE DATABASE `%s`', $nativeDatabase), sprintf('USE `%s`', $nativeDatabase), ...$schema, ...$rows]);
            ErrorShape::run($raw, [sprintf('CREATE DATABASE `%s`', $ztdDatabase), sprintf('USE `%s`', $ztdDatabase), ...$schema]);
            $ztd = ZtdPdo::fromPdo($raw);
            ErrorShape::run($ztd, $rows);

            $expected = (string) json_encode(ErrorShape::of($native, $mode, $method, $sql));
            $actual = (string) json_encode(ErrorShape::of($ztd, $mode, $method, $sql));

            self::assertSame(str_replace($nativeDatabase, 'db', $expected), str_replace($ztdDatabase, 'db', $actual));
            $physical = $raw->query('SELECT COUNT(*) FROM t');
            self::assertNotFalse($physical);
            self::assertSame(0, (int) $physical->fetchColumn());
        } finally {
            $native->exec(sprintf('DROP DATABASE IF EXISTS `%s`', $nativeDatabase));
            $raw->exec(sprintf('DROP DATABASE IF EXISTS `%s`', $ztdDatabase));
        }
    }
}
