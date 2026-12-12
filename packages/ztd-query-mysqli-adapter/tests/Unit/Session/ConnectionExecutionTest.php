<?php

declare(strict_types=1);

namespace Tests\Unit\Session;

use mysqli;
use mysqli_result;
use mysqli_stmt;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Large;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Tests\MySqlDatabase;
use ZtdQuery\Adapter\Mysqli\Driver\MysqliConnection;
use ZtdQuery\Adapter\Mysqli\Driver\MysqliResultColumnExtractor;
use ZtdQuery\Adapter\Mysqli\Driver\MysqliResultStatement;
use ZtdQuery\Adapter\Mysqli\Session\ConnectionExecution;
use ZtdQuery\Adapter\Mysqli\Session\MysqliResultProcessor;
use ZtdQuery\Adapter\Mysqli\ZtdMysqliException;

#[CoversClass(ConnectionExecution::class)]
#[Large]
#[UsesClass(MysqliConnection::class)]
#[UsesClass(MysqliResultStatement::class)]
#[UsesClass(MysqliResultColumnExtractor::class)]
#[UsesClass(MysqliResultProcessor::class)]
#[UsesClass(ZtdMysqliException::class)]
final class ConnectionExecutionTest extends TestCase
{
    public function testNativeReturnsTheProvidedConnection(): void
    {
        $database = new MySqlDatabase();
        $endpoint = $database->endpoint;
        try {
            $native = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
            $native->set_charset('utf8mb4');
            $native->query('CREATE TABLE items (id INT PRIMARY KEY)');
            $execution = new ConnectionExecution($native);

            self::assertSame($native, $execution->native());
        } finally {
            $database->drop();
        }
    }

    public function testExecutorKeepsSimulatedWritesOffTheNativeConnection(): void
    {
        $database = new MySqlDatabase();
        $endpoint = $database->endpoint;
        try {
            $native = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
            $native->set_charset('utf8mb4');
            $native->query('CREATE TABLE items (id INT PRIMARY KEY)');
            $execution = new ConnectionExecution($native);

            self::assertSame(1, $execution->executor()->execStatement('INSERT INTO items VALUES (7)'));
            $result = $native->query('SELECT COUNT(*) FROM items');
            self::assertInstanceOf(mysqli_result::class, $result);
            self::assertSame(['0'], $result->fetch_row());
        } finally {
            $database->drop();
        }
    }

    public function testSimulatedAffectedRowsStartsWithoutAnOverride(): void
    {
        $database = new MySqlDatabase();
        $endpoint = $database->endpoint;
        try {
            $native = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
            $native->set_charset('utf8mb4');
            $native->query('CREATE TABLE items (id INT PRIMARY KEY)');
            $execution = new ConnectionExecution($native);

            self::assertNull($execution->simulatedAffectedRows());
        } finally {
            $database->drop();
        }
    }

    public function testPreparePreservesTheWrappingCallback(): void
    {
        $database = new MySqlDatabase();
        $endpoint = $database->endpoint;
        try {
            $native = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
            $native->set_charset('utf8mb4');
            $native->query('CREATE TABLE items (id INT PRIMARY KEY)');
            $execution = new ConnectionExecution($native);

            $wrapped = false;
            $stmt = $execution->prepare('SELECT 7 AS id', static function (mysqli_stmt $statement) use (&$wrapped): mysqli_stmt {
                $wrapped = true;
                return $statement;
            });
            self::assertTrue($wrapped);
            self::assertInstanceOf(mysqli_stmt::class, $stmt);
            self::assertTrue($stmt->execute());
        } finally {
            $database->drop();
        }
    }

    public function testQueryPreservesFacadeDispatch(): void
    {
        $database = new MySqlDatabase();
        $endpoint = $database->endpoint;
        try {
            $native = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
            $native->set_charset('utf8mb4');
            $native->query('CREATE TABLE items (id INT PRIMARY KEY)');
            $execution = new ConnectionExecution($native);

            $queries = [];
            self::assertFalse($execution->query('SELECT 7 AS id', MYSQLI_STORE_RESULT, static function (string $sql) use (&$queries): bool {
                $queries[] = $sql;
                return false;
            }));
            self::assertSame(['SELECT 7 AS id'], $queries);
        } finally {
            $database->drop();
        }
    }

    public function testRealQuerySynchronizesTransactionStatements(): void
    {
        $database = new MySqlDatabase();
        $endpoint = $database->endpoint;
        try {
            $native = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
            $native->set_charset('utf8mb4');
            $native->query('CREATE TABLE items (id INT PRIMARY KEY)');
            $execution = new ConnectionExecution($native);

            self::assertTrue($execution->realQuery('BEGIN', $native->prepare(...)));
            self::assertSame(1, $execution->executor()->execStatement('INSERT INTO items VALUES (7)'));
            self::assertTrue($execution->realQuery('ROLLBACK', $native->prepare(...)));
            $result = $native->query($execution->executor()->rewrite('SELECT id FROM items')->sql());
            self::assertInstanceOf(mysqli_result::class, $result);
            self::assertSame([], $result->fetch_all(MYSQLI_ASSOC));
        } finally {
            $database->drop();
        }
    }

    public function testBeginTransactionCreatesAShadowRollbackScope(): void
    {
        $database = new MySqlDatabase();
        $endpoint = $database->endpoint;
        try {
            $native = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
            $native->set_charset('utf8mb4');
            $native->query('CREATE TABLE items (id INT PRIMARY KEY)');
            $execution = new ConnectionExecution($native);

            self::assertTrue($execution->beginTransaction());
            self::assertSame(1, $execution->executor()->execStatement('INSERT INTO items VALUES (7)'));
            self::assertTrue($execution->rollBack());
            $result = $native->query($execution->executor()->rewrite('SELECT id FROM items')->sql());
            self::assertInstanceOf(mysqli_result::class, $result);
            self::assertSame([], $result->fetch_all(MYSQLI_ASSOC));
        } finally {
            $database->drop();
        }
    }

    public function testCommitRetainsShadowRowsAcrossRollback(): void
    {
        $database = new MySqlDatabase();
        $endpoint = $database->endpoint;
        try {
            $native = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
            $native->set_charset('utf8mb4');
            $native->query('CREATE TABLE items (id INT PRIMARY KEY)');
            $execution = new ConnectionExecution($native);

            self::assertTrue($execution->beginTransaction());
            self::assertSame(1, $execution->executor()->execStatement('INSERT INTO items VALUES (7)'));
            self::assertTrue($execution->commit());
            self::assertTrue($execution->beginTransaction());
            self::assertTrue($execution->rollBack());
            $result = $native->query($execution->executor()->rewrite('SELECT id FROM items')->sql());
            self::assertInstanceOf(mysqli_result::class, $result);
            self::assertSame([['id' => '7']], $result->fetch_all(MYSQLI_ASSOC));
        } finally {
            $database->drop();
        }
    }

    public function testRollBackRestoresTheShadowSnapshot(): void
    {
        $database = new MySqlDatabase();
        $endpoint = $database->endpoint;
        try {
            $native = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
            $native->set_charset('utf8mb4');
            $native->query('CREATE TABLE items (id INT PRIMARY KEY)');
            $execution = new ConnectionExecution($native);

            self::assertTrue($execution->beginTransaction());
            self::assertSame(1, $execution->executor()->execStatement('INSERT INTO items VALUES (7)'));
            self::assertTrue($execution->rollBack());
            $result = $native->query($execution->executor()->rewrite('SELECT id FROM items')->sql());
            self::assertInstanceOf(mysqli_result::class, $result);
            self::assertSame([], $result->fetch_all(MYSQLI_ASSOC));
        } finally {
            $database->drop();
        }
    }

    public function testAutocommitCommitsShadowRows(): void
    {
        $database = new MySqlDatabase();
        $endpoint = $database->endpoint;
        try {
            $native = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
            $native->set_charset('utf8mb4');
            $native->query('CREATE TABLE items (id INT PRIMARY KEY)');
            $execution = new ConnectionExecution($native);

            self::assertTrue($execution->autocommit(false));
            self::assertSame(1, $execution->executor()->execStatement('INSERT INTO items VALUES (7)'));
            self::assertTrue($execution->autocommit(true));
            self::assertTrue($execution->beginTransaction());
            self::assertTrue($execution->rollBack());
            $result = $native->query($execution->executor()->rewrite('SELECT id FROM items')->sql());
            self::assertInstanceOf(mysqli_result::class, $result);
            self::assertSame([['id' => '7']], $result->fetch_all(MYSQLI_ASSOC));
        } finally {
            $database->drop();
        }
    }

    public function testReleaseSavepointRemovesTheNativeSavepoint(): void
    {
        $database = new MySqlDatabase();
        $endpoint = $database->endpoint;
        try {
            $native = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
            $native->set_charset('utf8mb4');
            $native->query('CREATE TABLE items (id INT PRIMARY KEY)');
            $execution = new ConnectionExecution($native);

            self::assertTrue($execution->beginTransaction());
            self::assertTrue($execution->savepoint('one'));
            self::assertTrue($execution->releaseSavepoint('one'));
            self::assertTrue($execution->rollBack());
        } finally {
            $database->drop();
        }
    }

    public function testSavepointRestoresShadowRowsOnRollbackToSavepoint(): void
    {
        $database = new MySqlDatabase();
        $endpoint = $database->endpoint;
        try {
            $native = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
            $native->set_charset('utf8mb4');
            $native->query('CREATE TABLE items (id INT PRIMARY KEY)');
            $execution = new ConnectionExecution($native);

            self::assertTrue($execution->beginTransaction());
            self::assertTrue($execution->savepoint('one'));
            self::assertSame(1, $execution->executor()->execStatement('INSERT INTO items VALUES (7)'));
            self::assertTrue($execution->realQuery('ROLLBACK TO SAVEPOINT one', $native->prepare(...)));
            $result = $native->query($execution->executor()->rewrite('SELECT id FROM items')->sql());
            self::assertInstanceOf(mysqli_result::class, $result);
            self::assertSame([], $result->fetch_all(MYSQLI_ASSOC));
            self::assertTrue($execution->rollBack());
        } finally {
            $database->drop();
        }
    }

    public function testExecuteQueryRetainsTheDispatchedAffectedRowCount(): void
    {
        $database = new MySqlDatabase();
        $endpoint = $database->endpoint;
        try {
            $native = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
            $native->set_charset('utf8mb4');
            $native->query('CREATE TABLE items (id INT PRIMARY KEY)');
            $execution = new ConnectionExecution($native);

            $result = $execution->executeQuery('SELECT ? AS id', [7], $native->prepare(...), static fn (): int => 7);
            self::assertInstanceOf(mysqli_result::class, $result);
            self::assertSame([['id' => '7']], $result->fetch_all(MYSQLI_ASSOC));
            self::assertSame(7, $execution->simulatedAffectedRows());
        } finally {
            $database->drop();
        }
    }

    public function testAffectedRowsUsesTheNativeCountBeforeSimulation(): void
    {
        $database = new MySqlDatabase();
        $endpoint = $database->endpoint;
        try {
            $native = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
            $native->set_charset('utf8mb4');
            $native->query('CREATE TABLE items (id INT PRIMARY KEY)');
            $execution = new ConnectionExecution($native);

            $native->query('INSERT INTO items VALUES (1), (2)');
            self::assertSame(2, $execution->affectedRows());
        } finally {
            $database->drop();
        }
    }

    public function testBeginTransactionDefersTheDefaultSnapshotUntilTheFirstRead(): void
    {
        $database = new MySqlDatabase();
        $endpoint = $database->endpoint;
        try {
            $native = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
            $native->set_charset('utf8mb4');
            $other = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
            try {
                $native->query('CREATE TABLE snapshot_rows (id INT PRIMARY KEY) ENGINE=InnoDB');
                $native->query('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
                $execution = new ConnectionExecution($native);
                self::assertTrue($execution->beginTransaction());
                $other->query('INSERT INTO snapshot_rows VALUES (1)');
                $result = $native->query('SELECT id FROM snapshot_rows');
                self::assertInstanceOf(mysqli_result::class, $result);
                self::assertSame([['id' => '1']], $result->fetch_all(MYSQLI_ASSOC));
            } finally {
                $native->rollback();
                $other->close();
                $native->close();
            }
        } finally {
            $database->drop();
        }
    }

    public function testCommitEndsTheNativeTransactionWithoutStartingAnother(): void
    {
        $database = new MySqlDatabase();
        $endpoint = $database->endpoint;
        try {
            $native = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
            $native->set_charset('utf8mb4');
            $execution = new ConnectionExecution($native);
            self::assertTrue($execution->beginTransaction());
            self::assertTrue($execution->commit());
            self::assertTrue($native->query('SET TRANSACTION ISOLATION LEVEL READ COMMITTED'));
            $native->close();
        } finally {
            $database->drop();
        }
    }

    public function testRollBackEndsTheNativeTransactionWithoutStartingAnother(): void
    {
        $database = new MySqlDatabase();
        $endpoint = $database->endpoint;
        try {
            $native = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
            $native->set_charset('utf8mb4');
            $execution = new ConnectionExecution($native);
            self::assertTrue($execution->beginTransaction());
            self::assertTrue($execution->rollBack());
            self::assertTrue($native->query('SET TRANSACTION ISOLATION LEVEL READ COMMITTED'));
            $native->close();
        } finally {
            $database->drop();
        }
    }

}
