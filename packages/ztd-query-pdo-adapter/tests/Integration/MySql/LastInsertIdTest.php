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
use Testcontainers\Testcontainers;
use Tests\Fake\InsertIds;
use ZtdQuery\Adapter\Pdo\ZtdPdo;

/**
 * @requires extension pdo_mysql
 * @group integration
 * @group mysql
 */
#[CoversNothing]
#[Large]
final class LastInsertIdTest extends TestCase
{
    /**
     * @return iterable<string, array{list<string>}>
     */
    public static function providerStatements(): iterable
    {
        yield 'one generated key' => [["INSERT INTO numbered (name) VALUES ('a')"]];
        yield 'several generated keys' => [["INSERT INTO numbered (name) VALUES ('a'), ('b'), ('c')"]];
        yield 'an explicit key after a generated one' => [["INSERT INTO numbered (name) VALUES ('a')", "INSERT INTO numbered (id, name) VALUES (10, 'b')"]];
        yield 'a generated key after an explicit one' => [["INSERT INTO numbered (id, name) VALUES (10, 'a')", "INSERT INTO numbered (name) VALUES ('b')"]];
        yield 'an explicit key, then a generated one, in one statement' => [["INSERT INTO numbered (id, name) VALUES (10, 'a'), (DEFAULT, 'b')"]];
        yield 'keys generated for NULL' => [["INSERT INTO numbered (id, name) VALUES (NULL, 'a'), (NULL, 'b')"]];
        yield 'a generated key, then an explicit one, in one statement' => [["INSERT INTO numbered (id, name) VALUES (DEFAULT, 'a'), (10, 'b')"]];
        yield 'an UPDATE after an insert' => [["INSERT INTO numbered (name) VALUES ('a')", "UPDATE numbered SET name = 'b'"]];
        yield 'INSERT ... SELECT' => [["INSERT INTO numbered (name) VALUES ('a'), ('b')", 'INSERT INTO numbered (name) SELECT name FROM numbered']];
        yield 'ON DUPLICATE KEY UPDATE that inserts' => [["INSERT INTO numbered (name, code) VALUES ('a', 1)", "INSERT INTO numbered (name, code) VALUES ('b', 2) ON DUPLICATE KEY UPDATE name = 'c'"]];
        yield 'ON DUPLICATE KEY UPDATE that updates' => [["INSERT INTO numbered (name, code) VALUES ('a', 1)", "INSERT INTO numbered (name, code) VALUES ('b', 1) ON DUPLICATE KEY UPDATE name = 'c'"]];
        yield 'INSERT IGNORE that skips the first row' => [["INSERT INTO numbered (name, code) VALUES ('a', 1)", "INSERT IGNORE INTO numbered (name, code) VALUES ('b', 1), ('c', 2)"]];
        yield 'INSERT IGNORE that skips every row' => [["INSERT INTO numbered (name, code) VALUES ('a', 1)", "INSERT IGNORE INTO numbered (name, code) VALUES ('b', 1)"]];
        yield 'REPLACE of a row' => [["INSERT INTO numbered (name, code) VALUES ('a', 1)", "REPLACE INTO numbered (name, code) VALUES ('b', 1)"]];
        yield 'a table without AUTO_INCREMENT' => [["INSERT INTO keyed VALUES (5, 'a')"]];
        yield 'a table without AUTO_INCREMENT after a generated key' => [["INSERT INTO numbered (name) VALUES ('a')", "INSERT INTO keyed VALUES (5, 'a')"]];
    }

    /**
     * @param list<string> $statements
     */
    #[DataProvider('providerStatements')]
    public function testLastInsertIdAnswersWhatMySqlAnswers(array $statements): void
    {
        $endpoint = Testcontainers::run(MySqlRelease::fromEnvironment())->getData(Endpoint::class);
        $options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION];
        $admin = new PDO($endpoint->dsn(), $endpoint->username, $endpoint->password, $options);
        try {
            InsertIds::create($admin);
            $expected = InsertIds::of(new PDO($endpoint->dsn(), $endpoint->username, $endpoint->password, $options), $statements);
            InsertIds::drop($admin);
            InsertIds::create($admin);
            $actual = InsertIds::of(new ZtdPdo($endpoint->dsn(), $endpoint->username, $endpoint->password, $options), $statements);
        } finally {
            InsertIds::drop($admin);
        }

        self::assertSame($expected, $actual);
    }
}
