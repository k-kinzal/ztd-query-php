<?php

declare(strict_types=1);

namespace Tests\Unit\Session;

use Container\Endpoint;
use Container\MySqlRelease;
use mysqli;
use mysqli_result;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Large;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Testcontainers\Testcontainers;
use Tests\Fake\MysqliServer;
use ZtdQuery\Adapter\Mysqli\Driver\MysqliConnection;
use ZtdQuery\Adapter\Mysqli\Driver\MysqliResultColumnExtractor;
use ZtdQuery\Adapter\Mysqli\Driver\MysqliResultStatement;
use ZtdQuery\Adapter\Mysqli\Session\ConnectionExecution;
use ZtdQuery\Adapter\Mysqli\Session\DescribedReads;
use ZtdQuery\Adapter\Mysqli\Session\MysqliDescribedResult;
use ZtdQuery\Adapter\Mysqli\Session\MysqliResultProcessor;
use ZtdQuery\Adapter\Mysqli\Session\ResultColumns;
use ZtdQuery\Adapter\Mysqli\ZtdMysqliException;
use ZtdQuery\Rewrite\QueryKind;
use ZtdQuery\Rewrite\RewritePlan;
use ZtdQuery\Sql\TransactionStatement;

#[CoversClass(ConnectionExecution::class)]
#[Large]
#[UsesClass(MysqliConnection::class)]
#[UsesClass(MysqliResultStatement::class)]
#[UsesClass(\ZtdQuery\Adapter\Mysqli\Driver\MysqliBinaryProtocolCoercion::class)]
#[UsesClass(MysqliResultColumnExtractor::class)]
#[UsesClass(MysqliResultProcessor::class)]
#[UsesClass(ZtdMysqliException::class)]
#[UsesClass(MysqliDescribedResult::class)]
#[UsesClass(DescribedReads::class)]
#[UsesClass(ResultColumns::class)]
final class ConnectionExecutionTest extends TestCase
{
    public function testNativeReturnsTheProvidedConnection(): void
    {
        $container = Testcontainers::run(MySqlRelease::fromEnvironment());
        $endpoint = $container->getData(Endpoint::class);
        $native = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        $native->set_charset('utf8mb4');
        try {
            $execution = new ConnectionExecution($native);

            self::assertSame($native, $execution->native());
        } finally {
            $native->close();
        }
    }

    public function testCharsetReadsTheCurrentCharacterWidthFromTheNativeConnection(): void
    {
        $native = MysqliServer::connect();
        try {
            $execution = new ConnectionExecution($native);
            $native->set_charset('utf8mb4');
            $utf8 = $execution->charset();
            self::assertNotNull($utf8);
            self::assertSame(4, get_object_vars($utf8)['max_length']);

            $native->set_charset('latin1');
            $latin = $execution->charset();
            self::assertNotNull($latin);
            self::assertSame(1, get_object_vars($latin)['max_length']);
        } finally {
            $native->close();
        }
    }

    public function testExecutorKeepsSimulatedWritesOffTheNativeConnection(): void
    {
        $container = Testcontainers::run(MySqlRelease::fromEnvironment());
        $endpoint = $container->getData(Endpoint::class);
        $native = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        $native->set_charset('utf8mb4');
        $native->query('CREATE TABLE items (id INT PRIMARY KEY)');
        try {
            $execution = new ConnectionExecution($native);

            self::assertSame(1, $execution->executor()->execStatement('INSERT INTO items VALUES (7)'));
            $result = $native->query('SELECT COUNT(*) FROM items');
            self::assertInstanceOf(mysqli_result::class, $result);
            self::assertSame(['0'], $result->fetch_row());
        } finally {
            $native->query('DROP TABLE items');
            $native->close();
        }
    }

    public function testCurrentDatabaseChangedMakesTheSessionReadTheTablesOfTheDatabaseSwitchedTo(): void
    {
        $container = Testcontainers::run(MySqlRelease::fromEnvironment());
        $endpoint = $container->getData(Endpoint::class);
        $native = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        $other = 'switch_' . bin2hex(random_bytes(6));
        $native->query("CREATE DATABASE `$other`");
        try {
            $execution = new ConnectionExecution($native);
            $execution->currentDatabaseChanged();
            $execution->executor()->execStatement('CREATE TABLE contacts (id INT PRIMARY KEY)');
            $execution->executor()->execStatement('INSERT INTO contacts VALUES (1)');
            $before = $execution->executor()->rewrite('SELECT * FROM contacts')->sql();
            $native->select_db($other);
            $execution->currentDatabaseChanged();
            $after = $execution->executor()->rewrite('SELECT * FROM contacts')->sql();

            self::assertStringStartsWith('WITH `contacts` AS', $before);
            self::assertSame('SELECT * FROM contacts', $after);
        } finally {
            $native->query("DROP DATABASE IF EXISTS `$other`");
            $native->close();
        }
    }

    public function testSimulatedAffectedRowsStartsWithoutAnOverride(): void
    {
        $container = Testcontainers::run(MySqlRelease::fromEnvironment());
        $endpoint = $container->getData(Endpoint::class);
        $native = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        $native->set_charset('utf8mb4');
        try {
            $execution = new ConnectionExecution($native);

            self::assertNull($execution->simulatedAffectedRows());
        } finally {
            $native->close();
        }
    }

    public function testQueryAnswersTrueForASimulatedWrite(): void
    {
        $container = Testcontainers::run(MySqlRelease::fromEnvironment());
        $endpoint = $container->getData(Endpoint::class);
        $native = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        $native->set_charset('utf8mb4');
        $native->query('CREATE TABLE items (id INT PRIMARY KEY)');
        try {
            $execution = new ConnectionExecution($native);

            self::assertTrue($execution->query('INSERT INTO items VALUES (7), (8)', MYSQLI_STORE_RESULT));
            self::assertSame(2, $execution->simulatedAffectedRows());
            $result = $native->query('SELECT COUNT(*) FROM items');
            self::assertInstanceOf(mysqli_result::class, $result);
            self::assertSame(['0'], $result->fetch_row());
        } finally {
            $native->query('DROP TABLE items');
            $native->close();
        }
    }

    public function testQueryReadsOverTheTextProtocol(): void
    {
        $container = Testcontainers::run(MySqlRelease::fromEnvironment());
        $endpoint = $container->getData(Endpoint::class);
        $native = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        $native->set_charset('utf8mb4');
        $native->query('CREATE TABLE items (id INT PRIMARY KEY)');
        try {
            $execution = new ConnectionExecution($native);

            self::assertTrue($execution->query('INSERT INTO items VALUES (7)', MYSQLI_STORE_RESULT));
            $result = $execution->query('SELECT id FROM items', MYSQLI_STORE_RESULT);
            self::assertInstanceOf(mysqli_result::class, $result);
            self::assertSame([['id' => '7']], $result->fetch_all(MYSQLI_ASSOC));
            self::assertNull($execution->simulatedAffectedRows());
        } finally {
            $native->query('DROP TABLE items');
            $native->close();
        }
    }

    public function testQueryKeepsTheUnbufferedResultMode(): void
    {
        $container = Testcontainers::run(MySqlRelease::fromEnvironment());
        $endpoint = $container->getData(Endpoint::class);
        $native = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        $fixture = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        $native->set_charset('utf8mb4');
        $fixture->query('CREATE TABLE items (id INT PRIMARY KEY)');
        try {
            $execution = new ConnectionExecution($native);

            self::assertTrue($execution->query('INSERT INTO items VALUES (7)', MYSQLI_STORE_RESULT));
            $result = $execution->query('SELECT id FROM items', MYSQLI_USE_RESULT);
            self::assertInstanceOf(mysqli_result::class, $result);
            self::assertSame(0, $result->num_rows);
            self::assertSame([['7']], $result->fetch_all());
        } finally {
            $native->close();
            $fixture->query('DROP TABLE items');
            $fixture->close();
        }
    }

    public function testQueryRunsStatementsThePreparedProtocolRefuses(): void
    {
        $container = Testcontainers::run(MySqlRelease::fromEnvironment());
        $endpoint = $container->getData(Endpoint::class);
        $native = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        try {
            $native->set_charset('utf8mb4');
            $execution = new ConnectionExecution($native);

            $result = $execution->query('SHOW WARNINGS', MYSQLI_STORE_RESULT);
            self::assertInstanceOf(mysqli_result::class, $result);
            self::assertSame([], $result->fetch_all(MYSQLI_ASSOC));
        } finally {
            $native->close();
        }
    }

    public function testQuerySubmitsAnAsynchronousWriteThatIsAppliedWhenReaped(): void
    {
        $container = Testcontainers::run(MySqlRelease::fromEnvironment());
        $endpoint = $container->getData(Endpoint::class);
        $native = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        $fixture = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        $native->set_charset('utf8mb4');
        $fixture->query('CREATE TABLE items (id INT PRIMARY KEY)');
        try {
            $execution = new ConnectionExecution($native);

            self::assertTrue($execution->query('INSERT INTO items VALUES (7)', MYSQLI_ASYNC));
            self::assertTrue($execution->reapAsyncQuery());
            self::assertSame(1, $execution->simulatedAffectedRows());
            $result = $execution->query('SELECT id FROM items', MYSQLI_STORE_RESULT);
            self::assertInstanceOf(mysqli_result::class, $result);
            self::assertSame([['id' => '7']], $result->fetch_all(MYSQLI_ASSOC));
        } finally {
            $native->close();
            $fixture->query('DROP TABLE items');
            $fixture->close();
        }
    }

    public function testReapAsyncQueryAnswersTheNativeResultOfAnAsynchronousRead(): void
    {
        $container = Testcontainers::run(MySqlRelease::fromEnvironment());
        $endpoint = $container->getData(Endpoint::class);
        $native = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        $fixture = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        $native->set_charset('utf8mb4');
        $fixture->query('CREATE TABLE items (id INT PRIMARY KEY)');
        try {
            $execution = new ConnectionExecution($native);

            self::assertTrue($execution->query('INSERT INTO items VALUES (7)', MYSQLI_STORE_RESULT));
            self::assertTrue($execution->query('SELECT id FROM items', MYSQLI_ASYNC));
            $result = $execution->reapAsyncQuery();
            self::assertInstanceOf(mysqli_result::class, $result);
            self::assertSame([['id' => '7']], $result->fetch_all(MYSQLI_ASSOC));
        } finally {
            $native->close();
            $fixture->query('DROP TABLE items');
            $fixture->close();
        }
    }

    public function testRealQueryLeavesAReadForStoreResult(): void
    {
        $container = Testcontainers::run(MySqlRelease::fromEnvironment());
        $endpoint = $container->getData(Endpoint::class);
        $native = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        $fixture = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        $native->set_charset('utf8mb4');
        $fixture->query('CREATE TABLE items (id INT PRIMARY KEY)');
        try {
            $execution = new ConnectionExecution($native);

            self::assertTrue($execution->query('INSERT INTO items VALUES (7)', MYSQLI_STORE_RESULT));
            self::assertTrue($execution->realQuery('SELECT id FROM items'));
            $result = $native->store_result();
            self::assertInstanceOf(mysqli_result::class, $result);
            self::assertSame([['id' => '7']], $result->fetch_all(MYSQLI_ASSOC));
        } finally {
            $native->close();
            $fixture->query('DROP TABLE items');
            $fixture->close();
        }
    }

    public function testRealQueryLeavesNoResultAfterASimulatedWrite(): void
    {
        $container = Testcontainers::run(MySqlRelease::fromEnvironment());
        $endpoint = $container->getData(Endpoint::class);
        $native = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        $native->set_charset('utf8mb4');
        $native->query('CREATE TABLE items (id INT PRIMARY KEY)');
        try {
            $execution = new ConnectionExecution($native);

            self::assertTrue($execution->realQuery('INSERT INTO items VALUES (7)'));
            self::assertSame(1, $execution->simulatedAffectedRows());
            self::assertFalse($native->store_result());
            $result = $native->query('SELECT COUNT(*) FROM items');
            self::assertInstanceOf(mysqli_result::class, $result);
            self::assertSame(['0'], $result->fetch_row());
        } finally {
            $native->query('DROP TABLE items');
            $native->close();
        }
    }

    public function testPlanAnswersNullWhenZtdIsDisabled(): void
    {
        $container = Testcontainers::run(MySqlRelease::fromEnvironment());
        $endpoint = $container->getData(Endpoint::class);
        $native = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        $native->set_charset('utf8mb4');
        $native->query('CREATE TABLE items (id INT PRIMARY KEY)');
        try {
            $execution = new ConnectionExecution($native);

            $execution->executor()->session()->disable();
            self::assertNull($execution->plan('SELECT id FROM items'));
        } finally {
            $native->query('DROP TABLE items');
            $native->close();
        }
    }

    public function testPlanAnswersTheTransactionStatement(): void
    {
        $container = Testcontainers::run(MySqlRelease::fromEnvironment());
        $endpoint = $container->getData(Endpoint::class);
        $native = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        try {
            $native->set_charset('utf8mb4');
            $execution = new ConnectionExecution($native);

            self::assertInstanceOf(TransactionStatement::class, $execution->plan('BEGIN'));
        } finally {
            $native->close();
        }
    }

    public function testPlanAnswersTheRewritePlan(): void
    {
        $container = Testcontainers::run(MySqlRelease::fromEnvironment());
        $endpoint = $container->getData(Endpoint::class);
        $native = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        $native->set_charset('utf8mb4');
        $native->query('CREATE TABLE items (id INT PRIMARY KEY)');
        try {
            $execution = new ConnectionExecution($native);

            $plan = $execution->plan('INSERT INTO items VALUES (7)');
            self::assertInstanceOf(RewritePlan::class, $plan);
            self::assertSame(QueryKind::WRITE_SIMULATED, $plan->kind());
        } finally {
            $native->query('DROP TABLE items');
            $native->close();
        }
    }

    public function testPlanWrapsRewriteRefusals(): void
    {
        $container = Testcontainers::run(MySqlRelease::fromEnvironment());
        $endpoint = $container->getData(Endpoint::class);
        $native = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        $native->set_charset('utf8mb4');
        $native->query('CREATE TABLE items (id INT PRIMARY KEY)');
        try {
            $execution = new ConnectionExecution($native);

            $this->expectException(ZtdMysqliException::class);
            $execution->plan('INSERT INTO items VALUES (7, 8)');
        } finally {
            $native->query('DROP TABLE items');
            $native->close();
        }
    }

    public function testPassthroughAppliesATransactionStatementThatSucceeded(): void
    {
        $container = Testcontainers::run(MySqlRelease::fromEnvironment());
        $endpoint = $container->getData(Endpoint::class);
        $native = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        $native->set_charset('utf8mb4');
        $native->query('CREATE TABLE items (id INT PRIMARY KEY)');
        try {
            $execution = new ConnectionExecution($native);

            $begin = $execution->plan('BEGIN');
            self::assertInstanceOf(TransactionStatement::class, $begin);
            self::assertTrue($execution->passthrough($begin, true));
            self::assertSame(1, $execution->executor()->execStatement('INSERT INTO items VALUES (7)'));
            $rollback = $execution->plan('ROLLBACK');
            self::assertInstanceOf(TransactionStatement::class, $rollback);
            self::assertTrue($execution->passthrough($rollback, true));
            $result = $native->query($execution->executor()->rewrite('SELECT id FROM items')->sql());
            self::assertInstanceOf(mysqli_result::class, $result);
            self::assertSame([], $result->fetch_all(MYSQLI_ASSOC));
        } finally {
            $native->query('DROP TABLE items');
            $native->close();
        }
    }

    public function testPassthroughLeavesTheSessionAloneWhenTheStatementFailed(): void
    {
        $container = Testcontainers::run(MySqlRelease::fromEnvironment());
        $endpoint = $container->getData(Endpoint::class);
        $native = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        $native->set_charset('utf8mb4');
        $native->query('CREATE TABLE items (id INT PRIMARY KEY)');
        try {
            $execution = new ConnectionExecution($native);

            $rollback = $execution->plan('ROLLBACK');
            self::assertInstanceOf(TransactionStatement::class, $rollback);
            self::assertSame(1, $execution->executor()->execStatement('INSERT INTO items VALUES (7)'));
            self::assertFalse($execution->passthrough($rollback, false));
            $result = $native->query($execution->executor()->rewrite('SELECT id FROM items')->sql());
            self::assertInstanceOf(mysqli_result::class, $result);
            self::assertSame([['id' => '7']], $result->fetch_all(MYSQLI_ASSOC));
        } finally {
            $native->query('DROP TABLE items');
            $native->close();
        }
    }

    public function testSimulateAnswersFalseWhenTheNativeQueryFailed(): void
    {
        $container = Testcontainers::run(MySqlRelease::fromEnvironment());
        $endpoint = $container->getData(Endpoint::class);
        $native = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        $native->set_charset('utf8mb4');
        $native->query('CREATE TABLE items (id INT PRIMARY KEY)');
        try {
            $execution = new ConnectionExecution($native);

            $plan = $execution->plan('INSERT INTO items VALUES (7)');
            self::assertInstanceOf(RewritePlan::class, $plan);
            self::assertFalse($execution->simulate($plan, false));
            self::assertNull($execution->simulatedAffectedRows());
        } finally {
            $native->query('DROP TABLE items');
            $native->close();
        }
    }

    public function testRealQuerySynchronizesTransactionStatements(): void
    {
        $container = Testcontainers::run(MySqlRelease::fromEnvironment());
        $endpoint = $container->getData(Endpoint::class);
        $native = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        $native->set_charset('utf8mb4');
        $native->query('CREATE TABLE items (id INT PRIMARY KEY)');
        try {
            $execution = new ConnectionExecution($native);

            self::assertTrue($execution->realQuery('BEGIN'));
            self::assertSame(1, $execution->executor()->execStatement('INSERT INTO items VALUES (7)'));
            self::assertTrue($execution->realQuery('ROLLBACK'));
            $result = $native->query($execution->executor()->rewrite('SELECT id FROM items')->sql());
            self::assertInstanceOf(mysqli_result::class, $result);
            self::assertSame([], $result->fetch_all(MYSQLI_ASSOC));
        } finally {
            $native->query('DROP TABLE items');
            $native->close();
        }
    }

    public function testBeginTransactionCreatesAShadowRollbackScope(): void
    {
        $container = Testcontainers::run(MySqlRelease::fromEnvironment());
        $endpoint = $container->getData(Endpoint::class);
        $native = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        $native->set_charset('utf8mb4');
        $native->query('CREATE TABLE items (id INT PRIMARY KEY)');
        try {
            $execution = new ConnectionExecution($native);

            self::assertTrue($execution->beginTransaction());
            self::assertSame(1, $execution->executor()->execStatement('INSERT INTO items VALUES (7)'));
            self::assertTrue($execution->rollBack());
            $result = $native->query($execution->executor()->rewrite('SELECT id FROM items')->sql());
            self::assertInstanceOf(mysqli_result::class, $result);
            self::assertSame([], $result->fetch_all(MYSQLI_ASSOC));
        } finally {
            $native->query('DROP TABLE items');
            $native->close();
        }
    }

    public function testCommitRetainsShadowRowsAcrossRollback(): void
    {
        $container = Testcontainers::run(MySqlRelease::fromEnvironment());
        $endpoint = $container->getData(Endpoint::class);
        $native = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        $native->set_charset('utf8mb4');
        $native->query('CREATE TABLE items (id INT PRIMARY KEY)');
        try {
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
            $native->query('DROP TABLE items');
            $native->close();
        }
    }

    public function testRollBackRestoresTheShadowSnapshot(): void
    {
        $container = Testcontainers::run(MySqlRelease::fromEnvironment());
        $endpoint = $container->getData(Endpoint::class);
        $native = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        $native->set_charset('utf8mb4');
        $native->query('CREATE TABLE items (id INT PRIMARY KEY)');
        try {
            $execution = new ConnectionExecution($native);

            self::assertTrue($execution->beginTransaction());
            self::assertSame(1, $execution->executor()->execStatement('INSERT INTO items VALUES (7)'));
            self::assertTrue($execution->rollBack());
            $result = $native->query($execution->executor()->rewrite('SELECT id FROM items')->sql());
            self::assertInstanceOf(mysqli_result::class, $result);
            self::assertSame([], $result->fetch_all(MYSQLI_ASSOC));
        } finally {
            $native->query('DROP TABLE items');
            $native->close();
        }
    }

    public function testAutocommitCommitsShadowRows(): void
    {
        $container = Testcontainers::run(MySqlRelease::fromEnvironment());
        $endpoint = $container->getData(Endpoint::class);
        $native = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        $native->set_charset('utf8mb4');
        $native->query('CREATE TABLE items (id INT PRIMARY KEY)');
        try {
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
            $native->query('DROP TABLE items');
            $native->close();
        }
    }

    public function testReleaseSavepointRemovesTheNativeSavepoint(): void
    {
        $container = Testcontainers::run(MySqlRelease::fromEnvironment());
        $endpoint = $container->getData(Endpoint::class);
        $native = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        $native->set_charset('utf8mb4');
        try {
            $execution = new ConnectionExecution($native);

            self::assertTrue($execution->beginTransaction());
            self::assertTrue($execution->savepoint('one'));
            self::assertTrue($execution->releaseSavepoint('one'));
            self::assertTrue($execution->rollBack());
        } finally {
            $native->close();
        }
    }

    public function testSavepointRestoresShadowRowsOnRollbackToSavepoint(): void
    {
        $container = Testcontainers::run(MySqlRelease::fromEnvironment());
        $endpoint = $container->getData(Endpoint::class);
        $native = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        $native->set_charset('utf8mb4');
        $native->query('CREATE TABLE items (id INT PRIMARY KEY)');
        try {
            $execution = new ConnectionExecution($native);

            self::assertTrue($execution->beginTransaction());
            self::assertTrue($execution->savepoint('one'));
            self::assertSame(1, $execution->executor()->execStatement('INSERT INTO items VALUES (7)'));
            self::assertTrue($execution->realQuery('ROLLBACK TO SAVEPOINT one'));
            $result = $native->query($execution->executor()->rewrite('SELECT id FROM items')->sql());
            self::assertInstanceOf(mysqli_result::class, $result);
            self::assertSame([], $result->fetch_all(MYSQLI_ASSOC));
            self::assertTrue($execution->rollBack());
        } finally {
            $native->query('DROP TABLE items');
            $native->close();
        }
    }

    public function testExecuteQueryRetainsTheDispatchedAffectedRowCount(): void
    {
        $container = Testcontainers::run(MySqlRelease::fromEnvironment());
        $endpoint = $container->getData(Endpoint::class);
        $native = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        $native->set_charset('utf8mb4');
        try {
            $execution = new ConnectionExecution($native);

            $result = $execution->executeQuery('SELECT ? AS id', [7], $native->prepare(...), static fn (): int => 7);
            self::assertInstanceOf(mysqli_result::class, $result);
            self::assertSame([['id' => '7']], $result->fetch_all(MYSQLI_ASSOC));
            self::assertSame(7, $execution->simulatedAffectedRows());
        } finally {
            $native->close();
        }
    }

    public function testAffectedRowsUsesTheNativeCountBeforeSimulation(): void
    {
        $container = Testcontainers::run(MySqlRelease::fromEnvironment());
        $endpoint = $container->getData(Endpoint::class);
        $native = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        $native->set_charset('utf8mb4');
        $native->query('CREATE TABLE items (id INT PRIMARY KEY)');
        try {
            $execution = new ConnectionExecution($native);

            $native->query('INSERT INTO items VALUES (1), (2)');
            self::assertSame(2, $execution->affectedRows());
        } finally {
            $native->query('DROP TABLE items');
            $native->close();
        }
    }

    public function testBeginTransactionDefersTheDefaultSnapshotUntilTheFirstRead(): void
    {
        $container = Testcontainers::run(MySqlRelease::fromEnvironment());
        $endpoint = $container->getData(Endpoint::class);
        $native = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        $native->set_charset('utf8mb4');
        $other = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        $native->query('CREATE TABLE snapshot_rows (id INT PRIMARY KEY) ENGINE=InnoDB');
        try {
            $native->query('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            $execution = new ConnectionExecution($native);
            self::assertTrue($execution->beginTransaction());
            $other->query('INSERT INTO snapshot_rows VALUES (1)');
            $result = $native->query('SELECT id FROM snapshot_rows');
            self::assertInstanceOf(mysqli_result::class, $result);
            self::assertSame([['id' => '1']], $result->fetch_all(MYSQLI_ASSOC));
        } finally {
            $native->rollback();
            $native->query('DROP TABLE snapshot_rows');
            $other->close();
            $native->close();
        }
    }

    public function testCommitEndsTheNativeTransactionWithoutStartingAnother(): void
    {
        $container = Testcontainers::run(MySqlRelease::fromEnvironment());
        $endpoint = $container->getData(Endpoint::class);
        $native = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        try {
            $native->set_charset('utf8mb4');
            $execution = new ConnectionExecution($native);
            self::assertTrue($execution->beginTransaction());
            self::assertTrue($execution->commit());
            self::assertTrue($native->query('SET TRANSACTION ISOLATION LEVEL READ COMMITTED'));
        } finally {
            $native->close();
        }
    }

    public function testRollBackEndsTheNativeTransactionWithoutStartingAnother(): void
    {
        $container = Testcontainers::run(MySqlRelease::fromEnvironment());
        $endpoint = $container->getData(Endpoint::class);
        $native = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        try {
            $native->set_charset('utf8mb4');
            $execution = new ConnectionExecution($native);
            self::assertTrue($execution->beginTransaction());
            self::assertTrue($execution->rollBack());
            self::assertTrue($native->query('SET TRANSACTION ISOLATION LEVEL READ COMMITTED'));
        } finally {
            $native->close();
        }
    }

    public function testExecutorIsCreatedWhenFirstUsedOnAConnectionConnectedLater(): void
    {
        $container = Testcontainers::run(MySqlRelease::fromEnvironment());
        $endpoint = $container->getData(Endpoint::class);
        $native = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        $native->set_charset('utf8mb4');
        $native->query('CREATE TABLE items (id INT PRIMARY KEY)');
        $later = new mysqli();
        try {
            $execution = new ConnectionExecution($native);

            $deferred = new ConnectionExecution($later);
            self::assertTrue($later->real_connect($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port));
            self::assertTrue($deferred->query('INSERT INTO items VALUES (7)', MYSQLI_STORE_RESULT));
            $result = $deferred->query('SELECT id FROM items', MYSQLI_STORE_RESULT);
            self::assertInstanceOf(mysqli_result::class, $result);
            self::assertSame([['id' => '7']], $result->fetch_all(MYSQLI_ASSOC));
        } finally {
            $native->query('DROP TABLE items');
            $later->close();
            $native->close();
        }
    }

    public function testReadsAnswersTheSameDescribedReadsEachTime(): void
    {
        $native = MysqliServer::connect();
        try {
            $execution = new ConnectionExecution($native);

            self::assertSame($execution->reads(), $execution->reads());
        } finally {
            $native->close();
        }
    }
}
