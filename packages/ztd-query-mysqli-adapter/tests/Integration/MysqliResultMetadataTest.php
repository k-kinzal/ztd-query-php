<?php

declare(strict_types=1);

namespace Tests\Integration;

use mysqli_result;
use mysqli_stmt;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Large;
use PHPUnit\Framework\TestCase;
use Tests\Fake\MysqliFields;
use Tests\Fake\MysqliServer;
use ZtdQuery\Adapter\Mysqli\ZtdMysqli;

#[CoversNothing]
#[Large]
final class MysqliResultMetadataTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function providerQueries(): iterable
    {
        $table = <<<'SQL'
            CREATE TABLE meta (
                id INT AUTO_INCREMENT PRIMARY KEY,
                name VARCHAR(50) NOT NULL,
                qty INT NOT NULL DEFAULT 0,
                price DECIMAL(8,2) NULL,
                weight DOUBLE NULL,
                active BOOLEAN NOT NULL DEFAULT TRUE,
                tiny TINYINT,
                small SMALLINT UNSIGNED,
                medium MEDIUMINT,
                big BIGINT UNSIGNED NOT NULL DEFAULT 0,
                amount DECIMAL(5) UNSIGNED,
                ratio FLOAT,
                bits BIT(8),
                born DATE,
                seen DATETIME(3),
                stamp TIMESTAMP NULL,
                changed TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                span TIME,
                yr YEAR,
                code CHAR(10),
                latin VARCHAR(20) CHARACTER SET latin1,
                raw BINARY(4),
                vraw VARBINARY(8),
                note TINYTEXT,
                body TEXT NOT NULL,
                story MEDIUMTEXT,
                book LONGTEXT,
                data BLOB,
                mood ENUM('happy', 'sad'),
                tags SET('a', 'bb', 'ccc'),
                doc JSON,
                email VARCHAR(100) NOT NULL,
                UNIQUE KEY (email),
                UNIQUE KEY (code, born)
            )
            SQL;
        $rows = "INSERT INTO meta (name, body, email) VALUES ('a', 'b', 'a@example.com'), ('b', 'c', 'b@example.com')";
        yield 'every column' => [$table, $rows, 'SELECT * FROM meta'];
        yield 'columns of an aliased table' => [$table, $rows, 'SELECT m.id AS k, m.name, email, m.active FROM meta AS m WHERE m.id > 0 ORDER BY m.name'];
        yield 'columns of a grouped read and its aggregates' => [$table, $rows, 'SELECT qty, active, COUNT(*) AS n, MAX(price) FROM meta WHERE id IN (SELECT id FROM meta) GROUP BY qty, active'];
        yield 'the columns of the issue' => ['CREATE TABLE meta (id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(50) NOT NULL, qty INT NOT NULL DEFAULT 0, price DECIMAL(8,2) NULL, weight DOUBLE NULL, active BOOLEAN NOT NULL DEFAULT TRUE)', "INSERT INTO meta (name) VALUES ('a')", 'SELECT * FROM meta'];
    }

    #[DataProvider('providerQueries')]
    public function testFetchFieldsReportsTheMetadataMySqlReports(string $table, string $rows, string $query): void
    {
        $raw = MysqliServer::connect();
        $raw->query($table);
        try {
            $raw->query($rows);
            $native = $raw->query($query);
            self::assertInstanceOf(mysqli_result::class, $native);
            $expected = MysqliFields::of($native);
            $raw->query('DROP TABLE meta');

            $ztd = ZtdMysqli::fromMysqli($raw);
            $ztd->query($table);
            $ztd->query($rows);
            $actual = $ztd->query($query);
            self::assertInstanceOf(mysqli_result::class, $actual);

            self::assertSame($expected, MysqliFields::of($actual));
        } finally {
            $raw->query('DROP TABLE IF EXISTS meta');
            $raw->close();
        }
    }

    public function testFetchFieldDirectAndFetchFieldReportTheMetadataMySqlReports(): void
    {
        $raw = MysqliServer::connect();
        $raw->query('CREATE TABLE meta (id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(50) NOT NULL, active BOOLEAN NOT NULL DEFAULT TRUE)');
        try {
            $raw->query("INSERT INTO meta (name) VALUES ('a'), ('b')");
            $raw->real_query('SELECT id, name, active FROM meta');
            $native = $raw->store_result();
            self::assertInstanceOf(mysqli_result::class, $native);
            $expected = [MysqliFields::direct($native), MysqliFields::successive($native)];
            $raw->query('DROP TABLE meta');

            $ztd = ZtdMysqli::fromMysqli($raw);
            $ztd->query('CREATE TABLE meta (id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(50) NOT NULL, active BOOLEAN NOT NULL DEFAULT TRUE)');
            $ztd->query("INSERT INTO meta (name) VALUES ('a'), ('b')");
            $ztd->real_query('SELECT id, name, active FROM meta');
            $actual = $ztd->store_result();
            self::assertInstanceOf(mysqli_result::class, $actual);

            self::assertSame($expected, [MysqliFields::direct($actual), MysqliFields::successive($actual)]);
        } finally {
            $raw->query('DROP TABLE IF EXISTS meta');
            $raw->close();
        }
    }

    public function testFetchFieldsOfAnUnbufferedResultReportsTheMetadataMySqlReports(): void
    {
        $raw = MysqliServer::connect();
        $raw->query('CREATE TABLE meta (id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(50) NOT NULL, active BOOLEAN NOT NULL DEFAULT TRUE)');
        try {
            $raw->query("INSERT INTO meta (name) VALUES ('a'), ('b')");
            $native = $raw->query('SELECT id, name, active FROM meta', MYSQLI_USE_RESULT);
            self::assertInstanceOf(mysqli_result::class, $native);
            $expected = MysqliFields::of($native);
            $native->free();
            $raw->query('DROP TABLE meta');

            $ztd = new ZtdMysqli(...MysqliServer::credentials());
            $ztd->query('CREATE TABLE meta (id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(50) NOT NULL, active BOOLEAN NOT NULL DEFAULT TRUE)');
            $ztd->query("INSERT INTO meta (name) VALUES ('a'), ('b')");
            $actual = $ztd->query('SELECT id, name, active FROM meta', MYSQLI_USE_RESULT);
            self::assertInstanceOf(mysqli_result::class, $actual);

            self::assertSame($expected, MysqliFields::of($actual));
        } finally {
            $raw->query('DROP TABLE IF EXISTS meta');
            $raw->close();
        }
    }

    public function testAPreparedStatementsResultReportsTheMetadataOfTheCte(): void
    {
        $raw = MysqliServer::connect();
        try {
            $ztd = ZtdMysqli::fromMysqli($raw);
            $ztd->query('CREATE TABLE meta (id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(50) NOT NULL)');
            $ztd->query("INSERT INTO meta (name) VALUES ('a')");
            $statement = $ztd->prepare('SELECT id, name FROM meta WHERE id > ?');
            self::assertInstanceOf(mysqli_stmt::class, $statement);
            self::assertTrue($statement->execute([0]));
            $metadata = $statement->result_metadata();
            $result = $statement->get_result();
            self::assertInstanceOf(mysqli_result::class, $metadata);
            self::assertInstanceOf(mysqli_result::class, $result);

            $described = static fn (array $field): array => [$field['type'], $field['orgtable'], $field['db']];
            self::assertSame(
                [[[MYSQLI_TYPE_LONGLONG, '', ''], [MYSQLI_TYPE_VAR_STRING, '', '']], [[MYSQLI_TYPE_LONGLONG, '', ''], [MYSQLI_TYPE_VAR_STRING, '', '']]],
                [array_map($described, MysqliFields::of($metadata)), array_map($described, MysqliFields::of($result))],
            );
        } finally {
            $raw->close();
        }
    }
}
