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
use ZtdQuery\Adapter\Pdo\ZtdPdo;

#[CoversNothing]
#[Large]
final class ParameterOrderTest extends TestCase
{
    /**
     * @return iterable<string, array{bool}>
     */
    public static function providerPrepares(): iterable
    {
        yield 'emulated prepares' => [true];
        yield 'native prepares' => [false];
    }

    #[DataProvider('providerPrepares')]
    public function testInsertWithReorderedColumnsBindsEachValueToItsColumn(bool $emulated): void
    {
        $endpoint = \Testcontainers\Testcontainers::run(MySqlRelease::fromEnvironment())->getData(Endpoint::class);
        $raw = new PDO(
            $endpoint->dsn(),
            $endpoint->username,
            $endpoint->password,
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => $emulated, PDO::ATTR_STRINGIFY_FETCHES => false],
        );
        $database = 'ztd_' . bin2hex(random_bytes(8));
        $raw->exec(sprintf('CREATE DATABASE `%s` CHARACTER SET utf8mb4', $database));
        $raw->exec(sprintf('USE `%s`', $database));

        try {
            $raw->exec('CREATE TABLE accounts (id INT PRIMARY KEY, name VARCHAR(20), score INT)');
            $ztd = ZtdPdo::fromPdo($raw);
            $ztd->exec("INSERT INTO accounts VALUES (1, 'alice', 10), (2, 'bob', 20)");

            $insert = $ztd->prepare('INSERT INTO accounts (name, id) VALUES (?, ?)');
            self::assertNotFalse($insert);
            self::assertTrue($insert->execute(['carol', 3]));

            $rows = $ztd->query('SELECT id, name, score FROM accounts WHERE id = 3');
            self::assertNotFalse($rows);
            self::assertSame([['id' => 3, 'name' => 'carol', 'score' => null]], $rows->fetchAll(PDO::FETCH_ASSOC));

            $physical = $raw->query('SELECT COUNT(*) AS c FROM accounts');
            self::assertNotFalse($physical);
            self::assertSame([['c' => 0]], $physical->fetchAll(PDO::FETCH_ASSOC));
        } finally {
            $raw->exec(sprintf('DROP DATABASE IF EXISTS `%s`', $database));
        }
    }

    #[DataProvider('providerPrepares')]
    public function testUpdateWithParametersInJoinAndSetBindsInWrittenOrder(bool $emulated): void
    {
        $endpoint = \Testcontainers\Testcontainers::run(MySqlRelease::fromEnvironment())->getData(Endpoint::class);
        $raw = new PDO(
            $endpoint->dsn(),
            $endpoint->username,
            $endpoint->password,
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => $emulated, PDO::ATTR_STRINGIFY_FETCHES => false],
        );
        $database = 'ztd_' . bin2hex(random_bytes(8));
        $raw->exec(sprintf('CREATE DATABASE `%s` CHARACTER SET utf8mb4', $database));
        $raw->exec(sprintf('USE `%s`', $database));

        try {
            $raw->exec('CREATE TABLE accounts (id INT PRIMARY KEY, name VARCHAR(20), score INT)');
            $ztd = ZtdPdo::fromPdo($raw);
            $ztd->exec("INSERT INTO accounts VALUES (1, 'alice', 10), (2, 'bob', 20)");

            $update = $ztd->prepare('UPDATE accounts a JOIN accounts b ON b.id = ? SET a.score = ? WHERE a.id = ?');
            self::assertNotFalse($update);
            self::assertTrue($update->execute([2, 50, 1]));

            $rows = $ztd->query('SELECT id, score FROM accounts ORDER BY id');
            self::assertNotFalse($rows);
            self::assertSame([['id' => 1, 'score' => 50], ['id' => 2, 'score' => 20]], $rows->fetchAll(PDO::FETCH_ASSOC));

            $physical = $raw->query('SELECT COUNT(*) AS c FROM accounts');
            self::assertNotFalse($physical);
            self::assertSame([['c' => 0]], $physical->fetchAll(PDO::FETCH_ASSOC));
        } finally {
            $raw->exec(sprintf('DROP DATABASE IF EXISTS `%s`', $database));
        }
    }

    #[DataProvider('providerPrepares')]
    public function testUpsertWithParametersBindsInWrittenOrder(bool $emulated): void
    {
        $endpoint = \Testcontainers\Testcontainers::run(MySqlRelease::fromEnvironment())->getData(Endpoint::class);
        $raw = new PDO(
            $endpoint->dsn(),
            $endpoint->username,
            $endpoint->password,
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => $emulated, PDO::ATTR_STRINGIFY_FETCHES => false],
        );
        $database = 'ztd_' . bin2hex(random_bytes(8));
        $raw->exec(sprintf('CREATE DATABASE `%s` CHARACTER SET utf8mb4', $database));
        $raw->exec(sprintf('USE `%s`', $database));

        try {
            $raw->exec('CREATE TABLE accounts (id INT PRIMARY KEY, name VARCHAR(20), score INT)');
            $ztd = ZtdPdo::fromPdo($raw);
            $ztd->exec("INSERT INTO accounts VALUES (1, 'alice', 10), (2, 'bob', 20)");

            $upsert = $ztd->prepare('INSERT INTO accounts (score, id, name) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE score = score + ?');
            self::assertNotFalse($upsert);
            self::assertTrue($upsert->execute([7, 1, 'ignored', 5]));

            $rows = $ztd->query('SELECT id, name, score FROM accounts WHERE id = 1');
            self::assertNotFalse($rows);
            self::assertSame([['id' => 1, 'name' => 'alice', 'score' => 15]], $rows->fetchAll(PDO::FETCH_ASSOC));

            $physical = $raw->query('SELECT COUNT(*) AS c FROM accounts');
            self::assertNotFalse($physical);
            self::assertSame([['c' => 0]], $physical->fetchAll(PDO::FETCH_ASSOC));
        } finally {
            $raw->exec(sprintf('DROP DATABASE IF EXISTS `%s`', $database));
        }
    }
}
