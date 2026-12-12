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
 * ENUM and SET columns sort by their members' order, and compare with strings as strings, as MySQL does.
 */
#[CoversNothing]
#[Large]
final class EnumSetOrderTest extends TestCase
{
    /**
     * @return iterable<string, array{string}>
     */
    public static function providerQueries(): iterable
    {
        yield 'ORDER BY an ENUM column follows the members' => ['SELECT id FROM tickets ORDER BY state, id'];
        yield 'ORDER BY a qualified ENUM column, descending' => ['SELECT t.id FROM tickets AS t ORDER BY t.state DESC, t.id'];
        yield 'ORDER BY a SET column follows the members' => ['SELECT id FROM tickets ORDER BY tags, id'];
        yield 'an ENUM column compares with a string as a string' => ["SELECT id FROM tickets WHERE state > 'open' ORDER BY id"];
        yield 'an ENUM column compares with a string as a string, reversed' => ["SELECT id FROM tickets WHERE 'open' < state ORDER BY id"];
    }

    #[DataProvider('providerQueries')]
    public function testShadowRowsAnswerAsMySqlDoes(string $query): void
    {
        $endpoint = \Testcontainers\Testcontainers::run(MySqlRelease::fromEnvironment())->getData(Endpoint::class);
        $raw = new PDO($endpoint->dsn(), $endpoint->username, $endpoint->password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $database = 'ztd_' . bin2hex(random_bytes(8));
        $raw->exec(sprintf('CREATE DATABASE `%s`', $database));
        $raw->exec(sprintf('USE `%s`', $database));
        $schema = "CREATE TABLE tickets (id INT PRIMARY KEY, state ENUM('open', 'closed', 'archived'), tags SET('urgent', 'bug'))";
        $rows = "INSERT INTO tickets VALUES (1, 'closed', 'bug'), (2, 'open', 'urgent'), (3, 'archived', 'urgent,bug'), (4, 'open', '')";
        try {
            $raw->exec($schema);
            $raw->exec($rows);
            $expected = $raw->query($query)?->fetchAll(PDO::FETCH_COLUMN);
            $raw->exec('DELETE FROM tickets');

            $ztd = ZtdPdo::fromPdo($raw);
            $ztd->exec($rows);
            $actual = $ztd->query($query)?->fetchAll(PDO::FETCH_COLUMN);

            self::assertSame(array_map('intval', $expected ?: []), array_map('intval', $actual ?: []));
        } finally {
            $raw->exec(sprintf('DROP DATABASE IF EXISTS `%s`', $database));
        }
    }
}
