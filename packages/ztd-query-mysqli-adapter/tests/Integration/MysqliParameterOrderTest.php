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

#[CoversNothing]
#[Large]
final class MysqliParameterOrderTest extends TestCase
{
    public function testPreparedInsertWithReorderedColumnsBindsEachValueToItsColumn(): void
    {
        $endpoint = Testcontainers::run(MySqlRelease::fromEnvironment())->getData(Endpoint::class);
        $raw = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        $raw->query('CREATE TABLE accounts (id INT PRIMARY KEY, name VARCHAR(20), score INT)');
        try {
            $ztd = ZtdMysqli::fromMysqli($raw);

            $statement = $ztd->prepare('INSERT INTO accounts (name, score, id) VALUES (?, ?, ?)');
            self::assertNotFalse($statement);
            $name = 'carol';
            $score = 30;
            $id = 3;
            self::assertTrue($statement->bind_param('sii', $name, $score, $id));
            self::assertTrue($statement->execute());

            $result = $ztd->query("SELECT CONCAT(id, ':', name, ':', score) AS row_value FROM accounts");
            self::assertInstanceOf(mysqli_result::class, $result);
            self::assertSame([['row_value' => '3:carol:30']], $result->fetch_all(MYSQLI_ASSOC));
        } finally {
            $raw->query('DROP TABLE accounts');
            $raw->close();
        }
    }
}
