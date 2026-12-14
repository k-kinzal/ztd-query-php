<?php

declare(strict_types=1);

namespace Tests\Integration;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Large;
use PHPUnit\Framework\TestCase;
use Tests\Fake\InsertIdTables;
use Tests\Fake\MysqliServer;

#[CoversNothing]
#[Large]
final class MysqliLastInsertIdTest extends TestCase
{
    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function providerStatements(): iterable
    {
        $cases = [
            'one generated key' => ["INSERT INTO numbered (name) VALUES ('a')"],
            'several generated keys' => ["INSERT INTO numbered (name) VALUES ('a'), ('b'), ('c')"],
            'an explicit key after a generated one' => ["INSERT INTO numbered (name) VALUES ('a')", "INSERT INTO numbered (id, name) VALUES (10, 'b')"],
            'a generated key after an explicit one' => ["INSERT INTO numbered (id, name) VALUES (10, 'a')", "INSERT INTO numbered (name) VALUES ('b')"],
            'an UPDATE after an insert' => ["INSERT INTO numbered (name) VALUES ('a')", "UPDATE numbered SET name = 'b'"],
            'INSERT ... SELECT' => ["INSERT INTO numbered (name) VALUES ('a'), ('b')", 'INSERT INTO numbered (name) SELECT name FROM numbered'],
            'a table without AUTO_INCREMENT' => ["INSERT INTO keyed VALUES (5, 'a')"],
            'a table without AUTO_INCREMENT after a generated key' => ["INSERT INTO numbered (name) VALUES ('a')", "INSERT INTO keyed VALUES (5, 'a')"],
            'an explicit key, then a generated one, in one statement' => ["INSERT INTO numbered (id, name) VALUES (10, 'a'), (DEFAULT, 'b')"],
            'keys generated for NULL' => ["INSERT INTO numbered (id, name) VALUES (NULL, 'a'), (NULL, 'b')"],
            'a generated key, then an explicit one, in one statement' => ["INSERT INTO numbered (id, name) VALUES (DEFAULT, 'a'), (10, 'b')"],
            'ON DUPLICATE KEY UPDATE that inserts' => ["INSERT INTO numbered (name, code) VALUES ('a', 1)", "INSERT INTO numbered (name, code) VALUES ('b', 2) ON DUPLICATE KEY UPDATE name = 'c'"],
            'ON DUPLICATE KEY UPDATE that updates' => ["INSERT INTO numbered (name, code) VALUES ('a', 1)", "INSERT INTO numbered (name, code) VALUES ('b', 1) ON DUPLICATE KEY UPDATE name = 'c'"],
            'INSERT IGNORE that skips the first row' => ["INSERT INTO numbered (name, code) VALUES ('a', 1)", "INSERT IGNORE INTO numbered (name, code) VALUES ('b', 1), ('c', 2)"],
            'INSERT IGNORE that skips every row' => ["INSERT INTO numbered (name, code) VALUES ('a', 1)", "INSERT IGNORE INTO numbered (name, code) VALUES ('b', 1)"],
            'REPLACE of a row' => ["INSERT INTO numbered (name, code) VALUES ('a', 1)", "REPLACE INTO numbered (name, code) VALUES ('b', 1)"],
        ];
        foreach (['constructor', 'fromMysqli'] as $construction) {
            foreach ($cases as $case => $statements) {
                yield "$case, $construction" => [$construction, $statements];
            }
        }
    }

    /**
     * @param list<string> $statements
     */
    #[DataProvider('providerStatements')]
    public function testLastInsertIdAnswersWhatMySqlAnswers(string $construction, array $statements): void
    {
        $raw = MysqliServer::connect();
        try {
            InsertIdTables::create($raw);
            $native = MysqliServer::connect();
            $expected = InsertIdTables::lastInsertId($native, $statements);
            $native->close();
            InsertIdTables::drop($raw);
            InsertIdTables::create($raw);
            $ztd = InsertIdTables::ztd($construction);
            $actual = InsertIdTables::lastInsertId($ztd, $statements);
            $accessor = $ztd->lastInsertId();
            $ztd->close();
        } finally {
            InsertIdTables::drop($raw);
            $raw->close();
        }

        self::assertSame($expected, $actual);
        self::assertSame($expected['prepared'], $accessor);
    }
}
