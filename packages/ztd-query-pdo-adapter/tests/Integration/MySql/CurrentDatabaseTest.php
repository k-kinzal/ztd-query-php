<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

use Container\Endpoint;
use Container\MySqlRelease;
use PDO;
use PDOException;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Large;
use PHPUnit\Framework\TestCase;
use Tests\Fake\Rows;
use ZtdQuery\Adapter\Pdo\ZtdPdo;
use ZtdQuery\Adapter\Pdo\ZtdPdoException;
use ZtdQuery\Config\UnknownSchemaBehavior;
use ZtdQuery\Config\UnsupportedSqlBehavior;
use ZtdQuery\Config\ZtdConfig;
use ZtdQuery\Exception\UnsupportedSqlException;

/**
 * @requires extension pdo_mysql
 * @group integration
 * @group mysql
 */
#[CoversNothing]
#[Large]
final class CurrentDatabaseTest extends TestCase
{
    public function testUseSwitchesTheTablesTheSessionReadsAndWritesAsTheServerSwitchesThem(): void
    {
        $endpoint = \Testcontainers\Testcontainers::run(MySqlRelease::fromEnvironment())->getData(Endpoint::class);
        $admin = new PDO($endpoint->dsn(), $endpoint->username, $endpoint->password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $prefix = 'switch_' . bin2hex(random_bytes(6));
        [$a, $b] = ["{$prefix}_a", "{$prefix}_b"];
        $run = static function (PDO $connection) use ($a, $b): array {
            $connection->exec("INSERT INTO contacts (id, name) VALUES (1, 'tenant-a')");
            $connection->exec("USE `$b`");
            $database = Rows::of($connection, 'SELECT DATABASE()', PDO::FETCH_COLUMN)[0];
            $inB = Rows::of($connection, 'SELECT name FROM contacts ORDER BY id');
            $connection->exec("INSERT INTO contacts (id, name) VALUES (2, 'tenant-b')");
            $prepared = $connection->prepare('SELECT name FROM contacts WHERE id = ?');
            $prepared->execute([2]);
            $preparedInB = $prepared->fetchAll(PDO::FETCH_ASSOC);
            $connection->exec("USE `$a`");
            $inA = Rows::of($connection, 'SELECT name FROM contacts ORDER BY id');

            return [$database, $inB, $preparedInB, $inA];
        };
        try {
            $admin->exec("CREATE DATABASE `$a`");
            $admin->exec("CREATE DATABASE `$b`");
            $admin->exec("CREATE TABLE `$a`.contacts (id INT PRIMARY KEY, name VARCHAR(30) NOT NULL)");
            $admin->exec("CREATE TABLE `$b`.contacts (id INT PRIMARY KEY, name VARCHAR(30) NOT NULL)");
            $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s', $endpoint->host, $endpoint->port, $a);
            $native = $run(new PDO($dsn, $endpoint->username, $endpoint->password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]));
            $nativeCounts = Rows::of($admin, "SELECT (SELECT COUNT(*) FROM `$a`.contacts) AS a, (SELECT COUNT(*) FROM `$b`.contacts) AS b");
            $admin->exec("DELETE FROM `$a`.contacts");
            $admin->exec("DELETE FROM `$b`.contacts");
            $ztd = $run(new ZtdPdo($dsn, $endpoint->username, $endpoint->password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]));
            $ztdCounts = Rows::of($admin, "SELECT (SELECT COUNT(*) FROM `$a`.contacts) AS a, (SELECT COUNT(*) FROM `$b`.contacts) AS b");
        } finally {
            $admin->exec("DROP DATABASE IF EXISTS `$a`");
            $admin->exec("DROP DATABASE IF EXISTS `$b`");
        }

        self::assertSame([$b, [], [['name' => 'tenant-b']], [['name' => 'tenant-a']]], $native);
        self::assertSame($native, $ztd);
        self::assertEquals([['a' => 1, 'b' => 1]], $nativeCounts);
        self::assertEquals([['a' => 0, 'b' => 0]], $ztdCounts);
    }

    public function testTablesCreatedInTwoDatabasesAreTwoTables(): void
    {
        $endpoint = \Testcontainers\Testcontainers::run(MySqlRelease::fromEnvironment())->getData(Endpoint::class);
        $admin = new PDO($endpoint->dsn(), $endpoint->username, $endpoint->password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $prefix = 'switch_' . bin2hex(random_bytes(6));
        [$a, $b] = ["{$prefix}_a", "{$prefix}_b"];
        try {
            $admin->exec("CREATE DATABASE `$a`");
            $admin->exec("CREATE DATABASE `$b`");
            $ztd = new ZtdPdo(sprintf('mysql:host=%s;port=%d;dbname=%s', $endpoint->host, $endpoint->port, $a), $endpoint->username, $endpoint->password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            $ztd->exec('CREATE TABLE contacts (id INT PRIMARY KEY, name VARCHAR(30) NOT NULL)');
            $ztd->exec("INSERT INTO contacts VALUES (1, 'tenant-a')");
            $ztd->exec("USE `$b`");
            $ztd->exec('CREATE TABLE contacts (id INT PRIMARY KEY, label VARCHAR(30) NOT NULL)');
            $ztd->exec("INSERT INTO contacts VALUES (2, 'tenant-b')");
            $inB = Rows::of($ztd, 'SELECT * FROM contacts');
            $ztd->exec("USE `$a`");
            $inA = Rows::of($ztd, 'SELECT * FROM contacts');
            $physical = Rows::of($admin, "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema IN ('$a', '$b')", PDO::FETCH_COLUMN)[0];
        } finally {
            $admin->exec("DROP DATABASE IF EXISTS `$a`");
            $admin->exec("DROP DATABASE IF EXISTS `$b`");
        }

        self::assertSame([['id' => 2, 'label' => 'tenant-b']], $inB);
        self::assertSame([['id' => 1, 'name' => 'tenant-a']], $inA);
        self::assertEquals(0, $physical);
    }

    public function testAUseTheServerRefusesKeepsTheCurrentDatabase(): void
    {
        $endpoint = \Testcontainers\Testcontainers::run(MySqlRelease::fromEnvironment())->getData(Endpoint::class);
        $admin = new PDO($endpoint->dsn(), $endpoint->username, $endpoint->password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $a = 'switch_' . bin2hex(random_bytes(6));
        $missing = $a . '_missing';
        $run = static function (PDO $connection) use ($missing): array {
            $connection->exec("INSERT INTO contacts (id, name) VALUES (1, 'tenant-a')");
            try {
                $connection->exec("USE `$missing`");
                $error = null;
            } catch (PDOException $exception) {
                $error = [$exception->getCode(), $exception->errorInfo[1] ?? null];
            }

            return [$error, Rows::of($connection, 'SELECT name FROM contacts')];
        };
        try {
            $admin->exec("CREATE DATABASE `$a`");
            $admin->exec("CREATE TABLE `$a`.contacts (id INT PRIMARY KEY, name VARCHAR(30) NOT NULL)");
            $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s', $endpoint->host, $endpoint->port, $a);
            $native = $run(new PDO($dsn, $endpoint->username, $endpoint->password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]));
            $admin->exec("DELETE FROM `$a`.contacts");
            $ztd = $run(new ZtdPdo($dsn, $endpoint->username, $endpoint->password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]));
        } finally {
            $admin->exec("DROP DATABASE IF EXISTS `$a`");
        }

        self::assertSame([['42000', 1049], [['name' => 'tenant-a']]], $native);
        self::assertSame($native, $ztd);
    }

    public function testATableOfTheDatabaseSwitchedFromIsRefusedRatherThanReadFromThePhysicalTable(): void
    {
        $endpoint = \Testcontainers\Testcontainers::run(MySqlRelease::fromEnvironment())->getData(Endpoint::class);
        $admin = new PDO($endpoint->dsn(), $endpoint->username, $endpoint->password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $prefix = 'switch_' . bin2hex(random_bytes(6));
        [$a, $b] = ["{$prefix}_a", "{$prefix}_b"];
        try {
            $admin->exec("CREATE DATABASE `$a`");
            $admin->exec("CREATE DATABASE `$b`");
            $admin->exec("CREATE TABLE `$a`.contacts (id INT PRIMARY KEY, name VARCHAR(30) NOT NULL)");
            $admin->exec("CREATE TABLE `$b`.contacts (id INT PRIMARY KEY, name VARCHAR(30) NOT NULL)");
            $ztd = new ZtdPdo(
                sprintf('mysql:host=%s;port=%d;dbname=%s', $endpoint->host, $endpoint->port, $a),
                $endpoint->username,
                $endpoint->password,
                [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
                new ZtdConfig(UnsupportedSqlBehavior::Exception, UnknownSchemaBehavior::Passthrough),
            );
            $ztd->exec("INSERT INTO contacts (id, name) VALUES (1, 'tenant-a')");
            $ztd->exec("USE `$b`");
            $current = Rows::of($ztd, "SELECT name FROM `$b`.contacts");
            try {
                $ztd->query("SELECT name FROM `$a`.contacts");
                $refusal = null;
            } catch (ZtdPdoException $exception) {
                $refusal = $exception->getPrevious()?->getPrevious();
            }
        } finally {
            $admin->exec("DROP DATABASE IF EXISTS `$a`");
            $admin->exec("DROP DATABASE IF EXISTS `$b`");
        }

        self::assertSame([], $current);
        self::assertInstanceOf(UnsupportedSqlException::class, $refusal);
        self::assertStringContainsString("Table $a.contacts of a database other than the current one", $refusal->getMessage());
    }
}
