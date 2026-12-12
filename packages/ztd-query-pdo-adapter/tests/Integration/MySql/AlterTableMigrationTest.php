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

/**
 * Migrations run through ZTD change the session's tables as MySQL changes its own.
 */
#[CoversNothing]
#[Large]
final class AlterTableMigrationTest extends TestCase
{
    /**
     * #570: the rows that exist read the default of an added column, and the default survives later changes.
     */
    public function testAddedColumnDefaultFillsExistingRowsAndSurvivesAnotherAddColumn(): void
    {
        $this->inDatabase(function (PDO $raw): void {
            $ztd = ZtdPdo::fromPdo($raw);
            $ztd->exec('CREATE TABLE accounts (id INT PRIMARY KEY, name VARCHAR(50) NOT NULL)');
            $ztd->exec("INSERT INTO accounts (id, name) VALUES (1, 'Alice')");
            $ztd->exec("ALTER TABLE accounts ADD COLUMN status VARCHAR(20) NOT NULL DEFAULT 'new'");

            self::assertSame([['id' => 1, 'status' => 'new']], $this->rows($ztd, 'SELECT id, status FROM accounts'));

            $ztd->exec('ALTER TABLE accounts ADD COLUMN score INT NOT NULL DEFAULT 0');
            self::assertSame(1, $ztd->exec("INSERT INTO accounts (id, name) VALUES (2, 'Bob')"));

            self::assertSame(
                [['id' => 1, 'status' => 'new', 'score' => 0], ['id' => 2, 'status' => 'new', 'score' => 0]],
                $this->rows($ztd, 'SELECT id, status, score FROM accounts ORDER BY id'),
            );
            self::assertSame([1, 2], array_column($this->rows($ztd, "SELECT id FROM accounts WHERE status = 'new' ORDER BY id"), 'id'));
        });
    }

    /**
     * #663: named UNIQUE and FOREIGN KEY constraints are added, and the UNIQUE one is enforced.
     */
    public function testNamedConstraintsAreAddedAndEnforced(): void
    {
        $this->inDatabase(function (PDO $raw): void {
            $ztd = ZtdPdo::fromPdo($raw);
            $ztd->exec('CREATE TABLE parents (id INT PRIMARY KEY)');
            $ztd->exec('CREATE TABLE customers (id INT PRIMARY KEY, email VARCHAR(100), parent_id INT)');
            $ztd->exec('INSERT INTO parents (id) VALUES (1)');
            $ztd->exec("INSERT INTO customers (id, email, parent_id) VALUES (1, 'a', 1)");

            $ztd->exec('ALTER TABLE customers ADD CONSTRAINT uq_email UNIQUE (email)');
            $ztd->exec('ALTER TABLE customers ADD CONSTRAINT fk_parent FOREIGN KEY (parent_id) REFERENCES parents(id)');

            self::assertSame([['email' => 'a', 'parent_id' => 1]], $this->rows($ztd, 'SELECT email, parent_id FROM customers'));
            try {
                $ztd->exec("INSERT INTO customers (id, email, parent_id) VALUES (2, 'a', 1)");
                self::fail('A duplicate email was accepted after ADD CONSTRAINT UNIQUE.');
            } catch (PDOException) {
                $this->addToAssertionCount(1);
            }
        });
    }

    /**
     * @param callable(PDO): void $test
     */
    public function inDatabase(callable $test): void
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
            $test($raw);

            $physical = $raw->query('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE()');
            self::assertNotFalse($physical);
            self::assertSame(0, (int) $physical->fetchColumn());
        } finally {
            $raw->exec(sprintf('DROP DATABASE IF EXISTS `%s`', $database));
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function rows(PDO $pdo, string $sql): array
    {
        $statement = $pdo->query($sql);
        self::assertNotFalse($statement);
        $rows = [];
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            self::assertIsArray($row);
            $rows[] = array_map(static fn (mixed $value): mixed => is_string($value) && is_numeric($value) ? (int) $value : $value, $row);
        }

        return $rows;
    }
}
