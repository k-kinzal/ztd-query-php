<?php

declare(strict_types=1);

namespace Tests\Unit;

use Container\Endpoint;
use Container\MySqlRelease;
use mysqli;
use mysqli_result;
use mysqli_sql_exception;
use mysqli_stmt;
use mysqli_warning;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Large;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Testcontainers\Testcontainers;
use Tests\Fake\MysqliProperties;
use ZtdQuery\Adapter\Mysqli\Driver\MysqliConnection;
use ZtdQuery\Adapter\Mysqli\Driver\MysqliResultColumnExtractor;
use ZtdQuery\Adapter\Mysqli\Driver\MysqliResultStatement;
use ZtdQuery\Adapter\Mysqli\Native\MysqliPoll;
use ZtdQuery\Adapter\Mysqli\Native\MysqliStatementBindingBridge;
use ZtdQuery\Adapter\Mysqli\Session\MysqliResultProcessor;
use ZtdQuery\Adapter\Mysqli\ZtdMysqli;
use ZtdQuery\Adapter\Mysqli\ZtdMysqliException;
use ZtdQuery\Adapter\Mysqli\ZtdMysqliStatement;
use ZtdQuery\Config\ZtdConfig;
use ZtdQuery\Exception\UnsupportedSqlException;
use ZtdQuery\Platform;
use ZtdQuery\Platform\MySql\MySqlPlatform;
use ZtdQuery\Platform\MySql\MySqlTransactionStatementParser;
use ZtdQuery\ResultSelectRunner;
use ZtdQuery\Rewrite\QueryKind;
use ZtdQuery\Rewrite\RewritePlan;
use ZtdQuery\Rewrite\SqlRewriter;
use ZtdQuery\Shadow\ShadowStore;
use ZtdQuery\Sql\TransactionStatement;

#[CoversClass(ZtdMysqli::class)]
#[CoversClass(\ZtdQuery\Adapter\Mysqli\Session\ConnectionExecution::class)]
#[CoversClass(\ZtdQuery\Adapter\Mysqli\Session\MultiQueryExecution::class)]
#[Large]
#[UsesClass(MysqliConnection::class)]
#[UsesClass(MysqliPoll::class)]
#[UsesClass(ZtdMysqliStatement::class)]
#[UsesClass(\ZtdQuery\Adapter\Mysqli\Session\StatementExecution::class)]
#[UsesClass(ZtdMysqliException::class)]
#[UsesClass(MysqliStatementBindingBridge::class)]
#[UsesClass(MysqliResultProcessor::class)]
#[UsesClass(MysqliResultStatement::class)]
#[UsesClass(MysqliResultColumnExtractor::class)]
#[UsesClass(\ZtdQuery\Adapter\Mysqli\Driver\MysqliBinaryProtocolCoercion::class)]
final class ZtdMysqliTest extends TestCase
{
    public function testQueryUsesTheInjectedPlatform(): void
    {
        $container = Testcontainers::run(MySqlRelease::fromEnvironment());
        $endpoint = $container->getData(Endpoint::class);
        $config = new ZtdConfig();
        $platform = self::createMock(Platform::class);
        $dialect = new MySqlPlatform();
        $platform->expects(self::once())->method('reflectSchema')
            ->with(self::isInstanceOf(MysqliConnection::class))
            ->willReturnCallback($dialect->reflectSchema(...));
        $platform->method('reflectViews')->willReturnCallback($dialect->reflectViews(...));
        $platform->expects(self::once())->method('createRewriter')->willReturnCallback($dialect->createRewriter(...));
        $platform->method('resultColumnTypeResolver')->willReturn($dialect->resultColumnTypeResolver());
        $ztd = new ZtdMysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port, null, $config, $platform);
        self::assertSame(mysqli_get_client_info(), $ztd->client_info);
        $result = $ztd->query('SELECT 42 AS id');
        self::assertInstanceOf(mysqli_result::class, $result);
        self::assertSame([['id' => '42']], $result->fetch_all(MYSQLI_ASSOC));
        $ztd->close();
    }

    public function testBegin_transactionDefersTheDefaultSnapshotUntilTheFirstRead(): void
    {
        $container = Testcontainers::run(MySqlRelease::fromEnvironment());
        $endpoint = $container->getData(Endpoint::class);
        $connection = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        $connection->set_charset('utf8mb4');
        $other = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        $connection->query('CREATE TABLE snapshot_rows (id INT PRIMARY KEY) ENGINE=InnoDB');
        try {
            $connection->query('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            $ztd = ZtdMysqli::fromMysqli($connection);
            self::assertTrue($ztd->begin_transaction());
            $other->query('INSERT INTO snapshot_rows VALUES (1)');
            $result = $connection->query('SELECT id FROM snapshot_rows');
            self::assertInstanceOf(mysqli_result::class, $result);
            self::assertSame([['id' => '1']], $result->fetch_all(MYSQLI_ASSOC));
        } finally {
            $connection->rollback();
            $connection->query('DROP TABLE snapshot_rows');
            $other->close();
            $connection->close();
        }
    }

    public function testFromMysqliUsesTheInjectedPlatform(): void
    {
        $container = Testcontainers::run(MySqlRelease::fromEnvironment());
        $endpoint = $container->getData(Endpoint::class);
        $connection = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        try {
            $connection->set_charset('utf8mb4');
            $config = ZtdConfig::default();
            $rewriter = self::createStub(SqlRewriter::class);
            $platform = \Tests\Fake\QueryExecutorBuilder::platform($rewriter);
            $ztd = ZtdMysqli::fromMysqli($connection, $config, $platform);
            self::assertTrue($ztd->isZtdEnabled());
        } finally {
            $connection->close();
        }
    }

    public function testEnableZtdRestoresDisabledMode(): void
    {
        $container = Testcontainers::run(MySqlRelease::fromEnvironment());
        $endpoint = $container->getData(Endpoint::class);
        $connection = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        try {
            $connection->set_charset('utf8mb4');
            $ztd = ZtdMysqli::fromMysqli($connection);
            $ztd->disableZtd();
            self::assertFalse($ztd->isZtdEnabled());
            $ztd->enableZtd();
            self::assertTrue($ztd->isZtdEnabled());
        } finally {
            $connection->close();
        }
    }

    public function testDisableZtdDisablesRewriting(): void
    {
        $container = Testcontainers::run(MySqlRelease::fromEnvironment());
        $endpoint = $container->getData(Endpoint::class);
        $connection = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        try {
            $connection->set_charset('utf8mb4');
            $ztd = ZtdMysqli::fromMysqli($connection);
            self::assertTrue($ztd->isZtdEnabled());
            $ztd->disableZtd();
            self::assertFalse($ztd->isZtdEnabled());
        } finally {
            $connection->close();
        }
    }

    public function testIsZtdEnabledDefaultsToTrue(): void
    {
        $container = Testcontainers::run(MySqlRelease::fromEnvironment());
        $endpoint = $container->getData(Endpoint::class);
        $connection = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        try {
            $connection->set_charset('utf8mb4');
            $ztd = ZtdMysqli::fromMysqli($connection);
            self::assertTrue($ztd->isZtdEnabled());
        } finally {
            $connection->close();
        }
    }

    public function testPrepareReturnsTheNativeStatementWhenDisabled(): void
    {
        $container = Testcontainers::run(MySqlRelease::fromEnvironment());
        $endpoint = $container->getData(Endpoint::class);
        $connection = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        try {
            $connection->set_charset('utf8mb4');
            $ztd = ZtdMysqli::fromMysqli($connection);
            $ztd->disableZtd();
            $statement = $ztd->prepare('SELECT 7 AS id');
            self::assertInstanceOf(mysqli_stmt::class, $statement);
            self::assertNotInstanceOf(ZtdMysqliStatement::class, $statement);
            self::assertTrue($statement->execute());
            $result = $statement->get_result();
            self::assertInstanceOf(mysqli_result::class, $result);
            self::assertSame([['id' => 7]], $result->fetch_all(MYSQLI_ASSOC));
        } finally {
            $connection->close();
        }
    }

    public function testPrepareReturnsASimulatedStatementWhenEnabled(): void
    {
        $container = Testcontainers::run(MySqlRelease::fromEnvironment());
        $endpoint = $container->getData(Endpoint::class);
        $connection = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        try {
            $connection->set_charset('utf8mb4');
            $ztd = ZtdMysqli::fromMysqli($connection);
            $statement = $ztd->prepare('SELECT 7 AS id');
            self::assertInstanceOf(ZtdMysqliStatement::class, $statement);
            self::assertTrue($statement->execute());
            $result = $statement->get_result();
            self::assertInstanceOf(mysqli_result::class, $result);
            self::assertSame([['id' => 7]], $result->fetch_all(MYSQLI_ASSOC));
        } finally {
            $connection->close();
        }
    }

    public function testPrepareWrapsRewriteFailures(): void
    {
        $container = Testcontainers::run(MySqlRelease::fromEnvironment());
        $endpoint = $container->getData(Endpoint::class);
        $connection = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        $connection->set_charset('utf8mb4');
        $store = new ShadowStore();
        $rewriter = self::createStub(SqlRewriter::class);
        $rewriter->method('transactionStatement')->willReturnCallback((new MySqlTransactionStatementParser())->parse(...));
        $platform = \Tests\Fake\QueryExecutorBuilder::platform($rewriter, $store);
        $ztd = ZtdMysqli::fromMysqli($connection, null, $platform);
        $rewriter->method('rewrite')->willThrowException(new UnsupportedSqlException('DROP DATABASE forbidden', 'Unsupported'));
        try {
            $ztd->prepare('DROP DATABASE forbidden');
            self::fail('Expected write protection.');
        } catch (ZtdMysqliException $exception) {
            self::assertStringContainsString('ZTD Write Protection', $exception->getMessage());
            self::assertSame(0, $exception->getCode());
            self::assertNotNull($exception->getPrevious());
        } finally {
            $connection->close();
        }
    }

    public function testPrepareAndQueriesPreserveNativeFalseResults(): void
    {
        $container = Testcontainers::run(MySqlRelease::fromEnvironment());
        $endpoint = $container->getData(Endpoint::class);
        $connection = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        $connection->set_charset('utf8mb4');
        $store = new ShadowStore();
        $rewriter = self::createStub(SqlRewriter::class);
        $rewriter->method('transactionStatement')->willReturnCallback((new MySqlTransactionStatementParser())->parse(...));
        $platform = \Tests\Fake\QueryExecutorBuilder::platform($rewriter, $store);
        $ztd = ZtdMysqli::fromMysqli($connection, null, $platform);
        $rewriter->method('rewrite')->willReturn(new RewritePlan('SELECT missing_column', QueryKind::READ));
        mysqli_report(MYSQLI_REPORT_OFF);
        try {
            self::assertFalse($ztd->prepare('SELECT missing_column'));
            self::assertFalse($ztd->query('SELECT missing_column'));
            self::assertFalse($ztd->real_query('SELECT missing_column'));
            self::assertFalse($ztd->execute_query('SELECT missing_column'));
        } finally {
            mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
            $connection->close();
        }
    }

    public function testQueryReadsTheNativeResultWhenDisabled(): void
    {
        $container = Testcontainers::run(MySqlRelease::fromEnvironment());
        $endpoint = $container->getData(Endpoint::class);
        $connection = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        try {
            $connection->set_charset('utf8mb4');
            $ztd = ZtdMysqli::fromMysqli($connection);
            $ztd->disableZtd();
            $result = $ztd->query('SELECT 7 AS id', MYSQLI_USE_RESULT);
            self::assertInstanceOf(mysqli_result::class, $result);
            self::assertSame([['id' => '7']], $result->fetch_all(MYSQLI_ASSOC));
        } finally {
            $connection->close();
        }
    }

    public function testQueryReturnsFalseWhenThePreparedExecutionFails(): void
    {
        $container = Testcontainers::run(MySqlRelease::fromEnvironment());
        $endpoint = $container->getData(Endpoint::class);
        $connection = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        $connection->set_charset('utf8mb4');
        $store = new ShadowStore();
        $rewriter = self::createStub(SqlRewriter::class);
        $rewriter->method('transactionStatement')->willReturnCallback((new MySqlTransactionStatementParser())->parse(...));
        $platform = \Tests\Fake\QueryExecutorBuilder::platform($rewriter, $store);
        $ztd = ZtdMysqli::fromMysqli($connection, null, $platform);
        $connection->query('CREATE TEMPORARY TABLE duplicate_keys (id INT PRIMARY KEY)');
        $connection->query('INSERT INTO duplicate_keys VALUES (1)');
        $rewriter->method('rewrite')->willReturn(new RewritePlan('INSERT INTO duplicate_keys VALUES (1)', QueryKind::READ));
        mysqli_report(MYSQLI_REPORT_OFF);
        try {
            self::assertFalse($ztd->query('INSERT INTO duplicate_keys VALUES (1)'));
            self::assertFalse($ztd->execute_query('INSERT INTO duplicate_keys VALUES (1)'));
        } finally {
            mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
            $connection->close();
        }
    }

    public function testQueryReturnsTrueWithoutAResultSet(): void
    {
        $container = Testcontainers::run(MySqlRelease::fromEnvironment());
        $endpoint = $container->getData(Endpoint::class);
        $connection = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        try {
            $connection->set_charset('utf8mb4');
            $store = new ShadowStore();
            $rewriter = self::createStub(SqlRewriter::class);
            $rewriter->method('transactionStatement')->willReturnCallback((new MySqlTransactionStatementParser())->parse(...));
            $platform = \Tests\Fake\QueryExecutorBuilder::platform($rewriter, $store);
            $ztd = ZtdMysqli::fromMysqli($connection, null, $platform);
            $rewriter->method('rewrite')->willReturn(new RewritePlan('DO 1', QueryKind::READ));
            self::assertTrue($ztd->query('DO 1'));
        } finally {
            $connection->close();
        }
    }

    public function testQueryAnswersWhatNativeMysqliAnswersForWritesAndReads(): void
    {
        $container = Testcontainers::run(MySqlRelease::fromEnvironment());
        $endpoint = $container->getData(Endpoint::class);
        $connection = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        $connection->set_charset('utf8mb4');
        $connection->query('CREATE TABLE items (id INT PRIMARY KEY, price DECIMAL(5, 2), ratio FLOAT)');
        try {
            $ztd = ZtdMysqli::fromMysqli($connection);
            $native = [
                $connection->query('INSERT INTO items VALUES (1, 1.50, 0.1)'),
                $connection->query('UPDATE items SET price = 2.50 WHERE id = 1'),
                $connection->query('DELETE FROM items WHERE id = 2'),
            ];
            $nativeRead = $connection->query('SELECT id, price, ratio FROM items');
            $simulated = [
                $ztd->query('INSERT INTO items VALUES (1, 1.50, 0.1)'),
                $ztd->query('UPDATE items SET price = 2.50 WHERE id = 1'),
                $ztd->query('DELETE FROM items WHERE id = 2'),
            ];
            $simulatedRead = $ztd->query('SELECT id, price, ratio FROM items');
            self::assertSame([true, true, true], $native);
            self::assertInstanceOf(mysqli_result::class, $nativeRead);
            self::assertInstanceOf(mysqli_result::class, $simulatedRead);
            self::assertSame([['id' => '1', 'price' => '2.50', 'ratio' => '0.1']], $nativeRead->fetch_all(MYSQLI_ASSOC));
            self::assertSame([['id' => '1', 'price' => '2.50', 'ratio' => '0.1']], $simulatedRead->fetch_all(MYSQLI_ASSOC));
            self::assertSame($native, $simulated);
        } finally {
            $connection->query('DROP TABLE items');
            $connection->close();
        }
    }

    public function testQueryRunsStatementsThePreparedProtocolRefuses(): void
    {
        $container = Testcontainers::run(MySqlRelease::fromEnvironment());
        $endpoint = $container->getData(Endpoint::class);
        $connection = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        try {
            $connection->set_charset('utf8mb4');
            $ztd = ZtdMysqli::fromMysqli($connection);
            $native = $connection->query('SHOW WARNINGS');
            $simulated = $ztd->query('SHOW WARNINGS');
            self::assertInstanceOf(mysqli_result::class, $native);
            self::assertInstanceOf(mysqli_result::class, $simulated);
            self::assertSame($native->fetch_all(MYSQLI_ASSOC), $simulated->fetch_all(MYSQLI_ASSOC));
        } finally {
            $connection->close();
        }
    }

    public function testReal_queryLeavesASimulatedReadForStore_resultAndUse_result(): void
    {
        $container = Testcontainers::run(MySqlRelease::fromEnvironment());
        $endpoint = $container->getData(Endpoint::class);
        $connection = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        $fixture = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        $connection->set_charset('utf8mb4');
        $fixture->query('CREATE TABLE items (id INT PRIMARY KEY, price DECIMAL(5, 2), ratio FLOAT)');
        try {
            $ztd = ZtdMysqli::fromMysqli($connection);
            self::assertTrue($ztd->query('INSERT INTO items (id) VALUES (1), (2)'));
            self::assertTrue($ztd->real_query('SELECT id FROM items ORDER BY id'));
            $stored = $ztd->store_result();
            self::assertInstanceOf(mysqli_result::class, $stored);
            self::assertSame([['id' => '1'], ['id' => '2']], $stored->fetch_all(MYSQLI_ASSOC));
            self::assertTrue($ztd->real_query('SELECT id FROM items ORDER BY id'));
            $used = $ztd->use_result();
            self::assertInstanceOf(mysqli_result::class, $used);
            self::assertSame([['id' => '1'], ['id' => '2']], $used->fetch_all(MYSQLI_ASSOC));
        } finally {
            $connection->close();
            $fixture->query('DROP TABLE items');
            $fixture->close();
        }
    }

    public function testReal_queryLeavesNoResultAfterASimulatedWrite(): void
    {
        $container = Testcontainers::run(MySqlRelease::fromEnvironment());
        $endpoint = $container->getData(Endpoint::class);
        $connection = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        $connection->set_charset('utf8mb4');
        $connection->query('CREATE TABLE items (id INT PRIMARY KEY, price DECIMAL(5, 2), ratio FLOAT)');
        try {
            $ztd = ZtdMysqli::fromMysqli($connection);
            self::assertTrue($connection->real_query('INSERT INTO items (id) VALUES (1)'));
            $native = $connection->store_result();
            self::assertTrue($ztd->real_query('INSERT INTO items (id) VALUES (2)'));
            self::assertSame($native, $ztd->store_result());
            self::assertFalse($native);
            self::assertSame(1, $ztd->lastAffectedRows());
        } finally {
            $connection->query('DROP TABLE items');
            $connection->close();
        }
    }

    public function testPollAnswersTheProxyWhoseAsynchronousQueryIsReady(): void
    {
        $container = Testcontainers::run(MySqlRelease::fromEnvironment());
        $endpoint = $container->getData(Endpoint::class);
        $connection = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        $fixture = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        $connection->set_charset('utf8mb4');
        $fixture->query('CREATE TABLE items (id INT PRIMARY KEY, price DECIMAL(5, 2), ratio FLOAT)');
        try {
            $ztd = ZtdMysqli::fromMysqli($connection);
            self::assertTrue($ztd->query('INSERT INTO items (id) VALUES (1)'));
            self::assertTrue($ztd->query('SELECT id FROM items', MYSQLI_ASYNC));
            $read = [$ztd];
            $error = [$ztd];
            $reject = [];
            self::assertSame(1, ZtdMysqli::poll($read, $error, $reject, 5));
            self::assertSame([$ztd], $read);
            self::assertSame([], $error);
            self::assertSame([], $reject);
            $result = $ztd->reap_async_query();
            self::assertInstanceOf(mysqli_result::class, $result);
            self::assertSame([['id' => '1']], $result->fetch_all(MYSQLI_ASSOC));
        } finally {
            $connection->close();
            $fixture->query('DROP TABLE items');
            $fixture->close();
        }
    }

    public function testReap_async_queryAppliesAnAsynchronousSimulatedWrite(): void
    {
        $container = Testcontainers::run(MySqlRelease::fromEnvironment());
        $endpoint = $container->getData(Endpoint::class);
        $connection = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        $fixture = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        $connection->set_charset('utf8mb4');
        $fixture->query('CREATE TABLE items (id INT PRIMARY KEY, price DECIMAL(5, 2), ratio FLOAT)');
        try {
            $ztd = ZtdMysqli::fromMysqli($connection);
            self::assertTrue($ztd->query('INSERT INTO items (id) VALUES (1), (2)', MYSQLI_ASYNC));
            $read = [$ztd];
            $error = [];
            $reject = [];
            self::assertSame(1, ZtdMysqli::poll($read, $error, $reject, 5));
            self::assertTrue($ztd->reap_async_query());
            self::assertSame(2, $ztd->lastAffectedRows());
            $result = $ztd->query('SELECT COUNT(*) AS c FROM items');
            self::assertInstanceOf(mysqli_result::class, $result);
            self::assertSame([['c' => '2']], $result->fetch_all(MYSQLI_ASSOC));
            $physical = $connection->query('SELECT COUNT(*) AS c FROM items');
            self::assertInstanceOf(mysqli_result::class, $physical);
            self::assertSame([['c' => '0']], $physical->fetch_all(MYSQLI_ASSOC));
        } finally {
            $connection->close();
            $fixture->query('DROP TABLE items');
            $fixture->close();
        }
    }

    public function testExecute_queryAnswersTrueForAWriteAsNativeDoes(): void
    {
        $container = Testcontainers::run(MySqlRelease::fromEnvironment());
        $endpoint = $container->getData(Endpoint::class);
        $connection = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        $connection->set_charset('utf8mb4');
        $connection->query('CREATE TABLE items (id INT PRIMARY KEY)');
        try {
            $connection->query('CREATE TABLE native_items (id INT PRIMARY KEY)');
            $ztd = ZtdMysqli::fromMysqli($connection);
            $statement = $connection->prepare('INSERT INTO native_items VALUES (?)');
            self::assertInstanceOf(mysqli_stmt::class, $statement);
            self::assertTrue($statement->execute([1]));
            self::assertFalse($statement->get_result());
            self::assertTrue($ztd->execute_query('INSERT INTO items VALUES (?)', [1]));
            self::assertSame(1, $ztd->lastAffectedRows());
        } finally {
            $connection->query('DROP TABLE IF EXISTS native_items');
            $connection->query('DROP TABLE items');
            $connection->close();
        }
    }

    public function testQueryAndPreparedWritesReachTheSameSessionRows(): void
    {
        $container = Testcontainers::run(MySqlRelease::fromEnvironment());
        $endpoint = $container->getData(Endpoint::class);
        $connection = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        $connection->set_charset('utf8mb4');
        $connection->query('CREATE TABLE items (id INT PRIMARY KEY, name VARCHAR(10))');
        try {
            $ztd = ZtdMysqli::fromMysqli($connection);
            self::assertTrue($ztd->query("INSERT INTO items VALUES (1, 'original'), (2, 'other')"));
            self::assertTrue($ztd->execute_query("REPLACE INTO items VALUES (1, 'replaced')"));
            self::assertTrue($ztd->query("UPDATE items SET name = 'changed' WHERE id = 2"));
            self::assertTrue($ztd->execute_query('DELETE FROM items WHERE id = ?', [2]));
            $result = $ztd->query('SELECT id, name FROM items ORDER BY id');
            self::assertInstanceOf(mysqli_result::class, $result);
            self::assertSame([['id' => '1', 'name' => 'replaced']], $result->fetch_all(MYSQLI_ASSOC));
        } finally {
            $connection->query('DROP TABLE items');
            $connection->close();
        }
    }

    public function testExecute_queryBindsParametersInBothModes(): void
    {
        $container = Testcontainers::run(MySqlRelease::fromEnvironment());
        $endpoint = $container->getData(Endpoint::class);
        $connection = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        try {
            $connection->set_charset('utf8mb4');
            $ztd = ZtdMysqli::fromMysqli($connection);
            $result = $ztd->execute_query('SELECT ? AS value', ['enabled']);
            self::assertInstanceOf(mysqli_result::class, $result);
            self::assertSame([['value' => 'enabled']], $result->fetch_all(MYSQLI_ASSOC));
            $ztd->disableZtd();
            $result = $ztd->execute_query('SELECT ? AS value', ['disabled']);
            self::assertInstanceOf(mysqli_result::class, $result);
            self::assertSame([['value' => 'disabled']], $result->fetch_all(MYSQLI_ASSOC));
        } finally {
            $connection->close();
        }
    }

    public function testLastAffectedRowsUsesTheNativeCountWhenDisabled(): void
    {
        $container = Testcontainers::run(MySqlRelease::fromEnvironment());
        $endpoint = $container->getData(Endpoint::class);
        $connection = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        try {
            $connection->set_charset('utf8mb4');
            $ztd = ZtdMysqli::fromMysqli($connection);
            $ztd->disableZtd();
            $ztd->query('CREATE TEMPORARY TABLE counts (id INT)');
            self::assertTrue($ztd->query('INSERT INTO counts VALUES (1), (2)'));
            self::assertSame(2, $ztd->lastAffectedRows());
        } finally {
            $connection->close();
        }
    }

    public function testLastInsertIdAnswersTheKeyTheLastSimulatedInsertGenerated(): void
    {
        $connection = \Tests\Fake\MysqliServer::connect();
        try {
            $ztd = ZtdMysqli::fromMysqli($connection);
            self::assertSame(0, $ztd->lastInsertId());
            $ztd->query('CREATE TABLE generated (id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(5))');
            $ztd->query("INSERT INTO generated (name) VALUES ('a'), ('b')");

            self::assertSame(1, $ztd->lastInsertId());
        } finally {
            $connection->close();
        }
    }

    public function testBegin_transactionCreatesAShadowRollbackScope(): void
    {
        $container = Testcontainers::run(MySqlRelease::fromEnvironment());
        $endpoint = $container->getData(Endpoint::class);
        $connection = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        try {
            $connection->set_charset('utf8mb4');
            $store = new ShadowStore();
            $rewriter = self::createStub(SqlRewriter::class);
            $rewriter->method('transactionStatement')->willReturnCallback((new MySqlTransactionStatementParser())->parse(...));
            $platform = \Tests\Fake\QueryExecutorBuilder::platform($rewriter, $store);
            $ztd = ZtdMysqli::fromMysqli($connection, null, $platform);
            $store->set('items', [['id' => 1]]);
            self::assertTrue($ztd->begin_transaction(MYSQLI_TRANS_START_READ_WRITE, 'scope'));
            $store->insert('items', [['id' => 2]]);
            self::assertTrue($ztd->rollback());
            self::assertSame([['id' => 1]], $store->get('items'));
        } finally {
            $connection->close();
        }
    }

    public function testCommitAndRollbackEndNativeTransactionsByDefault(): void
    {
        $container = Testcontainers::run(MySqlRelease::fromEnvironment());
        $endpoint = $container->getData(Endpoint::class);
        $connection = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        try {
            $connection->set_charset('utf8mb4');
            $ztd = ZtdMysqli::fromMysqli($connection);
            self::assertTrue($ztd->begin_transaction());
            self::assertTrue($ztd->commit());
            self::assertTrue($connection->query('SET TRANSACTION ISOLATION LEVEL READ COMMITTED'));
            self::assertTrue($ztd->begin_transaction());
            self::assertTrue($ztd->rollback());
            self::assertTrue($connection->query('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ'));
        } finally {
            $connection->close();
        }
    }

    public function testCommitRetainsTheShadowRows(): void
    {
        $container = Testcontainers::run(MySqlRelease::fromEnvironment());
        $endpoint = $container->getData(Endpoint::class);
        $connection = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        try {
            $connection->set_charset('utf8mb4');
            $store = new ShadowStore();
            $rewriter = self::createStub(SqlRewriter::class);
            $rewriter->method('transactionStatement')->willReturnCallback((new MySqlTransactionStatementParser())->parse(...));
            $platform = \Tests\Fake\QueryExecutorBuilder::platform($rewriter, $store);
            $ztd = ZtdMysqli::fromMysqli($connection, null, $platform);
            $store->set('items', [['id' => 1]]);
            $ztd->begin_transaction();
            $store->insert('items', [['id' => 2]]);
            self::assertTrue($ztd->commit(0, 'commit_scope'));
            $ztd->rollback();
            self::assertSame([['id' => 1], ['id' => 2]], $store->get('items'));
        } finally {
            $connection->close();
        }
    }

    public function testRollbackRestoresTheShadowSnapshot(): void
    {
        $container = Testcontainers::run(MySqlRelease::fromEnvironment());
        $endpoint = $container->getData(Endpoint::class);
        $connection = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        try {
            $connection->set_charset('utf8mb4');
            $store = new ShadowStore();
            $rewriter = self::createStub(SqlRewriter::class);
            $rewriter->method('transactionStatement')->willReturnCallback((new MySqlTransactionStatementParser())->parse(...));
            $platform = \Tests\Fake\QueryExecutorBuilder::platform($rewriter, $store);
            $ztd = ZtdMysqli::fromMysqli($connection, null, $platform);
            $store->set('items', [['id' => 1]]);
            $ztd->begin_transaction();
            $store->insert('items', [['id' => 2]]);
            self::assertTrue($ztd->rollback(0, 'rollback_scope'));
            self::assertSame([['id' => 1]], $store->get('items'));
        } finally {
            $connection->close();
        }
    }

    public function testAutocommitCommitsOrRollsBackTheShadowScope(): void
    {
        $container = Testcontainers::run(MySqlRelease::fromEnvironment());
        $endpoint = $container->getData(Endpoint::class);
        $connection = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        try {
            $connection->set_charset('utf8mb4');
            $store = new ShadowStore();
            $rewriter = self::createStub(SqlRewriter::class);
            $rewriter->method('transactionStatement')->willReturnCallback((new MySqlTransactionStatementParser())->parse(...));
            $platform = \Tests\Fake\QueryExecutorBuilder::platform($rewriter, $store);
            $ztd = ZtdMysqli::fromMysqli($connection, null, $platform);
            $store->set('items', [['id' => 1]]);
            self::assertTrue($ztd->autocommit(false));
            $store->insert('items', [['id' => 2]]);
            $ztd->rollback();
            self::assertSame([['id' => 1]], $store->get('items'));
            self::assertTrue($ztd->autocommit(false));
            $store->insert('items', [['id' => 3]]);
            self::assertTrue($ztd->autocommit(true));
            $ztd->rollback();
            self::assertSame([['id' => 1], ['id' => 3]], $store->get('items'));
        } finally {
            $connection->close();
        }
    }

    public function testReal_queryAppliesTransactionStatements(): void
    {
        $container = Testcontainers::run(MySqlRelease::fromEnvironment());
        $endpoint = $container->getData(Endpoint::class);
        $connection = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        try {
            $connection->set_charset('utf8mb4');
            $store = new ShadowStore();
            $rewriter = self::createStub(SqlRewriter::class);
            $rewriter->method('transactionStatement')->willReturnCallback((new MySqlTransactionStatementParser())->parse(...));
            $platform = \Tests\Fake\QueryExecutorBuilder::platform($rewriter, $store);
            $ztd = ZtdMysqli::fromMysqli($connection, null, $platform);
            $store->set('items', [['id' => 1]]);
            self::assertTrue($ztd->real_query('BEGIN'));
            $store->insert('items', [['id' => 2]]);
            self::assertTrue($ztd->real_query('ROLLBACK'));
            self::assertSame([['id' => 1]], $store->get('items'));
        } finally {
            $connection->close();
        }
    }

    public function testSavepointPreservesItsShadowSnapshot(): void
    {
        $container = Testcontainers::run(MySqlRelease::fromEnvironment());
        $endpoint = $container->getData(Endpoint::class);
        $connection = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        try {
            $connection->set_charset('utf8mb4');
            $store = new ShadowStore();
            $rewriter = self::createStub(SqlRewriter::class);
            $rewriter->method('transactionStatement')->willReturnCallback((new MySqlTransactionStatementParser())->parse(...));
            $platform = \Tests\Fake\QueryExecutorBuilder::platform($rewriter, $store);
            $ztd = ZtdMysqli::fromMysqli($connection, null, $platform);
            $store->set('items', [['id' => 1]]);
            $ztd->begin_transaction();
            self::assertTrue($ztd->savepoint('scope'));
            $store->insert('items', [['id' => 2]]);
            self::assertTrue($ztd->query('ROLLBACK TO SAVEPOINT scope'));
            self::assertSame([['id' => 1]], $store->get('items'));
        } finally {
            $connection->close();
        }
    }

    public function testRelease_savepointRemovesTheNativeAndShadowSavepoints(): void
    {
        $container = Testcontainers::run(MySqlRelease::fromEnvironment());
        $endpoint = $container->getData(Endpoint::class);
        $connection = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        $connection->set_charset('utf8mb4');
        $store = new ShadowStore();
        $rewriter = self::createStub(SqlRewriter::class);
        $rewriter->method('transactionStatement')->willReturnCallback((new MySqlTransactionStatementParser())->parse(...));
        $executor = \Tests\Fake\QueryExecutorBuilder::create($rewriter, $store, new ResultSelectRunner(), new ZtdConfig(), new MysqliConnection($connection));
        $platform = \Tests\Fake\QueryExecutorBuilder::platform($rewriter, $store);
        $ztd = ZtdMysqli::fromMysqli($connection, null, $platform);
        $store->set('items', [['id' => 1]]);
        $ztd->begin_transaction();
        $ztd->savepoint('scope');
        $store->insert('items', [['id' => 2]]);
        self::assertTrue($ztd->release_savepoint('scope'));
        $executor->session()->applyTransactionStatement(TransactionStatement::rollbackTo('scope'));
        self::assertSame([['id' => 1], ['id' => 2]], $store->get('items'));
        $this->expectException(mysqli_sql_exception::class);
        try {
            $ztd->query('ROLLBACK TO SAVEPOINT scope');
        } finally {
            $connection->close();
        }
    }

    public function testReal_queryExecutesTheNativeQueryWhenDisabled(): void
    {
        $container = Testcontainers::run(MySqlRelease::fromEnvironment());
        $endpoint = $container->getData(Endpoint::class);
        $connection = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        try {
            $connection->set_charset('utf8mb4');
            $ztd = ZtdMysqli::fromMysqli($connection);
            $ztd->disableZtd();
            self::assertTrue($ztd->real_query('SELECT 7 AS id'));
            $result = $connection->store_result();
            self::assertInstanceOf(mysqli_result::class, $result);
            self::assertSame([['id' => '7']], $result->fetch_all(MYSQLI_ASSOC));
        } finally {
            $connection->close();
        }
    }

    public function testMulti_queryExposesEachNativeResult(): void
    {
        $container = Testcontainers::run(MySqlRelease::fromEnvironment());
        $endpoint = $container->getData(Endpoint::class);
        $connection = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        try {
            $connection->set_charset('utf8mb4');
            $ztd = ZtdMysqli::fromMysqli($connection);
            self::assertTrue($ztd->multi_query('SELECT 1 AS id; SELECT 2 AS id'));
            $first = $ztd->store_result();
            self::assertInstanceOf(mysqli_result::class, $first);
            self::assertSame([['id' => '1']], $first->fetch_all(MYSQLI_ASSOC));
            self::assertTrue($ztd->more_results());
            self::assertTrue($ztd->next_result());
            $second = $ztd->store_result();
            self::assertInstanceOf(mysqli_result::class, $second);
            self::assertSame([['id' => '2']], $second->fetch_all(MYSQLI_ASSOC));
        } finally {
            $connection->close();
        }
    }

    public function testMore_resultsObservesPendingNativeStatements(): void
    {
        $container = Testcontainers::run(MySqlRelease::fromEnvironment());
        $endpoint = $container->getData(Endpoint::class);
        $connection = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        try {
            $connection->set_charset('utf8mb4');
            $ztd = ZtdMysqli::fromMysqli($connection);
            $connection->multi_query('SELECT 1; SELECT 2');
            $first = $connection->store_result();
            self::assertInstanceOf(mysqli_result::class, $first);
            $first->free();
            self::assertTrue($ztd->more_results());
            $connection->next_result();
            $second = $connection->store_result();
            self::assertInstanceOf(mysqli_result::class, $second);
            $second->free();
            self::assertFalse($ztd->more_results());
        } finally {
            $connection->close();
        }
    }

    public function testNext_resultAdvancesTheNativeResultSequence(): void
    {
        $container = Testcontainers::run(MySqlRelease::fromEnvironment());
        $endpoint = $container->getData(Endpoint::class);
        $connection = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        try {
            $connection->set_charset('utf8mb4');
            $ztd = ZtdMysqli::fromMysqli($connection);
            $connection->multi_query('SELECT 1; SELECT 2');
            $first = $connection->store_result();
            self::assertInstanceOf(mysqli_result::class, $first);
            $first->free();
            self::assertTrue($ztd->next_result());
            $second = $connection->store_result();
            self::assertInstanceOf(mysqli_result::class, $second);
            $second->free();
            self::assertFalse($ztd->next_result());
        } finally {
            $connection->close();
        }
    }

    public function testSelect_dbChangesTheNativeDatabase(): void
    {
        $container = Testcontainers::run(MySqlRelease::fromEnvironment());
        $endpoint = $container->getData(Endpoint::class);
        $connection = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        try {
            $connection->set_charset('utf8mb4');
            $ztd = ZtdMysqli::fromMysqli($connection);
            self::assertTrue($ztd->select_db('information_schema'));
            $result = $connection->query('SELECT DATABASE() AS name');
            self::assertInstanceOf(mysqli_result::class, $result);
            self::assertSame([['name' => 'information_schema']], $result->fetch_all(MYSQLI_ASSOC));
        } finally {
            $connection->close();
        }
    }

    public function testSet_charsetChangesTheNativeEncoding(): void
    {
        $container = Testcontainers::run(MySqlRelease::fromEnvironment());
        $endpoint = $container->getData(Endpoint::class);
        $connection = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        try {
            $connection->set_charset('utf8mb4');
            $ztd = ZtdMysqli::fromMysqli($connection);
            self::assertTrue($ztd->set_charset('latin1'));
            self::assertSame('latin1', $connection->character_set_name());
        } finally {
            $connection->close();
        }
    }

    public function testCharacter_set_nameReadsTheNativeEncoding(): void
    {
        $container = Testcontainers::run(MySqlRelease::fromEnvironment());
        $endpoint = $container->getData(Endpoint::class);
        $connection = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        try {
            $connection->set_charset('utf8mb4');
            $ztd = ZtdMysqli::fromMysqli($connection);
            $connection->set_charset('latin1');
            self::assertSame('latin1', $ztd->character_set_name());
        } finally {
            $connection->close();
        }
    }

    public function testReal_escape_stringEscapesWithTheNativeConnection(): void
    {
        $container = Testcontainers::run(MySqlRelease::fromEnvironment());
        $endpoint = $container->getData(Endpoint::class);
        $connection = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        try {
            $connection->set_charset('utf8mb4');
            $ztd = ZtdMysqli::fromMysqli($connection);
            self::assertSame("O\\'Reilly", $ztd->real_escape_string("O'Reilly"));
        } finally {
            $connection->close();
        }
    }

    public function testEscape_stringRetainsTheNativeAliasBehavior(): void
    {
        $container = Testcontainers::run(MySqlRelease::fromEnvironment());
        $endpoint = $container->getData(Endpoint::class);
        $connection = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        try {
            $connection->set_charset('utf8mb4');
            $ztd = ZtdMysqli::fromMysqli($connection);
            self::assertSame("O\\'Reilly", $ztd->escape_string("O'Reilly"));
        } finally {
            $connection->close();
        }
    }

    public function testChange_userChangesTheSelectedDatabase(): void
    {
        $container = Testcontainers::run(MySqlRelease::fromEnvironment());
        $endpoint = $container->getData(Endpoint::class);
        $connection = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        try {
            $connection->set_charset('utf8mb4');
            $ztd = ZtdMysqli::fromMysqli($connection);
            self::assertTrue($ztd->change_user('root', 'root', 'information_schema'));
            $result = $connection->query('SELECT DATABASE() AS name');
            self::assertInstanceOf(mysqli_result::class, $result);
            self::assertSame([['name' => 'information_schema']], $result->fetch_all(MYSQLI_ASSOC));
        } finally {
            $connection->close();
        }
    }

    public function testGet_charsetReturnsTheNativeCharacterSet(): void
    {
        $container = Testcontainers::run(MySqlRelease::fromEnvironment());
        $endpoint = $container->getData(Endpoint::class);
        $connection = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        try {
            $connection->set_charset('utf8mb4');
            $ztd = ZtdMysqli::fromMysqli($connection);
            $connection->set_charset('latin1');
            $charset = $ztd->get_charset();
            self::assertNotNull($charset);
            self::assertSame('latin1', get_object_vars($charset)['charset']);
        } finally {
            $connection->close();
        }
    }

    public function testGet_server_infoReturnsTheNativeServerVersion(): void
    {
        $container = Testcontainers::run(MySqlRelease::fromEnvironment());
        $endpoint = $container->getData(Endpoint::class);
        $connection = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        try {
            $connection->set_charset('utf8mb4');
            $ztd = ZtdMysqli::fromMysqli($connection);
            self::assertSame($connection->server_info, $ztd->get_server_info());
        } finally {
            $connection->close();
        }
    }

    public function testGet_connection_statsReturnsNativeMeasurements(): void
    {
        $container = Testcontainers::run(MySqlRelease::fromEnvironment());
        $endpoint = $container->getData(Endpoint::class);
        $connection = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        try {
            $connection->set_charset('utf8mb4');
            $ztd = ZtdMysqli::fromMysqli($connection);
            $stats = $ztd->get_connection_stats();
            self::assertArrayHasKey('bytes_sent', $stats);
            self::assertGreaterThan(0, $stats['bytes_sent']);
        } finally {
            $connection->close();
        }
    }

    public function testGet_warningsReturnsTheNativeWarning(): void
    {
        $container = Testcontainers::run(MySqlRelease::fromEnvironment());
        $endpoint = $container->getData(Endpoint::class);
        $connection = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        try {
            $connection->set_charset('utf8mb4');
            $ztd = ZtdMysqli::fromMysqli($connection);
            $connection->query("SELECT CAST('invalid' AS UNSIGNED)");
            $warning = $ztd->get_warnings();
            self::assertInstanceOf(mysqli_warning::class, $warning);
            self::assertSame(1292, $warning->errno);
        } finally {
            $connection->close();
        }
    }

    public function testDump_debug_infoRequestsServerDiagnostics(): void
    {
        $container = Testcontainers::run(MySqlRelease::fromEnvironment());
        $endpoint = $container->getData(Endpoint::class);
        $connection = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        try {
            $connection->set_charset('utf8mb4');
            $ztd = ZtdMysqli::fromMysqli($connection);
            self::assertTrue($ztd->dump_debug_info());
        } finally {
            $connection->close();
        }
    }

    public function testDebugAcceptsNativeTraceOptions(): void
    {
        $container = Testcontainers::run(MySqlRelease::fromEnvironment());
        $endpoint = $container->getData(Endpoint::class);
        $connection = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        try {
            $connection->set_charset('utf8mb4');
            $ztd = ZtdMysqli::fromMysqli($connection);
            self::assertTrue($ztd->debug(''));
        } finally {
            $connection->close();
        }
    }

    public function testOptionsConfiguresTheNativeConnection(): void
    {
        $container = Testcontainers::run(MySqlRelease::fromEnvironment());
        $endpoint = $container->getData(Endpoint::class);
        $connection = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        try {
            $connection->set_charset('utf8mb4');
            $ztd = ZtdMysqli::fromMysqli($connection);
            self::assertTrue($ztd->options(MYSQLI_OPT_CONNECT_TIMEOUT, 5));
        } finally {
            $connection->close();
        }
    }

    public function testSet_optPreservesTheNativeOptionsAlias(): void
    {
        $container = Testcontainers::run(MySqlRelease::fromEnvironment());
        $endpoint = $container->getData(Endpoint::class);
        $connection = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        try {
            $connection->set_charset('utf8mb4');
            $ztd = ZtdMysqli::fromMysqli($connection);
            self::assertTrue($ztd->set_opt(MYSQLI_OPT_CONNECT_TIMEOUT, 5));
        } finally {
            $connection->close();
        }
    }

    public function testStatReturnsNativeServerStatus(): void
    {
        $container = Testcontainers::run(MySqlRelease::fromEnvironment());
        $endpoint = $container->getData(Endpoint::class);
        $connection = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        try {
            $connection->set_charset('utf8mb4');
            $ztd = ZtdMysqli::fromMysqli($connection);
            $status = $ztd->stat();
            self::assertIsString($status);
            self::assertStringContainsString('Uptime:', $status);
        } finally {
            $connection->close();
        }
    }

    public function testStmt_initPreparesStatementsAgainstTheSession(): void
    {
        $container = Testcontainers::run(MySqlRelease::fromEnvironment());
        $endpoint = $container->getData(Endpoint::class);
        $connection = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        $connection->set_charset('utf8mb4');
        $connection->query('CREATE TABLE items (id INT PRIMARY KEY, name VARCHAR(10))');
        try {
            $ztd = ZtdMysqli::fromMysqli($connection);
            self::assertTrue($ztd->query("INSERT INTO items VALUES (1, 'a')"));
            $statement = $ztd->stmt_init();
            self::assertInstanceOf(ZtdMysqliStatement::class, $statement);
            self::assertTrue($statement->prepare('SELECT name FROM items WHERE id = ?'));
            $id = 1;
            self::assertTrue($statement->bind_param('i', $id));
            self::assertTrue($statement->execute());
            $result = $statement->get_result();
            self::assertInstanceOf(mysqli_result::class, $result);
            self::assertSame([['name' => 'a']], $result->fetch_all(MYSQLI_ASSOC));
        } finally {
            $connection->query('DROP TABLE items');
            $connection->close();
        }
    }

    public function testMulti_queryRunsEachStatementAgainstTheSession(): void
    {
        $container = Testcontainers::run(MySqlRelease::fromEnvironment());
        $endpoint = $container->getData(Endpoint::class);
        $connection = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        $connection->set_charset('utf8mb4');
        $connection->query('CREATE TABLE items (id INT PRIMARY KEY, name VARCHAR(10))');
        try {
            $ztd = ZtdMysqli::fromMysqli($connection);
            $sets = [];
            self::assertTrue($ztd->multi_query("INSERT INTO items VALUES (1, 'a'); UPDATE items SET name = 'b' WHERE id = 1; SELECT id, name FROM items"));
            $sets[] = $ztd->store_result();
            self::assertTrue($ztd->more_results());
            self::assertTrue($ztd->next_result());
            $sets[] = $ztd->store_result();
            self::assertTrue($ztd->more_results());
            self::assertTrue($ztd->next_result());
            $read = $ztd->store_result();
            self::assertFalse($ztd->more_results());
            self::assertFalse($ztd->next_result());
            self::assertSame([false, false], $sets);
            self::assertInstanceOf(mysqli_result::class, $read);
            self::assertSame([['id' => '1', 'name' => 'b']], $read->fetch_all(MYSQLI_ASSOC));
            $physical = $connection->query('SELECT COUNT(*) AS c FROM items');
            self::assertInstanceOf(mysqli_result::class, $physical);
            self::assertSame([['c' => '0']], $physical->fetch_all(MYSQLI_ASSOC));
        } finally {
            $connection->query('DROP TABLE items');
            $connection->close();
        }
    }

    public function testReal_connectConnectsAZtdMysqliCreatedWithoutConnectionArguments(): void
    {
        $container = Testcontainers::run(MySqlRelease::fromEnvironment());
        $endpoint = $container->getData(Endpoint::class);
        $native = new mysqli();
        $ztd = new ZtdMysqli();
        self::assertSame($native->options(MYSQLI_OPT_INT_AND_FLOAT_NATIVE, 1), $ztd->options(MYSQLI_OPT_INT_AND_FLOAT_NATIVE, 1));
        self::assertTrue($ztd->real_connect($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port));
        try {
            self::assertTrue($ztd->query('CREATE TABLE items (id INT PRIMARY KEY)'));
            self::assertTrue($ztd->query('INSERT INTO items VALUES (7)'));
            $result = $ztd->query('SELECT id FROM items');
            self::assertInstanceOf(mysqli_result::class, $result);
            self::assertSame([['id' => 7]], $result->fetch_all(MYSQLI_ASSOC));
        } finally {
            $ztd->close();
        }
    }

    public function testStmt_initCreatesAUsableNativeStatement(): void
    {
        $container = Testcontainers::run(MySqlRelease::fromEnvironment());
        $endpoint = $container->getData(Endpoint::class);
        $connection = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        try {
            $connection->set_charset('utf8mb4');
            $ztd = ZtdMysqli::fromMysqli($connection);
            $statement = $ztd->stmt_init();
            self::assertTrue($statement->prepare('SELECT 7 AS id'));
            self::assertTrue($statement->execute());
            $result = $statement->get_result();
            self::assertInstanceOf(mysqli_result::class, $result);
            self::assertSame([['id' => 7]], $result->fetch_all(MYSQLI_ASSOC));
        } finally {
            $connection->close();
        }
    }

    public function testStore_resultReadsTheNativeBufferedResult(): void
    {
        $container = Testcontainers::run(MySqlRelease::fromEnvironment());
        $endpoint = $container->getData(Endpoint::class);
        $connection = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        try {
            $connection->set_charset('utf8mb4');
            $ztd = ZtdMysqli::fromMysqli($connection);
            $connection->real_query('SELECT 7 AS id');
            $result = $ztd->store_result();
            self::assertInstanceOf(mysqli_result::class, $result);
            self::assertSame([['id' => '7']], $result->fetch_all(MYSQLI_ASSOC));
        } finally {
            $connection->close();
        }
    }

    public function testUse_resultReadsTheNativeUnbufferedResult(): void
    {
        $container = Testcontainers::run(MySqlRelease::fromEnvironment());
        $endpoint = $container->getData(Endpoint::class);
        $connection = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        try {
            $connection->set_charset('utf8mb4');
            $ztd = ZtdMysqli::fromMysqli($connection);
            $connection->real_query('SELECT 7 AS id');
            $result = $ztd->use_result();
            self::assertInstanceOf(mysqli_result::class, $result);
            self::assertSame([['id' => '7']], $result->fetch_all(MYSQLI_ASSOC));
        } finally {
            $connection->close();
        }
    }

    public function testThread_safeMatchesTheNativeDriver(): void
    {
        $container = Testcontainers::run(MySqlRelease::fromEnvironment());
        $endpoint = $container->getData(Endpoint::class);
        $connection = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        try {
            $connection->set_charset('utf8mb4');
            $ztd = ZtdMysqli::fromMysqli($connection);
            self::assertSame($connection->thread_safe(), $ztd->thread_safe());
        } finally {
            $connection->close();
        }
    }

    public function testPollUsesAndUpdatesNativeConnectionArrays(): void
    {
        $container = Testcontainers::run(MySqlRelease::fromEnvironment());
        $endpoint = $container->getData(Endpoint::class);
        $connection = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        try {
            $connection->set_charset('utf8mb4');
            $ztd = ZtdMysqli::fromMysqli($connection);
            $connection->query('SELECT 7 AS id', MYSQLI_ASYNC);
            $read = [$connection];
            $error = [];
            $reject = [];
            self::assertSame(1, ZtdMysqli::poll($read, $error, $reject, 5));
            self::assertSame([$connection], $read);
            self::assertSame([], $error);
            self::assertSame([], $reject);
            $result = $connection->reap_async_query();
            self::assertInstanceOf(mysqli_result::class, $result);
            self::assertSame([['id' => '7']], $result->fetch_all(MYSQLI_ASSOC));
        } finally {
            $connection->close();
        }
    }

    public function testReap_async_queryReadsTheCompletedNativeResult(): void
    {
        $container = Testcontainers::run(MySqlRelease::fromEnvironment());
        $endpoint = $container->getData(Endpoint::class);
        $connection = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        try {
            $connection->set_charset('utf8mb4');
            $ztd = ZtdMysqli::fromMysqli($connection);
            $connection->query('SELECT 7 AS id', MYSQLI_ASYNC);
            $read = [$connection];
            $error = [];
            $reject = [];
            self::assertSame(1, mysqli::poll($read, $error, $reject, 5));
            $result = $ztd->reap_async_query();
            self::assertInstanceOf(mysqli_result::class, $result);
            self::assertSame([['id' => '7']], $result->fetch_all(MYSQLI_ASSOC));
        } finally {
            $connection->close();
        }
    }

    public function testCloseReleasesTheNativeConnection(): void
    {
        $container = Testcontainers::run(MySqlRelease::fromEnvironment());
        $endpoint = $container->getData(Endpoint::class);
        $connection = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        $connection->set_charset('utf8mb4');
        $ztd = ZtdMysqli::fromMysqli($connection);
        $thread = $connection->thread_id;
        self::assertTrue($ztd->close());
        $observer = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        $result = $observer->query('SELECT ID FROM information_schema.PROCESSLIST WHERE ID = ' . $thread);
        self::assertInstanceOf(mysqli_result::class, $result);
        self::assertSame([], $result->fetch_all(MYSQLI_ASSOC));
        $observer->close();
    }

    public function testReal_connectConnectsAnInitializedNativeHandle(): void
    {
        $container = Testcontainers::run(MySqlRelease::fromEnvironment());
        $endpoint = $container->getData(Endpoint::class);
        $connection = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        $connection->set_charset('utf8mb4');
        $connection->close();
        $connection = new mysqli();
        $rewriter = self::createStub(SqlRewriter::class);
        $platform = \Tests\Fake\QueryExecutorBuilder::platform($rewriter);
        $ztd = ZtdMysqli::fromMysqli($connection, null, $platform);
        self::assertTrue($ztd->real_connect($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port));
        $ztd->disableZtd();
        $result = $ztd->query('SELECT DATABASE() AS name');
        self::assertInstanceOf(mysqli_result::class, $result);
        self::assertSame([['name' => 'test']], $result->fetch_all(MYSQLI_ASSOC));
        $connection->close();
    }

    public function testPingChecksTheNativeConnection(): void
    {
        $container = Testcontainers::run(MySqlRelease::fromEnvironment());
        $endpoint = $container->getData(Endpoint::class);
        $connection = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        $connection->set_charset('utf8mb4');
        $ztd = ZtdMysqli::fromMysqli($connection);
        set_error_handler(static fn (int $severity, string $message): bool => $severity === E_DEPRECATED && str_contains($message, 'mysqli::ping'));
        try {
            self::assertTrue($ztd->ping());
        } finally {
            restore_error_handler();
            $connection->close();
        }
    }

    public function testGet_client_infoReportsTheClientLibrary(): void
    {
        $container = Testcontainers::run(MySqlRelease::fromEnvironment());
        $endpoint = $container->getData(Endpoint::class);
        $connection = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        $connection->set_charset('utf8mb4');
        $ztd = ZtdMysqli::fromMysqli($connection);
        set_error_handler(static fn (int $severity, string $message): bool => $severity === E_DEPRECATED && str_contains($message, 'mysqli::get_client_info'));
        try {
            self::assertSame(mysqli_get_client_info(), $ztd->get_client_info());
        } finally {
            restore_error_handler();
            $connection->close();
        }
    }

    public function testInitRetainsTheNativeInitializationContract(): void
    {
        $container = Testcontainers::run(MySqlRelease::fromEnvironment());
        $endpoint = $container->getData(Endpoint::class);
        $connection = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        $connection->set_charset('utf8mb4');
        $ztd = ZtdMysqli::fromMysqli($connection);
        set_error_handler(static fn (int $severity, string $message): bool => $severity === E_DEPRECATED && str_contains($message, 'mysqli::init'));
        try {
            self::assertTrue($ztd->init());
        } finally {
            restore_error_handler();
            $connection->close();
        }
    }

    public function testRefreshPreservesTheNativeServerResponse(): void
    {
        $container = Testcontainers::run(MySqlRelease::fromEnvironment());
        $endpoint = $container->getData(Endpoint::class);
        $connection = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        $connection->set_charset('utf8mb4');
        $ztd = ZtdMysqli::fromMysqli($connection);
        set_error_handler(static fn (int $severity, string $message): bool => $severity === E_DEPRECATED && str_contains($message, 'mysqli::refresh'));
        try {
            self::assertSame($connection->refresh(MYSQLI_REFRESH_STATUS), $ztd->refresh(MYSQLI_REFRESH_STATUS));
        } finally {
            restore_error_handler();
            $connection->close();
        }
    }

    public function testSsl_setAcceptsNativeTlsConfiguration(): void
    {
        $container = Testcontainers::run(MySqlRelease::fromEnvironment());
        $endpoint = $container->getData(Endpoint::class);
        $connection = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        $connection->set_charset('utf8mb4');
        $ztd = ZtdMysqli::fromMysqli($connection);
        set_error_handler(static fn (int $severity, string $message): bool => $severity === E_DEPRECATED && str_contains($message, 'mysqli::ssl_set'));
        try {
            self::assertTrue($ztd->ssl_set(null, null, null, null, null));
        } finally {
            restore_error_handler();
            $connection->close();
        }
    }

    public function testConnectUsesTheSuppliedNativeCredentials(): void
    {
        $container = Testcontainers::run(MySqlRelease::fromEnvironment());
        $endpoint = $container->getData(Endpoint::class);
        $connection = new mysqli();
        try {
            $rewriter = self::createStub(SqlRewriter::class);
            $platform = \Tests\Fake\QueryExecutorBuilder::platform($rewriter);
            $ztd = ZtdMysqli::fromMysqli($connection, null, $platform);
            self::assertTrue($ztd->connect($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port));
            $result = $connection->query('SELECT DATABASE() AS name');
            self::assertInstanceOf(mysqli_result::class, $result);
            self::assertSame([['name' => 'test']], $result->fetch_all(MYSQLI_ASSOC));
        } finally {
            $connection->close();
        }
    }

    public function testKillPreservesTheNativeServerResponse(): void
    {
        $container = Testcontainers::run(MySqlRelease::fromEnvironment());
        $endpoint = $container->getData(Endpoint::class);
        $connection = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        $connection->set_charset('utf8mb4');
        $ztd = ZtdMysqli::fromMysqli($connection);
        $nativeTarget = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        $adapterTarget = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        mysqli_report(MYSQLI_REPORT_OFF);
        set_error_handler(static fn (int $severity, string $message): bool => $severity === E_DEPRECATED && str_contains($message, 'mysqli::kill'));
        try {
            $expected = $connection->kill($nativeTarget->thread_id);
            $expectedError = $connection->errno;
            self::assertSame($expected, $ztd->kill($adapterTarget->thread_id));
            self::assertSame($expectedError, $connection->errno);
            self::assertSame($nativeTarget->query('SELECT 1') === false, $adapterTarget->query('SELECT 1') === false);
        } finally {
            restore_error_handler();
            mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
            $nativeTarget->close();
            $adapterTarget->close();
            $connection->close();
        }
    }

    public function testConnectionPropertiesAfterAReadAreTheNativeOnes(): void
    {
        $endpoint = Testcontainers::run(MySqlRelease::fromEnvironment())->getData(Endpoint::class);
        $table = 'items_' . bin2hex(random_bytes(4));
        $ddl = "CREATE TABLE $table (id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(50) NOT NULL)";
        $ztd = new ZtdMysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        $ztd->query($ddl);
        $native = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        $native->query($ddl);
        try {
            $read = static function (mysqli $connection) use ($table): array {
                $connection->query("INSERT INTO $table (name) VALUES ('a'), ('b')");
                $result = $connection->query("SELECT id, name FROM $table ORDER BY id");
                self::assertInstanceOf(mysqli_result::class, $result);
                $properties = MysqliProperties::connection($connection);
                $result->free();

                return $properties;
            };
            self::assertSame($read($native), $read($ztd));
            self::assertSame($native->server_info, $ztd->server_info);
            self::assertSame($native->server_version, $ztd->server_version);
            self::assertSame($native->protocol_version, $ztd->protocol_version);
            self::assertSame($native->host_info, $ztd->host_info);
            self::assertSame($native->client_info, $ztd->client_info);
            self::assertNotSame($native->thread_id, $ztd->thread_id);
        } finally {
            $native->query("DROP TABLE $table");
            $native->close();
            $ztd->close();
        }
    }

    public function testAFailedQueryLeavesTheServerErrorWithReportingOff(): void
    {
        $endpoint = Testcontainers::run(MySqlRelease::fromEnvironment())->getData(Endpoint::class);
        $ztd = new ZtdMysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        $native = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        $missing = 'missing_' . bin2hex(random_bytes(4));
        mysqli_report(MYSQLI_REPORT_OFF);
        try {
            $fail = static function (mysqli $connection) use ($missing): array {
                $connection->query('SELECT 1, 2, 3');

                return [$connection->query("SELECT * FROM $missing"), MysqliProperties::connection($connection)];
            };
            $expected = $fail($native);
            self::assertFalse($expected[0]);
            self::assertSame([1146, "Table '{$endpoint->database}.$missing' doesn't exist", '42S02'], [$expected[1]['errno'], $expected[1]['error'], $expected[1]['sqlstate']]);
            self::assertSame($expected, $fail($ztd));
        } finally {
            mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
            $native->close();
            $ztd->close();
        }
    }

    public function testAFailedPrepareLeavesTheServerErrorWithReportingOff(): void
    {
        $endpoint = Testcontainers::run(MySqlRelease::fromEnvironment())->getData(Endpoint::class);
        $table = 'items_' . bin2hex(random_bytes(4));
        $ddl = "CREATE TABLE $table (id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(50) NOT NULL)";
        $ztd = new ZtdMysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        $ztd->query($ddl);
        $native = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        $native->query($ddl);
        mysqli_report(MYSQLI_REPORT_OFF);
        try {
            $fail = static function (mysqli $connection) use ($table): array {
                $connection->query('SELECT 1, 2, 3');

                return [$connection->prepare("SELECT nope FROM $table"), MysqliProperties::connection($connection)];
            };
            $expected = $fail($native);
            self::assertFalse($expected[0]);
            self::assertSame([1054, "Unknown column 'nope' in 'field list'", '42S22'], [$expected[1]['errno'], $expected[1]['error'], $expected[1]['sqlstate']]);
            self::assertSame($expected, $fail($ztd));
        } finally {
            mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
            $native->query("DROP TABLE $table");
            $native->close();
            $ztd->close();
        }
    }

    public function testMysqli_pollPollsTheZtdMysqliItself(): void
    {
        $endpoint = Testcontainers::run(MySqlRelease::fromEnvironment())->getData(Endpoint::class);
        $ztd = new ZtdMysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        $native = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        try {
            $poll = static function (mysqli $connection): void {
                self::assertTrue($connection->query("SELECT 'ready' AS name", MYSQLI_ASYNC));
                $read = $error = $reject = [$connection];
                self::assertSame(1, mysqli_poll($read, $error, $reject, 5));
                self::assertSame([1, 0, 0], [count($read), count($error), count($reject)]);
                $result = $connection->reap_async_query();
                self::assertInstanceOf(mysqli_result::class, $result);
                self::assertSame([['name' => 'ready']], $result->fetch_all(MYSQLI_ASSOC));
            };
            $poll($native);
            $poll($ztd);
        } finally {
            $native->close();
            $ztd->close();
        }
    }
}
