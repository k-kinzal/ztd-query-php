<?php

declare(strict_types=1);

namespace Tests\Unit;

use Container\Endpoint;
use Container\MySqlRelease;
use mysqli;
use mysqli_result;
use mysqli_stmt;
use mysqli_warning;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Large;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Testcontainers\Testcontainers;
use Tests\Fake\MysqliProperties;
use Tests\Fake\QueryExecutorBuilder;
use ZtdQuery\Adapter\Mysqli\Driver\MysqliResultColumnExtractor;
use ZtdQuery\Adapter\Mysqli\Driver\MysqliResultStatement;
use ZtdQuery\Adapter\Mysqli\Native\MysqliStatementBindingBridge;
use ZtdQuery\Adapter\Mysqli\Session\MysqliResultProcessor;
use ZtdQuery\Adapter\Mysqli\ZtdMysqli;
use ZtdQuery\Adapter\Mysqli\ZtdMysqliException;
use ZtdQuery\Adapter\Mysqli\ZtdMysqliStatement;
use ZtdQuery\Rewrite\QueryKind;
use ZtdQuery\Rewrite\RewritePlan;
use ZtdQuery\Shadow\Mutation\InsertMutation;
use ZtdQuery\Shadow\ShadowStore;

#[CoversClass(ZtdMysqliStatement::class)]
#[CoversClass(\ZtdQuery\Adapter\Mysqli\Session\StatementExecution::class)]
#[Large]
#[UsesClass(MysqliResultProcessor::class)]
#[UsesClass(MysqliStatementBindingBridge::class)]
#[UsesClass(MysqliResultStatement::class)]
#[UsesClass(\ZtdQuery\Adapter\Mysqli\Driver\MysqliBinaryProtocolCoercion::class)]
#[UsesClass(MysqliResultColumnExtractor::class)]
#[UsesClass(ZtdMysqli::class)]
#[UsesClass(ZtdMysqliException::class)]
#[UsesClass(\ZtdQuery\Adapter\Mysqli\Session\ConnectionExecution::class)]
#[UsesClass(\ZtdQuery\Adapter\Mysqli\Session\MultiQueryExecution::class)]
#[UsesClass(\ZtdQuery\Adapter\Mysqli\Driver\MysqliConnection::class)]
final class ZtdMysqliStatementTest extends TestCase
{
    #[DataProvider('providerReadPlans')]
    public function testExecuteHonorsReadAndUnplannedParameters(?QueryKind $kind, bool $withParams): void
    {
        $container = Testcontainers::run(MySqlRelease::fromEnvironment());
        $endpoint = $container->getData(Endpoint::class);
        $connection = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        try {
            $connection->set_charset('utf8mb4');
            $store = new ShadowStore();
            $sql = $withParams ? 'SELECT ? AS value' : 'SELECT 7 AS value';
            $statement = new ZtdMysqliStatement($connection, QueryExecutorBuilder::planning($kind === null ? null : new RewritePlan($sql, $kind), $store));
            self::assertTrue($statement->prepare($sql));
            self::assertTrue($statement->execute($withParams ? [42] : null));
            $result = $statement->get_result();
            self::assertInstanceOf(mysqli_result::class, $result);
            self::assertSame([['value' => $withParams ? '42' : 7]], $result->fetch_all(MYSQLI_ASSOC));
        } finally {
            $connection->close();
        }
    }

    /**
     * @return array<string, array{?QueryKind, bool}>
     */
    public static function providerReadPlans(): array
    {
        return ['unplanned' => [null, false], 'unplanned-params' => [null, true], 'read' => [QueryKind::READ, false], 'read-params' => [QueryKind::READ, true]];
    }

    public function testExecuteDoesNotRunASkippedPlan(): void
    {
        $container = Testcontainers::run(MySqlRelease::fromEnvironment());
        $endpoint = $container->getData(Endpoint::class);
        $connection = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        try {
            $connection->set_charset('utf8mb4');
            $store = new ShadowStore();
            $connection->query('CREATE TEMPORARY TABLE skipped_rows (id INT)');
            $statement = new ZtdMysqliStatement($connection, QueryExecutorBuilder::planning(new RewritePlan('INSERT INTO skipped_rows VALUES (1)', QueryKind::SKIPPED), $store));
            self::assertTrue($statement->prepare('INSERT INTO skipped_rows VALUES (1)'));
            self::assertFalse($statement->execute());
            $rows = $connection->query('SELECT * FROM skipped_rows');
            self::assertInstanceOf(mysqli_result::class, $rows);
            self::assertSame([], $rows->fetch_all(MYSQLI_ASSOC));
        } finally {
            $connection->close();
        }
    }

    public function testExecuteAppliesRowsToTheShadowStore(): void
    {
        $container = Testcontainers::run(MySqlRelease::fromEnvironment());
        $endpoint = $container->getData(Endpoint::class);
        $connection = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        try {
            $connection->set_charset('utf8mb4');
            $store = new ShadowStore();
            $plan = new RewritePlan('SELECT ? AS id', QueryKind::WRITE_SIMULATED, new InsertMutation('items'));
            $statement = new ZtdMysqliStatement($connection, QueryExecutorBuilder::planning($plan, $store));
            self::assertTrue($statement->prepare('SELECT ? AS id'));
            self::assertTrue($statement->execute([42]));
            self::assertSame([['id' => '42']], $store->get('items'));
            self::assertSame(1, $statement->ztdAffectedRows());
            self::assertSame(0, $statement->num_rows());
            self::assertNull($statement->fetch());
        } finally {
            $connection->close();
        }
    }

    public function testGet_resultAnswersFalseAfterASimulatedWriteAsNativeDoesForAWrite(): void
    {
        $container = Testcontainers::run(MySqlRelease::fromEnvironment());
        $endpoint = $container->getData(Endpoint::class);
        $connection = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        try {
            $connection->set_charset('utf8mb4');
            $store = new ShadowStore();
            $statement = new ZtdMysqliStatement($connection, QueryExecutorBuilder::planning(new RewritePlan('SELECT 7 AS id', QueryKind::WRITE_SIMULATED, new InsertMutation('items')), $store));
            self::assertTrue($statement->prepare('SELECT 7 AS id'));
            self::assertTrue($statement->execute());
            self::assertFalse($statement->get_result());
            self::assertSame([['id' => 7]], $store->get('items'));
        } finally {
            $connection->close();
        }
    }

    public function testGet_resultReturnsFalseForAStatementWithoutRows(): void
    {
        $container = Testcontainers::run(MySqlRelease::fromEnvironment());
        $endpoint = $container->getData(Endpoint::class);
        $connection = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        try {
            $connection->set_charset('utf8mb4');
            $store = new ShadowStore();
            $statement = new ZtdMysqliStatement($connection, QueryExecutorBuilder::planning(new RewritePlan('DO 1', QueryKind::WRITE_SIMULATED, new InsertMutation('items')), $store));
            self::assertTrue($statement->prepare('DO 1'));
            self::assertTrue($statement->execute());
            self::assertSame(0, $statement->ztdAffectedRows());
            self::assertSame(0, $statement->num_rows());
            self::assertFalse($statement->get_result());
            self::assertFalse($statement->get_result());
            self::assertNull($statement->fetch());
        } finally {
            $connection->close();
        }
    }

    #[DataProvider('providerFailedPlans')]
    public function testExecuteReturnsFalseForNativeFailures(?QueryKind $kind, bool $withParams): void
    {
        $container = Testcontainers::run(MySqlRelease::fromEnvironment());
        $endpoint = $container->getData(Endpoint::class);
        $connection = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        $connection->set_charset('utf8mb4');
        $store = new ShadowStore();
        $connection->query('CREATE TEMPORARY TABLE duplicate_keys (id INT PRIMARY KEY)');
        $connection->query('INSERT INTO duplicate_keys VALUES (1)');
        $sql = $withParams ? 'INSERT INTO duplicate_keys VALUES (?)' : 'INSERT INTO duplicate_keys VALUES (1)';
        $statement = new ZtdMysqliStatement($connection, QueryExecutorBuilder::planning($kind === null ? null : new RewritePlan($sql, $kind, new InsertMutation('items')), $store));
        self::assertTrue($statement->prepare($sql));
        mysqli_report(MYSQLI_REPORT_OFF);
        try {
            self::assertFalse($statement->execute($withParams ? [1] : null));
            self::assertSame([], $store->get('items'));
        } finally {
            mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
            $connection->close();
        }
    }

    /**
     * @return array<string, array{?QueryKind, bool}>
     */
    public static function providerFailedPlans(): array
    {
        return ['unplanned' => [null, false], 'read' => [QueryKind::READ, true], 'write' => [QueryKind::WRITE_SIMULATED, false], 'write-params' => [QueryKind::WRITE_SIMULATED, true]];
    }

    public function testFetchWritesBoundResultVariables(): void
    {
        $container = Testcontainers::run(MySqlRelease::fromEnvironment());
        $endpoint = $container->getData(Endpoint::class);
        $connection = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        try {
            $connection->set_charset('utf8mb4');
            $store = new ShadowStore();
            $statement = new ZtdMysqliStatement($connection, QueryExecutorBuilder::planning(null, $store));
            self::assertTrue($statement->prepare('SELECT 7 AS id'));
            $id = null;
            self::assertTrue($statement->bind_result($id));
            self::assertTrue($statement->execute());
            self::assertTrue($statement->fetch());
            self::assertSame(7, $id);
            self::assertNull($statement->fetch());
        } finally {
            $connection->close();
        }
    }

    public function testStore_resultBuffersTheNativeRows(): void
    {
        $container = Testcontainers::run(MySqlRelease::fromEnvironment());
        $endpoint = $container->getData(Endpoint::class);
        $connection = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        try {
            $connection->set_charset('utf8mb4');
            $store = new ShadowStore();
            $statement = new ZtdMysqliStatement($connection, QueryExecutorBuilder::planning(null, $store));
            self::assertTrue($statement->prepare('SELECT 1 UNION ALL SELECT 2'));
            self::assertTrue($statement->execute());
            self::assertTrue($statement->store_result());
            self::assertSame(2, $statement->num_rows());
        } finally {
            $connection->close();
        }
    }

    public function testData_seekMovesTheNativeCursor(): void
    {
        $container = Testcontainers::run(MySqlRelease::fromEnvironment());
        $endpoint = $container->getData(Endpoint::class);
        $connection = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        try {
            $connection->set_charset('utf8mb4');
            $store = new ShadowStore();
            $statement = new ZtdMysqliStatement($connection, QueryExecutorBuilder::planning(null, $store));
            self::assertTrue($statement->prepare('SELECT 1 AS id UNION ALL SELECT 2'));
            self::assertTrue($statement->execute());
            self::assertTrue($statement->store_result());
            $id = null;
            $statement->bind_result($id);
            $statement->data_seek(1);
            self::assertTrue($statement->fetch());
            self::assertSame(2, $id);
        } finally {
            $connection->close();
        }
    }

    public function testFree_resultReleasesBufferedRows(): void
    {
        $container = Testcontainers::run(MySqlRelease::fromEnvironment());
        $endpoint = $container->getData(Endpoint::class);
        $connection = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        try {
            $connection->set_charset('utf8mb4');
            $store = new ShadowStore();
            $statement = new ZtdMysqliStatement($connection, QueryExecutorBuilder::planning(null, $store));
            self::assertTrue($statement->prepare('SELECT 1 UNION ALL SELECT 2'));
            $statement->execute();
            $statement->store_result();
            self::assertSame(2, $statement->num_rows());
            $statement->free_result();
            self::assertSame(0, $statement->num_rows());
        } finally {
            $connection->close();
        }
    }

    public function testNum_rowsReturnsTheNativeBufferedCount(): void
    {
        $container = Testcontainers::run(MySqlRelease::fromEnvironment());
        $endpoint = $container->getData(Endpoint::class);
        $connection = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        try {
            $connection->set_charset('utf8mb4');
            $store = new ShadowStore();
            $statement = new ZtdMysqliStatement($connection, QueryExecutorBuilder::planning(null, $store));
            self::assertTrue($statement->prepare('SELECT 1 UNION ALL SELECT 2'));
            mysqli_stmt_execute($statement);
            mysqli_stmt_store_result($statement);
            self::assertSame(2, $statement->num_rows());
        } finally {
            $connection->close();
        }
    }

    public function testZtdAffectedRowsReturnsTheNativeWriteCount(): void
    {
        $container = Testcontainers::run(MySqlRelease::fromEnvironment());
        $endpoint = $container->getData(Endpoint::class);
        $connection = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        try {
            $connection->set_charset('utf8mb4');
            $store = new ShadowStore();
            $statement = new ZtdMysqliStatement($connection, QueryExecutorBuilder::planning(null, $store));
            self::assertTrue($statement->prepare('DO 1'));
            $statement->execute();
            self::assertSame(0, $statement->ztdAffectedRows());
        } finally {
            $connection->close();
        }
    }

    public function testResult_metadataReturnsNativeColumnInformation(): void
    {
        $container = Testcontainers::run(MySqlRelease::fromEnvironment());
        $endpoint = $container->getData(Endpoint::class);
        $connection = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        try {
            $connection->set_charset('utf8mb4');
            $store = new ShadowStore();
            $statement = new ZtdMysqliStatement($connection, QueryExecutorBuilder::planning(null, $store));
            self::assertTrue($statement->prepare("SELECT 7 AS id, 'Alice' AS name"));
            $result = $statement->result_metadata();
            self::assertInstanceOf(mysqli_result::class, $result);
            self::assertSame(['id', 'name'], array_column($result->fetch_fields(), 'name'));
        } finally {
            $connection->close();
        }
    }

    public function testAttr_setUpdatesTheNativeCursorMode(): void
    {
        $container = Testcontainers::run(MySqlRelease::fromEnvironment());
        $endpoint = $container->getData(Endpoint::class);
        $connection = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        try {
            $connection->set_charset('utf8mb4');
            $store = new ShadowStore();
            $statement = new ZtdMysqliStatement($connection, QueryExecutorBuilder::planning(null, $store));
            self::assertTrue($statement->prepare('SELECT 1'));
            self::assertTrue($statement->attr_set(MYSQLI_STMT_ATTR_CURSOR_TYPE, MYSQLI_CURSOR_TYPE_READ_ONLY));
            self::assertSame(MYSQLI_CURSOR_TYPE_READ_ONLY, mysqli_stmt_attr_get($statement, MYSQLI_STMT_ATTR_CURSOR_TYPE));
        } finally {
            $connection->close();
        }
    }

    public function testAttr_getReadsTheConfiguredNativeCursorMode(): void
    {
        $container = Testcontainers::run(MySqlRelease::fromEnvironment());
        $endpoint = $container->getData(Endpoint::class);
        $connection = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        try {
            $connection->set_charset('utf8mb4');
            $store = new ShadowStore();
            $statement = new ZtdMysqliStatement($connection, QueryExecutorBuilder::planning(null, $store));
            self::assertTrue($statement->prepare('SELECT 1'));
            mysqli_stmt_attr_set($statement, MYSQLI_STMT_ATTR_CURSOR_TYPE, MYSQLI_CURSOR_TYPE_READ_ONLY);
            self::assertSame(MYSQLI_CURSOR_TYPE_READ_ONLY, $statement->attr_get(MYSQLI_STMT_ATTR_CURSOR_TYPE));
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
            $store = new ShadowStore();
            $connection->query('CREATE TEMPORARY TABLE warning_values (value TINYINT)');
            $statement = new ZtdMysqliStatement($connection, QueryExecutorBuilder::planning(null, $store));
            self::assertTrue($statement->prepare('INSERT IGNORE INTO warning_values VALUES (1000)'));
            $statement->execute();
            $warning = $statement->get_warnings();
            self::assertInstanceOf(mysqli_warning::class, $warning);
            self::assertSame(1264, $warning->errno);
        } finally {
            $connection->close();
        }
    }

    public function testMore_resultsReturnsFalseAfterASingleResult(): void
    {
        $container = Testcontainers::run(MySqlRelease::fromEnvironment());
        $endpoint = $container->getData(Endpoint::class);
        $connection = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        try {
            $connection->set_charset('utf8mb4');
            $store = new ShadowStore();
            $statement = new ZtdMysqliStatement($connection, QueryExecutorBuilder::planning(null, $store));
            self::assertTrue($statement->prepare('SELECT 1'));
            $statement->execute();
            self::assertFalse($statement->more_results());
        } finally {
            $connection->close();
        }
    }

    public function testNext_resultReturnsFalseWithoutAnotherResult(): void
    {
        $container = Testcontainers::run(MySqlRelease::fromEnvironment());
        $endpoint = $container->getData(Endpoint::class);
        $connection = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        try {
            $connection->set_charset('utf8mb4');
            $store = new ShadowStore();
            $statement = new ZtdMysqliStatement($connection, QueryExecutorBuilder::planning(null, $store));
            self::assertTrue($statement->prepare('SELECT 1'));
            $statement->execute();
            $statement->store_result();
            self::assertFalse($statement->next_result());
        } finally {
            $connection->close();
        }
    }

    public function testPrepareRunsTheStatementTheSessionRewritesItTo(): void
    {
        $container = Testcontainers::run(MySqlRelease::fromEnvironment());
        $endpoint = $container->getData(Endpoint::class);
        $connection = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        try {
            $connection->set_charset('utf8mb4');
            $store = new ShadowStore();
            $statement = new ZtdMysqliStatement($connection, QueryExecutorBuilder::planning(new RewritePlan('SELECT 42 AS value', QueryKind::READ), $store));
            self::assertTrue($statement->prepare('SELECT 1'));
            self::assertSame(0, $statement->param_count);
            self::assertTrue($statement->prepare('SELECT ?'));
            self::assertSame(0, $statement->param_count);
            self::assertTrue($statement->execute());
            $result = $statement->get_result();
            self::assertInstanceOf(mysqli_result::class, $result);
            self::assertSame([['value' => 42]], $result->fetch_all(MYSQLI_ASSOC));
        } finally {
            $connection->close();
        }
    }

    public function testSend_long_dataConcatenatesBinaryChunks(): void
    {
        $container = Testcontainers::run(MySqlRelease::fromEnvironment());
        $endpoint = $container->getData(Endpoint::class);
        $connection = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        try {
            $connection->set_charset('utf8mb4');
            $store = new ShadowStore();
            $statement = new ZtdMysqliStatement($connection, QueryExecutorBuilder::planning(null, $store));
            self::assertTrue($statement->prepare('SELECT ? AS value'));
            $value = null;
            $statement->bind_param('b', $value);
            self::assertTrue($statement->send_long_data(0, 'first'));
            self::assertTrue($statement->send_long_data(0, 'second'));
            self::assertTrue($statement->execute());
            $result = $statement->get_result();
            self::assertInstanceOf(mysqli_result::class, $result);
            self::assertSame([['value' => 'firstsecond']], $result->fetch_all(MYSQLI_ASSOC));
        } finally {
            $connection->close();
        }
    }

    public function testResetClearsTheSimulatedAffectedRowCount(): void
    {
        $container = Testcontainers::run(MySqlRelease::fromEnvironment());
        $endpoint = $container->getData(Endpoint::class);
        $connection = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        try {
            $connection->set_charset('utf8mb4');
            $store = new ShadowStore();
            $store->set('items', [['id' => 7]]);
            $plan = new RewritePlan('SELECT 7 AS id', QueryKind::WRITE_SIMULATED, new InsertMutation('items', ['id'], true));
            $statement = new ZtdMysqliStatement($connection, QueryExecutorBuilder::planning($plan, $store));
            self::assertTrue($statement->prepare('SELECT 7 AS id'));
            self::assertTrue($statement->execute());
            self::assertSame(0, $statement->ztdAffectedRows());
            self::assertTrue($statement->reset());
            self::assertSame((int) $statement->affected_rows, $statement->ztdAffectedRows());
            self::assertNotSame(0, $statement->ztdAffectedRows());
        } finally {
            $connection->close();
        }
    }

    public function testCloseClosesTheStatement(): void
    {
        $container = Testcontainers::run(MySqlRelease::fromEnvironment());
        $endpoint = $container->getData(Endpoint::class);
        $connection = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        try {
            $connection->set_charset('utf8mb4');
            $store = new ShadowStore();
            $statement = new ZtdMysqliStatement($connection, QueryExecutorBuilder::planning(null, $store));
            self::assertTrue($statement->prepare('SELECT 1'));
            self::assertTrue($statement->close());
            $closed = $connection->query("SHOW SESSION STATUS LIKE 'Com_stmt_close'");
            self::assertInstanceOf(mysqli_result::class, $closed);
            self::assertSame('1', $closed->fetch_all(MYSQLI_ASSOC)[0]['Value']);
        } finally {
            $connection->close();
        }
    }

    public function testPrepareRewritesTheStatementForTheSession(): void
    {
        $container = Testcontainers::run(MySqlRelease::fromEnvironment());
        $endpoint = $container->getData(Endpoint::class);
        $connection = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        $connection->set_charset('utf8mb4');
        $connection->query('CREATE TABLE items (id INT PRIMARY KEY)');
        try {
            $executor = (new \ZtdQuery\Adapter\Mysqli\Session\ConnectionExecution($connection))->executor();
            $statement = new ZtdMysqliStatement($connection, $executor);
            self::assertTrue($statement->prepare('INSERT INTO items VALUES (7)'));
            self::assertTrue($statement->execute());
            self::assertSame(1, $statement->ztdAffectedRows());
            self::assertTrue($statement->prepare('SELECT id FROM items'));
            self::assertTrue($statement->execute());
            $result = $statement->get_result();
            self::assertInstanceOf(mysqli_result::class, $result);
            self::assertSame([['id' => 7]], $result->fetch_all(MYSQLI_ASSOC));
        } finally {
            $connection->query('DROP TABLE items');
            $connection->close();
        }
    }

    public function testStatementPropertiesAreThoseOfThePreparedStatement(): void
    {
        $endpoint = Testcontainers::run(MySqlRelease::fromEnvironment())->getData(Endpoint::class);
        $table = 'items_' . bin2hex(random_bytes(4));
        $ddl = "CREATE TABLE $table (id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(50) NOT NULL)";
        $ztd = new ZtdMysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        $ztd->query($ddl);
        $native = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        $native->query($ddl);
        try {
            $select = static function (mysqli $connection) use ($table): array {
                $connection->query("INSERT INTO $table (name) VALUES ('a'), ('b')");
                $statement = $connection->prepare("SELECT id, name FROM $table WHERE id >= ? ORDER BY id");
                self::assertInstanceOf(mysqli_stmt::class, $statement);
                $prepared = MysqliProperties::statement($statement);
                $id = 1;
                $statement->bind_param('i', $id);
                $statement->execute();
                $statement->store_result();
                $stored = MysqliProperties::statement($statement);
                $statement->close();

                return [$prepared, $stored];
            };
            self::assertSame($select($native), $select($ztd));
        } finally {
            $native->query("DROP TABLE $table");
            $native->close();
            $ztd->close();
        }
    }
}
