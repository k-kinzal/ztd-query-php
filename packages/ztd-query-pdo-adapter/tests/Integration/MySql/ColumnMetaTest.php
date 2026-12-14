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
use Tests\Fake\ColumnMetas;
use ZtdQuery\Adapter\Pdo\ZtdPdo;

#[CoversNothing]
#[Large]
final class ColumnMetaTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string, bool, bool}>
     */
    public static function providerReads(): iterable
    {
        foreach (['emulated' => true, 'server-side' => false] as $prepares => $emulated) {
            foreach (['query()' => false, 'prepare() and execute()' => true] as $how => $prepared) {
                yield "every column through $how with $prepares prepares" => ['SELECT * FROM meta', 'utf8mb4', $prepared, $emulated];
                yield "columns of an aliased table through $how with $prepares prepares" => ['SELECT m.id AS k, m.name, email, m.active FROM meta AS m WHERE m.id > 0 ORDER BY m.name', 'utf8mb4', $prepared, $emulated];
                yield "columns of a grouped read and its aggregates through $how with $prepares prepares" => ['SELECT qty, active, COUNT(*) AS n, MAX(price) FROM meta WHERE id IN (SELECT id FROM meta) GROUP BY qty, active', 'utf8mb4', $prepared, $emulated];
                yield "every column in a one-byte result character set through $how with $prepares prepares" => ['SELECT * FROM meta', 'latin1', $prepared, $emulated];
            }
        }
        yield 'the columns of #489' => ['SELECT id, name, qty, price, weight, active FROM meta ORDER BY id', 'utf8mb4', false, true];
    }

    #[DataProvider('providerReads')]
    public function testGetColumnMetaReportsTheMetadataMySqlReports(string $query, string $charset, bool $prepared, bool $emulated): void
    {
        $raw = ColumnMetas::connect($charset, $emulated);
        $raw->exec(ColumnMetas::table());
        try {
            $raw->exec(ColumnMetas::rows());
            $expected = ColumnMetas::of($raw, $query, $prepared);
            $raw->exec('DROP TABLE meta');

            $ztd = ZtdPdo::fromPdo($raw);
            $ztd->exec(ColumnMetas::table());
            $ztd->exec(ColumnMetas::rows());

            self::assertSame($expected, ColumnMetas::of($ztd, $query, $prepared));
        } finally {
            $raw->exec('DROP TABLE IF EXISTS meta');
        }
    }

    public function testGetColumnMetaOfAConnectionZtdPdoOpensReportsTheMetadataMySqlReports(): void
    {
        $endpoint = \Testcontainers\Testcontainers::run(MySqlRelease::fromEnvironment())->getData(Endpoint::class);
        $raw = ColumnMetas::connect('utf8mb4', true);
        $raw->exec('CREATE TABLE meta (id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(50) NOT NULL, active BOOLEAN NOT NULL DEFAULT TRUE)');
        try {
            $raw->exec("INSERT INTO meta (name) VALUES ('a'), ('b')");
            $expected = ColumnMetas::of($raw, 'SELECT id, name, active FROM meta', false);
        } finally {
            $raw->exec('DROP TABLE IF EXISTS meta');
        }

        $ztd = new ZtdPdo($endpoint->dsn(), $endpoint->username, $endpoint->password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $ztd->exec('CREATE TABLE meta (id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(50) NOT NULL, active BOOLEAN NOT NULL DEFAULT TRUE)');
        $ztd->exec("INSERT INTO meta (name) VALUES ('a'), ('b')");

        self::assertSame($expected, ColumnMetas::of($ztd, 'SELECT id, name, active FROM meta', false));
    }
}
