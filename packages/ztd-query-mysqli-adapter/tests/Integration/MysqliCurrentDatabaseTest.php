<?php

declare(strict_types=1);

namespace Tests\Integration;

use Closure;
use Container\Endpoint;
use Container\MySqlRelease;
use mysqli;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Large;
use PHPUnit\Framework\TestCase;
use Testcontainers\Testcontainers;
use Tests\Fake\MysqliRows;
use ZtdQuery\Adapter\Mysqli\ZtdMysqli;

#[CoversNothing]
#[Large]
final class MysqliCurrentDatabaseTest extends TestCase
{
    /**
     * @return iterable<string, array{Closure(mysqli, string, Endpoint): mixed}>
     */
    public static function providerSwitches(): iterable
    {
        yield 'select_db()' => [static fn (mysqli $connection, string $database, Endpoint $endpoint): bool => $connection->select_db($database)];
        yield 'USE' => [static fn (mysqli $connection, string $database, Endpoint $endpoint): mixed => $connection->query("USE `$database`")];
        yield 'change_user()' => [static fn (mysqli $connection, string $database, Endpoint $endpoint): bool => $connection->change_user($endpoint->username, $endpoint->password, $database)];
    }

    /**
     * @param Closure(mysqli, string, Endpoint): mixed $switch
     */
    #[DataProvider('providerSwitches')]
    public function testASwitchOfTheCurrentDatabaseSwitchesTheTablesTheSessionReadsAndWrites(Closure $switch): void
    {
        $endpoint = Testcontainers::run(MySqlRelease::fromEnvironment())->getData(Endpoint::class);
        $admin = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        $prefix = 'switch_' . bin2hex(random_bytes(6));
        [$a, $b] = ["{$prefix}_a", "{$prefix}_b"];
        $run = static function (mysqli $connection) use ($switch, $a, $b, $endpoint): array {
            $connection->query("INSERT INTO contacts (id, name) VALUES (1, 'tenant-a')");
            $switched = $switch($connection, $b, $endpoint);
            $database = MysqliRows::of($connection, 'SELECT DATABASE() AS current');
            $inB = MysqliRows::of($connection, 'SELECT name FROM contacts ORDER BY id');
            $connection->query("INSERT INTO contacts (id, name) VALUES (2, 'tenant-b')");
            $preparedInB = MysqliRows::prepared($connection, 'SELECT name FROM contacts WHERE id = ?', [2]);
            $switch($connection, $a, $endpoint);
            $inA = MysqliRows::of($connection, 'SELECT name FROM contacts ORDER BY id');

            return [$switched, $database, $inB, $preparedInB, $inA];
        };
        try {
            $admin->query("CREATE DATABASE `$a`");
            $admin->query("CREATE DATABASE `$b`");
            $admin->query("CREATE TABLE `$a`.contacts (id INT PRIMARY KEY, name VARCHAR(30) NOT NULL)");
            $admin->query("CREATE TABLE `$b`.contacts (id INT PRIMARY KEY, name VARCHAR(30) NOT NULL)");
            $native = $run(new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $a, $endpoint->port));
            $nativeCounts = MysqliRows::of($admin, "SELECT (SELECT COUNT(*) FROM `$a`.contacts) AS a, (SELECT COUNT(*) FROM `$b`.contacts) AS b");
            $admin->query("DELETE FROM `$a`.contacts");
            $admin->query("DELETE FROM `$b`.contacts");
            $ztd = $run(new ZtdMysqli($endpoint->host, $endpoint->username, $endpoint->password, $a, $endpoint->port));
            $wrapped = $run(ZtdMysqli::fromMysqli(new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $a, $endpoint->port)));
            $ztdCounts = MysqliRows::of($admin, "SELECT (SELECT COUNT(*) FROM `$a`.contacts) AS a, (SELECT COUNT(*) FROM `$b`.contacts) AS b");
        } finally {
            $admin->query("DROP DATABASE IF EXISTS `$a`");
            $admin->query("DROP DATABASE IF EXISTS `$b`");
        }

        self::assertEquals([true, [['current' => $b]], [], [['name' => 'tenant-b']], [['name' => 'tenant-a']]], $native);
        self::assertSame($native, $ztd);
        self::assertSame($native, $wrapped);
        self::assertEquals([['a' => 1, 'b' => 1]], $nativeCounts);
        self::assertEquals([['a' => 0, 'b' => 0]], $ztdCounts);
    }

    public function testTablesCreatedInTwoDatabasesAreTwoTables(): void
    {
        $endpoint = Testcontainers::run(MySqlRelease::fromEnvironment())->getData(Endpoint::class);
        $admin = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        $prefix = 'switch_' . bin2hex(random_bytes(6));
        [$a, $b] = ["{$prefix}_a", "{$prefix}_b"];
        try {
            $admin->query("CREATE DATABASE `$a`");
            $admin->query("CREATE DATABASE `$b`");
            $ztd = new ZtdMysqli($endpoint->host, $endpoint->username, $endpoint->password, $a, $endpoint->port);
            $ztd->query('CREATE TABLE contacts (id INT PRIMARY KEY, name VARCHAR(30) NOT NULL)');
            $ztd->query("INSERT INTO contacts VALUES (1, 'tenant-a')");
            $ztd->select_db($b);
            $ztd->query('CREATE TABLE contacts (id INT PRIMARY KEY, label VARCHAR(30) NOT NULL)');
            $ztd->query("INSERT INTO contacts VALUES (2, 'tenant-b')");
            $inB = MysqliRows::of($ztd, 'SELECT * FROM contacts');
            $ztd->select_db($a);
            $inA = MysqliRows::of($ztd, 'SELECT * FROM contacts');
            $physical = MysqliRows::of($admin, "SELECT COUNT(*) AS tables FROM information_schema.tables WHERE table_schema IN ('$a', '$b')");
        } finally {
            $admin->query("DROP DATABASE IF EXISTS `$a`");
            $admin->query("DROP DATABASE IF EXISTS `$b`");
        }

        self::assertEquals([['id' => 2, 'label' => 'tenant-b']], $inB);
        self::assertEquals([['id' => 1, 'name' => 'tenant-a']], $inA);
        self::assertEquals([['tables' => 0]], $physical);
    }

    public function testASwitchTheServerRefusesKeepsTheCurrentDatabase(): void
    {
        $endpoint = Testcontainers::run(MySqlRelease::fromEnvironment())->getData(Endpoint::class);
        $admin = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        $a = 'switch_' . bin2hex(random_bytes(6));
        $run = static function (mysqli $connection) use ($a): array {
            $connection->query("INSERT INTO contacts (id, name) VALUES (1, 'tenant-a')");
            $error = MysqliRows::failure(static fn (): bool => $connection->select_db($a . '_missing'));

            return [$error, MysqliRows::of($connection, 'SELECT name FROM contacts')];
        };
        try {
            $admin->query("CREATE DATABASE `$a`");
            $admin->query("CREATE TABLE `$a`.contacts (id INT PRIMARY KEY, name VARCHAR(30) NOT NULL)");
            $native = $run(new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $a, $endpoint->port));
            $admin->query("DELETE FROM `$a`.contacts");
            $ztd = $run(new ZtdMysqli($endpoint->host, $endpoint->username, $endpoint->password, $a, $endpoint->port));
        } finally {
            $admin->query("DROP DATABASE IF EXISTS `$a`");
        }

        self::assertSame([[1049, '42000'], [['name' => 'tenant-a']]], $native);
        self::assertSame($native, $ztd);
    }
}
