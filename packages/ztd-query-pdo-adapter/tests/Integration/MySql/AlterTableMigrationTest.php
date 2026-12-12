<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

use Container\Endpoint;
use Container\MySqlRelease;
use PDO;
use PDOException;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Large;
use PHPUnit\Framework\TestCase;
use ZtdQuery\Adapter\Pdo\ZtdPdo;

#[CoversNothing]
#[Large]
final class AlterTableMigrationTest extends TestCase
{
    public function testAddedColumnDefaultFillsExistingRowsAndSurvivesAnotherAddColumn(): void
    {
        $endpoint = \Testcontainers\Testcontainers::run(MySqlRelease::fromEnvironment())->getData(Endpoint::class);
        $raw = new PDO(
            $endpoint->dsn(),
            $endpoint->username,
            $endpoint->password,
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC],
        );
        $database = 'ztd_' . bin2hex(random_bytes(8));
        $raw->exec(sprintf('CREATE DATABASE `%s` CHARACTER SET utf8mb4', $database));
        $raw->exec(sprintf('USE `%s`', $database));

        try {
            $ztd = ZtdPdo::fromPdo($raw);
            $ztd->exec('CREATE TABLE accounts (id INT PRIMARY KEY, name VARCHAR(50) NOT NULL)');
            $ztd->exec("INSERT INTO accounts (id, name) VALUES (1, 'Alice')");
            $ztd->exec("ALTER TABLE accounts ADD COLUMN status VARCHAR(20) NOT NULL DEFAULT 'new'");

            $added = $ztd->query('SELECT id, status FROM accounts');
            self::assertNotFalse($added);
            self::assertSame([['id' => 1, 'status' => 'new']], $added->fetchAll(PDO::FETCH_ASSOC));

            $ztd->exec('ALTER TABLE accounts ADD COLUMN score INT NOT NULL DEFAULT 0');
            self::assertSame(1, $ztd->exec("INSERT INTO accounts (id, name) VALUES (2, 'Bob')"));

            $rows = $ztd->query('SELECT id, status, score FROM accounts ORDER BY id');
            self::assertNotFalse($rows);
            self::assertSame([['id' => 1, 'status' => 'new', 'score' => 0], ['id' => 2, 'status' => 'new', 'score' => 0]], $rows->fetchAll(PDO::FETCH_ASSOC));
            $filtered = $ztd->query("SELECT id FROM accounts WHERE status = 'new' ORDER BY id");
            self::assertNotFalse($filtered);
            self::assertSame([1, 2], $filtered->fetchAll(PDO::FETCH_COLUMN));

            $physical = $raw->query('SELECT COUNT(*) AS c FROM information_schema.tables WHERE table_schema = DATABASE()');
            self::assertNotFalse($physical);
            self::assertSame([['c' => 0]], $physical->fetchAll(PDO::FETCH_ASSOC));
        } finally {
            $raw->exec(sprintf('DROP DATABASE IF EXISTS `%s`', $database));
        }
    }

    public function testNamedConstraintsAreAddedAndEnforced(): void
    {
        $endpoint = \Testcontainers\Testcontainers::run(MySqlRelease::fromEnvironment())->getData(Endpoint::class);
        $raw = new PDO(
            $endpoint->dsn(),
            $endpoint->username,
            $endpoint->password,
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC],
        );
        $database = 'ztd_' . bin2hex(random_bytes(8));
        $raw->exec(sprintf('CREATE DATABASE `%s` CHARACTER SET utf8mb4', $database));
        $raw->exec(sprintf('USE `%s`', $database));

        try {
            $ztd = ZtdPdo::fromPdo($raw);
            $ztd->exec('CREATE TABLE parents (id INT PRIMARY KEY)');
            $ztd->exec('CREATE TABLE customers (id INT PRIMARY KEY, email VARCHAR(100), parent_id INT)');
            $ztd->exec('INSERT INTO parents (id) VALUES (1)');
            $ztd->exec("INSERT INTO customers (id, email, parent_id) VALUES (1, 'a', 1)");

            $ztd->exec('ALTER TABLE customers ADD CONSTRAINT uq_email UNIQUE (email)');
            $ztd->exec('ALTER TABLE customers ADD CONSTRAINT fk_parent FOREIGN KEY (parent_id) REFERENCES parents(id)');

            $rows = $ztd->query('SELECT email, parent_id FROM customers');
            self::assertNotFalse($rows);
            self::assertSame([['email' => 'a', 'parent_id' => 1]], $rows->fetchAll(PDO::FETCH_ASSOC));

            $physical = $raw->query('SELECT COUNT(*) AS c FROM information_schema.tables WHERE table_schema = DATABASE()');
            self::assertNotFalse($physical);
            self::assertSame([['c' => 0]], $physical->fetchAll(PDO::FETCH_ASSOC));

            $this->expectException(PDOException::class);
            $ztd->exec("INSERT INTO customers (id, email, parent_id) VALUES (2, 'a', 1)");
        } finally {
            $raw->exec(sprintf('DROP DATABASE IF EXISTS `%s`', $database));
        }
    }
}
