<?php

declare(strict_types=1);

namespace Tests\Integration\Sqlite;

use PDO;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Fake\KeyedInserts;
use ZtdQuery\Adapter\Pdo\ZtdPdo;

/**
 * @requires extension pdo_sqlite
 * @group integration
 * @group sqlite
 */
#[CoversNothing]
final class IntegerPrimaryKeyNullTest extends TestCase
{
    /**
     * @return iterable<string, array{string, list<string|array{string, list<mixed>}>}>
     */
    public static function providerStatements(): iterable
    {
        $columns = ['INTEGER PRIMARY KEY' => 'id INTEGER PRIMARY KEY', 'INTEGER PRIMARY KEY AUTOINCREMENT' => 'id INTEGER PRIMARY KEY AUTOINCREMENT'];
        $cases = [
            'NULL' => ["INSERT INTO numbered (id, name) VALUES (NULL, 'a')", "INSERT INTO numbered (id, name) VALUES (NULL, 'b')"],
            '0' => ["INSERT INTO numbered (id, name) VALUES (0, 'a')", "INSERT INTO numbered (id, name) VALUES (NULL, 'b')"],
            'NULL, an explicit key and NULL in one statement' => ["INSERT INTO numbered (id, name) VALUES (NULL, 'a'), (5, 'b'), (NULL, 'c')"],
            'REPLACE with NULL' => ["INSERT INTO numbered (id, name) VALUES (NULL, 'a')", "REPLACE INTO numbered (id, name) VALUES (NULL, 'b')"],
            'a parameter bound to NULL' => [['INSERT INTO numbered (id, name) VALUES (?, ?)', [null, 'a']], ['INSERT INTO numbered (id, name) VALUES (?, ?)', [null, 'b']]],
        ];
        foreach ($columns as $column => $declaration) {
            foreach ($cases as $case => $statements) {
                yield "$case, $column" => ["CREATE TABLE numbered ($declaration, name TEXT)", $statements];
            }
        }
    }

    /**
     * @param list<string|array{string, list<mixed>}> $statements
     */
    #[DataProvider('providerStatements')]
    public function testZtdNumbersTheRowsAsSqliteNumbersThem(string $table, array $statements): void
    {
        $options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION];
        $native = new PDO('sqlite::memory:', null, null, $options);
        $native->exec($table);
        $raw = new PDO('sqlite::memory:', null, null, $options);
        $raw->exec($table);

        self::assertSame(KeyedInserts::outcome($native, $statements), KeyedInserts::outcome(ZtdPdo::fromPdo($raw), $statements));
    }
}
