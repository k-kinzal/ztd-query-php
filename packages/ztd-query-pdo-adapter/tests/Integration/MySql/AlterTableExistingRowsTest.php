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
use Tests\Fake\PostgreSqlParity;
use ZtdQuery\Adapter\Pdo\ZtdPdo;

#[CoversNothing]
#[Large]
final class AlterTableExistingRowsTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string, string, string}>
     */
    public static function providerAlter(): iterable
    {
        $plain = 'CREATE TABLE c (id INT NOT NULL, name VARCHAR(10), d INT)';
        yield '#661 ADD PRIMARY KEY, then a duplicate INSERT' => [$plain, "INSERT INTO c VALUES (1, 'a', 1)", 'ALTER TABLE c ADD PRIMARY KEY (id)', "INSERT INTO c VALUES (1, 'b', 2)"];
        yield '#661 ADD PRIMARY KEY over duplicates' => [$plain, "INSERT INTO c VALUES (1, 'a', 1), (1, 'b', 2)", 'ALTER TABLE c ADD PRIMARY KEY (id)', "INSERT INTO c VALUES (2, 'c', 3)"];
        yield '#661 ADD UNIQUE over duplicates, then a repeated value' => [$plain, "INSERT INTO c VALUES (1, 'a', 1), (2, 'a', 2)", 'ALTER TABLE c ADD UNIQUE (name)', "INSERT INTO c VALUES (3, 'a', 3)"];
        yield 'ADD CONSTRAINT UNIQUE over duplicates' => [$plain, "INSERT INTO c VALUES (1, 'a', 1), (1, 'b', 2)", 'ALTER TABLE c ADD CONSTRAINT uq UNIQUE (id)', "INSERT INTO c VALUES (1, 'c', 3)"];
        yield 'ADD UNIQUE over rows repeating only with a NULL' => [$plain, "INSERT INTO c VALUES (1, 'a', NULL), (2, 'a', NULL)", 'ALTER TABLE c ADD UNIQUE (name, d)', "INSERT INTO c VALUES (3, 'a', NULL)"];
        yield 'ADD PRIMARY KEY over a NULL' => [$plain, "INSERT INTO c VALUES (1, 'a', NULL)", 'ALTER TABLE c ADD PRIMARY KEY (d)', "INSERT INTO c VALUES (2, 'b', NULL)"];
        yield '#662 MODIFY to NOT NULL over a NULL' => [$plain, 'INSERT INTO c VALUES (1, NULL, 1)', 'ALTER TABLE c MODIFY COLUMN name VARCHAR(10) NOT NULL', 'INSERT INTO c VALUES (2, NULL, 2)'];
        yield 'CHANGE to NOT NULL over a NULL' => [$plain, "INSERT INTO c VALUES (1, 'a', NULL)", 'ALTER TABLE c CHANGE COLUMN d e INT NOT NULL', "INSERT INTO c VALUES (2, 'b', NULL)"];
        yield 'MODIFY to NOT NULL over values' => [$plain, "INSERT INTO c VALUES (1, 'a', 1)", 'ALTER TABLE c MODIFY COLUMN name VARCHAR(10) NOT NULL', 'INSERT INTO c VALUES (2, NULL, 2)'];
        yield 'a duplicate reported before a later NULL' => [$plain, "INSERT INTO c VALUES (1, 'a', 1), (1, 'b', 2), (2, NULL, 3)", 'ALTER TABLE c MODIFY name VARCHAR(10) NOT NULL, ADD PRIMARY KEY (id)', "INSERT INTO c VALUES (3, 'c', 3)"];
        yield 'ADD COLUMN NOT NULL UNIQUE over two rows' => [$plain, "INSERT INTO c VALUES (1, 'a', 1), (2, 'b', 2)", 'ALTER TABLE c ADD COLUMN k INT NOT NULL UNIQUE', "INSERT INTO c VALUES (3, 'c', 3)"];
        yield 'ADD COLUMN JSON NOT NULL' => [$plain, "INSERT INTO c VALUES (1, 'a', 1)", 'ALTER TABLE c ADD COLUMN j JSON NOT NULL', 'INSERT INTO c (id) VALUES (2)'];
        yield 'ADD COLUMN TIME NOT NULL' => [$plain, "INSERT INTO c VALUES (1, 'a', 1)", 'ALTER TABLE c ADD COLUMN t TIME NOT NULL', 'INSERT INTO c (id) VALUES (2)'];
        yield 'ADD COLUMN DATE NOT NULL' => [$plain, "INSERT INTO c VALUES (1, 'a', 1)", 'ALTER TABLE c ADD COLUMN t DATE NOT NULL', 'INSERT INTO c (id) VALUES (2)'];
        yield 'ADD COLUMN DATE NOT NULL to an empty table' => [$plain, 'DELETE FROM c', 'ALTER TABLE c ADD COLUMN t DATE NOT NULL', "INSERT INTO c (id, t) VALUES (2, '2020-01-01')"];
        $child = 'CREATE TABLE c (id INT PRIMARY KEY, parent_id INT, up INT)';
        yield '#664 ADD FOREIGN KEY over valid rows, then an orphan' => [$child, 'INSERT INTO c VALUES (1, 1, NULL), (2, NULL, 1)', 'ALTER TABLE c ADD FOREIGN KEY (parent_id) REFERENCES p(id)', 'INSERT INTO c VALUES (3, 99, NULL)'];
        yield '#664 ADD FOREIGN KEY over an orphan' => [$child, 'INSERT INTO c VALUES (1, 99, NULL)', 'ALTER TABLE c ADD FOREIGN KEY (parent_id) REFERENCES p(id)', 'INSERT INTO c VALUES (2, 99, NULL)'];
        yield 'ADD FOREIGN KEY referencing the table itself' => [$child, 'INSERT INTO c VALUES (1, 1, NULL), (2, 1, 1)', 'ALTER TABLE c ADD CONSTRAINT fk_up FOREIGN KEY (up) REFERENCES c(id)', 'INSERT INTO c VALUES (3, 1, 9)'];
        yield 'ADD FOREIGN KEY referencing the table itself over an orphan' => [$child, 'INSERT INTO c VALUES (1, 1, 7)', 'ALTER TABLE c ADD CONSTRAINT fk_up FOREIGN KEY (up) REFERENCES c(id)', 'INSERT INTO c VALUES (3, 1, 9)'];
    }

    #[DataProvider('providerAlter')]
    public function testZtdAgreesWithMySql(string $table, string $seed, string $alter, string $after): void
    {
        $endpoint = \Testcontainers\Testcontainers::run(MySqlRelease::fromEnvironment())->getData(Endpoint::class);
        $options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC];
        $native = new PDO($endpoint->dsn(), $endpoint->username, $endpoint->password, $options);
        $raw = new PDO($endpoint->dsn(), $endpoint->username, $endpoint->password, $options);
        $nativeDatabase = 'ztd_' . bin2hex(random_bytes(8));
        $ztdDatabase = 'ztd_' . bin2hex(random_bytes(8));
        $native->exec(sprintf('CREATE DATABASE `%s`', $nativeDatabase));
        $native->exec(sprintf('USE `%s`', $nativeDatabase));
        $raw->exec(sprintf('CREATE DATABASE `%s`', $ztdDatabase));
        $raw->exec(sprintf('USE `%s`', $ztdDatabase));
        $ztd = ZtdPdo::fromPdo($raw);

        try {
            $native->exec('CREATE TABLE p (id INT PRIMARY KEY)');
            $ztd->exec('CREATE TABLE p (id INT PRIMARY KEY)');
            $native->exec('INSERT INTO p VALUES (1)');
            $ztd->exec('INSERT INTO p VALUES (1)');
            $native->exec($table);
            $ztd->exec($table);
            $native->exec($seed);
            $ztd->exec($seed);
            $expected = [
                PostgreSqlParity::outcome($native, $alter, true)[0],
                PostgreSqlParity::outcome($native, $after, true),
                PostgreSqlParity::rows($native, 'SELECT * FROM c'),
            ];
            $actual = [
                PostgreSqlParity::outcome($ztd, $alter, true)[0],
                PostgreSqlParity::outcome($ztd, $after, true),
                PostgreSqlParity::rows($ztd, 'SELECT * FROM c'),
            ];
        } finally {
            $native->exec(sprintf('DROP DATABASE IF EXISTS `%s`', $nativeDatabase));
            $raw->exec(sprintf('DROP DATABASE IF EXISTS `%s`', $ztdDatabase));
        }

        self::assertSame($expected, $actual);
    }
}
