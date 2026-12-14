<?php

declare(strict_types=1);

namespace Tests\Integration\Sqlite;

use PDO;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Large;
use PHPUnit\Framework\TestCase;
use ZtdQuery\Adapter\Pdo\ZtdPdo;
use ZtdQuery\Adapter\Pdo\ZtdPdoException;
use ZtdQuery\Exception\UnsupportedSqlException;

/**
 * @requires extension pdo_sqlite
 * @group integration
 * @group sqlite
 */
#[CoversNothing]
#[Large]
final class VirtualTableTest extends TestCase
{
    /**
     * @return array<string, array{string}>
     */
    public static function providerVirtualTablesZtdCannotDefine(): array
    {
        return [
            'unknown module' => ['CREATE VIRTUAL TABLE v USING nosuchmodule(a, b)'],
            'fts4' => ['CREATE VIRTUAL TABLE v USING fts4(a)'],
            'rtree' => ['CREATE VIRTUAL TABLE v USING rtree(id, x0, x1)'],
        ];
    }

    #[DataProvider('providerVirtualTablesZtdCannotDefine')]
    public function testCreatingAVirtualTableZtdCannotDefineIsRefusedAsNotSimulated(string $sql): void
    {
        $raw = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $ztdPdo = ZtdPdo::fromPdo($raw);
        try {
            $ztdPdo->exec($sql);
            self::fail('ZTD reported the virtual table as created without registering it.');
        } catch (ZtdPdoException $failure) {
            $refusal = $failure->getPrevious()?->getPrevious();
            self::assertInstanceOf(UnsupportedSqlException::class, $refusal, $failure->getMessage());
            self::assertTrue($refusal->isNotSimulated());
        }
        $physical = $raw->query("SELECT COUNT(*) FROM sqlite_schema WHERE name = 'v'");
        self::assertNotFalse($physical);
        self::assertSame(0, (int) $physical->fetchColumn());
    }

    public function testAnFts5TableZtdCreatesIsReadable(): void
    {
        $ztdPdo = ZtdPdo::fromPdo(new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]));
        $ztdPdo->exec('CREATE VIRTUAL TABLE docs USING fts5(title, body)');
        $ztdPdo->exec("INSERT INTO docs (title, body) VALUES ('a', 'b')");

        $rows = $ztdPdo->query('SELECT title, body FROM docs');
        self::assertNotFalse($rows);
        self::assertSame([['title' => 'a', 'body' => 'b']], $rows->fetchAll(PDO::FETCH_ASSOC));
    }
}
