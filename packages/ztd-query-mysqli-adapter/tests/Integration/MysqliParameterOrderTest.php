<?php

declare(strict_types=1);

namespace Tests\Integration;

use Container\Endpoint;
use Container\MySqlRelease;
use mysqli;
use mysqli_result;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Large;
use PHPUnit\Framework\TestCase;
use Testcontainers\Testcontainers;
use ZtdQuery\Adapter\Mysqli\ZtdMysqli;

/**
 * A positional parameter binds the value written at its place in the statement, wherever the rewrite moves it.
 */
#[CoversNothing]
#[Large]
final class MysqliParameterOrderTest extends TestCase
{
    public function testPreparedInsertWithReorderedColumnsBindsEachValueToItsColumn(): void
    {
        $endpoint = Testcontainers::run(MySqlRelease::fromEnvironment())->getData(Endpoint::class);
        $raw = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        $database = 'ztd_' . bin2hex(random_bytes(8));
        $raw->query(sprintf('CREATE DATABASE `%s`', $database));
        $raw->select_db($database);
        try {
            $raw->query('CREATE TABLE accounts (id INT PRIMARY KEY, name VARCHAR(20), score INT)');
            $ztd = ZtdMysqli::fromMysqli($raw);

            $statement = $ztd->prepare('INSERT INTO accounts (name, score, id) VALUES (?, ?, ?)');
            self::assertNotFalse($statement);
            $name = 'carol';
            $score = 30;
            $id = 3;
            self::assertTrue($statement->bind_param('sii', $name, $score, $id));
            self::assertTrue($statement->execute());

            $result = $ztd->query('SELECT id, name, score FROM accounts');
            self::assertInstanceOf(mysqli_result::class, $result);
            self::assertSame([['id' => '3', 'name' => 'carol', 'score' => '30']], array_map(
                static fn (array $row): array => array_map(static fn (mixed $value): mixed => is_int($value) ? (string) $value : $value, $row),
                $result->fetch_all(MYSQLI_ASSOC),
            ));
        } finally {
            $raw->query(sprintf('DROP DATABASE IF EXISTS `%s`', $database));
        }
    }
}
