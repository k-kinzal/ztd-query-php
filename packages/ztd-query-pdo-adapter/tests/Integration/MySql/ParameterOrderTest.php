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

/**
 * A positional parameter binds the value written at its place in the statement, wherever the rewrite moves it.
 */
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
        $this->withSession($emulated, function (PDO $ztd): void {
            $insert = $ztd->prepare('INSERT INTO accounts (name, id) VALUES (?, ?)');
            self::assertTrue($insert->execute(['carol', 3]));

            self::assertSame([['id' => 3, 'name' => 'carol', 'score' => null]], $this->rows($ztd, 'SELECT id, name, score FROM accounts WHERE id = 3'));
        });
    }

    #[DataProvider('providerPrepares')]
    public function testUpdateWithParametersInJoinAndSetBindsInWrittenOrder(bool $emulated): void
    {
        $this->withSession($emulated, function (PDO $ztd): void {
            $update = $ztd->prepare('UPDATE accounts a JOIN accounts b ON b.id = ? SET a.score = ? WHERE a.id = ?');
            self::assertTrue($update->execute([2, 50, 1]));

            self::assertSame([['id' => 1, 'score' => 50], ['id' => 2, 'score' => 20]], $this->rows($ztd, 'SELECT id, score FROM accounts ORDER BY id'));
        });
    }

    #[DataProvider('providerPrepares')]
    public function testUpsertWithParametersBindsInWrittenOrder(bool $emulated): void
    {
        $this->withSession($emulated, function (PDO $ztd): void {
            $upsert = $ztd->prepare('INSERT INTO accounts (score, id, name) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE score = score + ?');
            self::assertTrue($upsert->execute([7, 1, 'ignored', 5]));

            self::assertSame([['id' => 1, 'name' => 'alice', 'score' => 15]], $this->rows($ztd, 'SELECT id, name, score FROM accounts WHERE id = 1'));
        });
    }

    /**
     * @param callable(PDO): void $test
     */
    public function withSession(bool $emulated, callable $test): void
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

            $test($ztd);

            $physical = $raw->query('SELECT COUNT(*) FROM accounts');
            self::assertNotFalse($physical);
            self::assertSame(0, (int) $physical->fetchColumn());
        } finally {
            $raw->exec(sprintf('DROP DATABASE IF EXISTS `%s`', $database));
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function rows(PDO $pdo, string $sql): array
    {
        $statement = $pdo->query($sql);
        self::assertNotFalse($statement);
        $rows = [];
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            self::assertIsArray($row);
            $rows[] = array_map(static fn (mixed $value): mixed => is_string($value) && is_numeric($value) ? (int) $value : $value, $row);
        }

        return $rows;
    }
}
