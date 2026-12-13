<?php

declare(strict_types=1);

namespace Tests\Integration;

use Container\Endpoint;
use Container\MySqlRelease;
use mysqli;
use mysqli_result;
use mysqli_sql_exception;
use PHPUnit\Framework\Attributes\Large;
use PHPUnit\Framework\TestCase;
use Testcontainers\Testcontainers;
use ZtdQuery\Adapter\Mysqli\ZtdMysqli;
use ZtdQuery\Adapter\Mysqli\ZtdMysqliException;

#[\PHPUnit\Framework\Attributes\CoversClass(ZtdMysqli::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\ZtdQuery\Adapter\Mysqli\Session\ConnectionExecution::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\ZtdQuery\Adapter\Mysqli\Session\MultiQueryExecution::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\ZtdQuery\Adapter\Mysqli\ZtdMysqliStatement::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\ZtdQuery\Adapter\Mysqli\Session\StatementExecution::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\ZtdQuery\Adapter\Mysqli\Driver\MysqliConnection::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\ZtdQuery\Adapter\Mysqli\Driver\MysqliResultStatement::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\ZtdQuery\Adapter\Mysqli\Driver\MysqliBinaryProtocolCoercion::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\ZtdQuery\Adapter\Mysqli\Driver\MysqliResultColumnExtractor::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\ZtdQuery\Adapter\Mysqli\Native\MysqliStatementBindingBridge::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(ZtdMysqliException::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\ZtdQuery\Adapter\Mysqli\Session\MysqliResultProcessor::class)]
#[Large]
final class MysqliForeignKeyCascadeTest extends TestCase
{
    public function testForeignKeysValidateAndCascadeUpdatesAndDeletes(): void
    {
        $container = Testcontainers::run(MySqlRelease::fromEnvironment());
        $endpoint = $container->getData(Endpoint::class);
        $mysqli = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        $mysqli->set_charset('utf8mb4');

        $mysqli->query('CREATE TABLE departments (id INT PRIMARY KEY, name VARCHAR(50)) ENGINE=InnoDB');
        try {
            $mysqli->query('CREATE TABLE employees (id INT PRIMARY KEY, department_id INT, '
                . 'CONSTRAINT fk_department FOREIGN KEY (department_id) REFERENCES departments (id) '
                . 'ON DELETE CASCADE ON UPDATE CASCADE) ENGINE=InnoDB');
            $mysqli->query('CREATE TABLE tasks (id INT PRIMARY KEY, employee_id INT, '
                . 'CONSTRAINT fk_employee FOREIGN KEY (employee_id) REFERENCES employees (id) '
                . 'ON DELETE CASCADE ON UPDATE CASCADE) ENGINE=InnoDB');
            $ztdMysqli = ZtdMysqli::fromMysqli($mysqli, null);

            self::assertNotFalse($ztdMysqli->query("INSERT INTO departments VALUES (1, 'Engineering')"));
            self::assertNotFalse($ztdMysqli->query('INSERT INTO employees VALUES (10, 1)'));
            self::assertNotFalse($ztdMysqli->query('INSERT INTO tasks VALUES (100, 10)'));

            try {
                $ztdMysqli->query('INSERT INTO employees VALUES (11, 999)');
                self::fail('Expected foreign-key validation to reject the orphan row.');
            } catch (mysqli_sql_exception $exception) {
                self::assertSame([1452, '23000'], [$exception->getCode(), $exception->getSqlState()]);
                self::assertStringContainsString(
                    'Cannot add or update a child row: a foreign key constraint fails (`' . $endpoint->database . '`.`employees`, CONSTRAINT `fk_department` '
                    . 'FOREIGN KEY (`department_id`) REFERENCES `departments` (`id`) ON DELETE CASCADE ON UPDATE CASCADE)',
                    $exception->getMessage(),
                );
            }
            $employees = $ztdMysqli->query('SELECT id, department_id FROM employees ORDER BY id');
            self::assertInstanceOf(mysqli_result::class, $employees);
            self::assertSame([['id' => '10', 'department_id' => '1']], $employees->fetch_all(MYSQLI_ASSOC));

            self::assertNotFalse($ztdMysqli->query('UPDATE departments SET id = 2 WHERE id = 1'));
            self::assertNotFalse($ztdMysqli->query('UPDATE employees SET id = 20 WHERE id = 10'));
            $task = $ztdMysqli->query('SELECT employee_id FROM tasks WHERE id = 100');
            self::assertInstanceOf(mysqli_result::class, $task);
            self::assertSame([['employee_id' => '20']], $task->fetch_all(MYSQLI_ASSOC));

            self::assertNotFalse($ztdMysqli->query('DELETE FROM departments WHERE id = 2'));
            $employees = $ztdMysqli->query('SELECT id FROM employees');
            $tasks = $ztdMysqli->query('SELECT id FROM tasks');
            self::assertInstanceOf(mysqli_result::class, $employees);
            self::assertInstanceOf(mysqli_result::class, $tasks);
            self::assertSame([], $employees->fetch_all(MYSQLI_ASSOC));
            self::assertSame([], $tasks->fetch_all(MYSQLI_ASSOC));

            $physical = $mysqli->query('SELECT '
                . '(SELECT COUNT(*) FROM departments) + '
                . '(SELECT COUNT(*) FROM employees) + '
                . '(SELECT COUNT(*) FROM tasks) AS row_count');
            self::assertInstanceOf(mysqli_result::class, $physical);
            self::assertSame([['row_count' => '0']], $physical->fetch_all(MYSQLI_ASSOC));
        } finally {
            $mysqli->query('DROP TABLE IF EXISTS tasks');
            $mysqli->query('DROP TABLE IF EXISTS employees');
            $mysqli->query('DROP TABLE departments');
            $mysqli->close();
        }
    }
}
