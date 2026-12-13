<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

use Container\Endpoint;
use Container\MySqlRelease;
use PDO;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Large;
use PHPUnit\Framework\TestCase;
use ZtdQuery\Adapter\Pdo\ZtdPdo;
use ZtdQuery\Adapter\Pdo\ZtdPdoException;

/**
 * @requires extension pdo_mysql
 * @group integration
 * @group mysql
 */
#[CoversNothing]
#[Large]
final class ForeignKeyCascadeTest extends TestCase
{
    public function testForeignKeysValidateAndCascadeUpdatesAndDeletes(): void
    {
        $endpoint = \Testcontainers\Testcontainers::run(MySqlRelease::fromEnvironment())->getData(Endpoint::class);
        /** @var PDO $pdo */
        $pdo = new PDO(
            $endpoint->dsn(),
            $endpoint->username,
            $endpoint->password,
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC],
        );

        $databaseName = 'ztd_' . bin2hex(random_bytes(8));
        $pdo->exec(sprintf('CREATE DATABASE `%s` CHARACTER SET utf8mb4', $databaseName));
        $pdo->exec(sprintf('USE `%s`', $databaseName));


        try {
            $pdo->exec('CREATE TABLE departments (id INT PRIMARY KEY, name VARCHAR(50)) ENGINE=InnoDB');
            $pdo->exec('CREATE TABLE employees (id INT PRIMARY KEY, department_id INT, '
                . 'CONSTRAINT fk_department FOREIGN KEY (department_id) REFERENCES departments (id) '
                . 'ON DELETE CASCADE ON UPDATE CASCADE) ENGINE=InnoDB');
            $pdo->exec('CREATE TABLE tasks (id INT PRIMARY KEY, employee_id INT, '
                . 'CONSTRAINT fk_employee FOREIGN KEY (employee_id) REFERENCES employees (id) '
                . 'ON DELETE CASCADE ON UPDATE CASCADE) ENGINE=InnoDB');
            $ztdPdo = ZtdPdo::fromPdo($pdo);

            self::assertSame(1, $ztdPdo->exec("INSERT INTO departments VALUES (1, 'Engineering')"));
            self::assertSame(1, $ztdPdo->exec('INSERT INTO employees VALUES (10, 1)'));
            self::assertSame(1, $ztdPdo->exec('INSERT INTO tasks VALUES (100, 10)'));

            try {
                $ztdPdo->exec('INSERT INTO employees VALUES (11, 999)');
                self::fail('Expected foreign-key validation to reject the orphan row.');
            } catch (ZtdPdoException $exception) {
                self::assertSame('23000', $exception->getCode());
                self::assertSame(sprintf(
                    'SQLSTATE[23000]: Integrity constraint violation: 1452 Cannot add or update a child row: a foreign key constraint fails '
                    . '(`%s`.`employees`, CONSTRAINT `fk_department` FOREIGN KEY (`department_id`) REFERENCES `departments` (`id`) '
                    . 'ON DELETE CASCADE ON UPDATE CASCADE)',
                    $databaseName,
                ), $exception->getMessage());
            }
            $employees = $ztdPdo->query('SELECT id, department_id FROM employees ORDER BY id');
            self::assertNotFalse($employees);
            self::assertSame([['id' => 10, 'department_id' => 1]], $employees->fetchAll());

            self::assertSame(1, $ztdPdo->exec('UPDATE departments SET id = 2 WHERE id = 1'));
            self::assertSame(1, $ztdPdo->exec('UPDATE employees SET id = 20 WHERE id = 10'));
            $task = $ztdPdo->query('SELECT employee_id FROM tasks WHERE id = 100');
            self::assertNotFalse($task);
            self::assertSame(20, $task->fetchColumn());

            self::assertSame(1, $ztdPdo->exec('DELETE FROM departments WHERE id = 2'));
            $orphans = $ztdPdo->query('SELECT employees.id FROM employees LEFT JOIN departments '
                . 'ON employees.department_id = departments.id WHERE departments.id IS NULL');
            self::assertNotFalse($orphans);
            self::assertSame([], $orphans->fetchAll());
            $tasks = $ztdPdo->query('SELECT id FROM tasks');
            self::assertNotFalse($tasks);
            self::assertSame([], $tasks->fetchAll());

            $physical = $pdo->query('SELECT (SELECT COUNT(*) FROM departments) '
                . '+ (SELECT COUNT(*) FROM employees) + (SELECT COUNT(*) FROM tasks)');
            self::assertNotFalse($physical);
            self::assertSame(0, (int) $physical->fetchColumn());
        } finally {
            $pdo->exec(sprintf('DROP DATABASE IF EXISTS `%s`', $databaseName));
        }
    }
}
