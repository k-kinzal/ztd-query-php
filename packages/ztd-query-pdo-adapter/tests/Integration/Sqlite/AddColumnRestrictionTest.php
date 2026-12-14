<?php

declare(strict_types=1);

namespace Tests\Integration\Sqlite;

use PDO;
use PDOException;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Large;
use PHPUnit\Framework\TestCase;
use Tests\Fake\ClockReading;
use Tests\Fake\PostgreSqlParity;
use ZtdQuery\Adapter\Pdo\ZtdPdo;

#[CoversNothing]
#[Large]
final class AddColumnRestrictionTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function providerAddColumn(): iterable
    {
        $populated = 'INSERT INTO customers (id) VALUES (1)';
        $empty = 'INSERT INTO parents (id) VALUES (2)';
        yield '#676 NOT NULL without a default, populated' => [$populated, 'ALTER TABLE customers ADD COLUMN v INTEGER NOT NULL'];
        yield 'NOT NULL without a default, empty' => [$empty, 'ALTER TABLE customers ADD COLUMN v INTEGER NOT NULL'];
        yield 'NOT NULL with DEFAULT NULL, populated' => [$populated, 'ALTER TABLE customers ADD COLUMN v INTEGER NOT NULL DEFAULT (NULL)'];
        yield 'NOT NULL with a default, populated' => [$populated, 'ALTER TABLE customers ADD COLUMN v INTEGER NOT NULL DEFAULT 7'];
        yield '#676 REFERENCES with a non-NULL default, populated' => [$populated, 'ALTER TABLE customers ADD COLUMN v INTEGER DEFAULT 1 REFERENCES parents(id)'];
        yield 'REFERENCES with a non-NULL default, empty' => [$empty, 'ALTER TABLE customers ADD COLUMN v INTEGER DEFAULT 1 REFERENCES parents(id)'];
        yield 'REFERENCES without a default, populated' => [$populated, 'ALTER TABLE customers ADD COLUMN v INTEGER REFERENCES parents(id)'];
        yield 'PRIMARY KEY, empty' => [$empty, 'ALTER TABLE customers ADD COLUMN v INTEGER PRIMARY KEY'];
        yield 'UNIQUE, empty' => [$empty, 'ALTER TABLE customers ADD COLUMN v INTEGER UNIQUE'];
        yield 'non-constant default, populated' => [$populated, 'ALTER TABLE customers ADD COLUMN v TEXT DEFAULT CURRENT_TIMESTAMP'];
        yield 'non-constant default, empty' => [$empty, 'ALTER TABLE customers ADD COLUMN v TEXT DEFAULT CURRENT_TIMESTAMP'];
        yield 'expression default, populated' => [$populated, 'ALTER TABLE customers ADD COLUMN v INTEGER DEFAULT (1 + 1)'];
        yield 'signed parenthesized default, populated' => [$populated, 'ALTER TABLE customers ADD COLUMN v INTEGER DEFAULT (-(1))'];
        yield 'STORED generated column, populated' => [$populated, 'ALTER TABLE customers ADD COLUMN v INTEGER AS (id + 1) STORED'];
        yield 'STORED generated column, empty' => [$empty, 'ALTER TABLE customers ADD COLUMN v INTEGER AS (id + 1) STORED'];
        yield 'VIRTUAL generated column, populated' => [$populated, 'ALTER TABLE customers ADD COLUMN v INTEGER AS (id + 1)'];
    }

    #[DataProvider('providerAddColumn')]
    public function testZtdAgreesWithSqlite(string $seed, string $alter): void
    {
        $options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC];
        $native = new PDO('sqlite::memory:', null, null, $options);
        $native->exec('PRAGMA foreign_keys = ON');
        $raw = new PDO('sqlite::memory:', null, null, $options);
        $raw->exec('PRAGMA foreign_keys = ON');
        $ztd = ZtdPdo::fromPdo($raw);
        $native->exec('CREATE TABLE parents (id INTEGER PRIMARY KEY)');
        $ztd->exec('CREATE TABLE parents (id INTEGER PRIMARY KEY)');
        $native->exec('CREATE TABLE customers (id INTEGER PRIMARY KEY)');
        $ztd->exec('CREATE TABLE customers (id INTEGER PRIMARY KEY)');
        $native->exec('INSERT INTO parents (id) VALUES (1)');
        $ztd->exec('INSERT INTO parents (id) VALUES (1)');
        $native->exec($seed);
        $ztd->exec($seed);

        self::assertSame(PostgreSqlParity::outcome($native, $alter, true)[0], PostgreSqlParity::outcome($ztd, $alter, true)[0]);
        self::assertSame(PostgreSqlParity::rows($native, 'SELECT * FROM customers'), PostgreSqlParity::rows($ztd, 'SELECT * FROM customers'));
        self::assertSame(
            PostgreSqlParity::outcome($native, 'INSERT INTO customers (id) VALUES (5)', true),
            PostgreSqlParity::outcome($ztd, 'INSERT INTO customers (id) VALUES (5)', true),
        );
        self::assertSame(
            ClockReading::withoutClock(PostgreSqlParity::rows($native, 'SELECT * FROM customers')),
            ClockReading::withoutClock(PostgreSqlParity::rows($ztd, 'SELECT * FROM customers')),
        );
    }

    public function testRefusalCarriesTheMessageSqliteRefusesWith(): void
    {
        $options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC];
        $ztd = ZtdPdo::fromPdo(new PDO('sqlite::memory:', null, null, $options));
        $ztd->exec('CREATE TABLE customers (id INTEGER PRIMARY KEY)');
        $ztd->exec('INSERT INTO customers (id) VALUES (1)');

        $this->expectException(PDOException::class);
        $this->expectExceptionMessage('Cannot add a NOT NULL column with default value NULL');

        $ztd->exec('ALTER TABLE customers ADD COLUMN v INTEGER NOT NULL');
    }
}
