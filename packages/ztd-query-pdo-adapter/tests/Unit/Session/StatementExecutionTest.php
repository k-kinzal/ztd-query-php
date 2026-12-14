<?php

declare(strict_types=1);

namespace Tests\Unit\Session;

use PDO;
use PDOStatement;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Tests\Fake\ColumnMetas;
use ZtdQuery\Adapter\Pdo\Driver\PdoConnection;
use ZtdQuery\Adapter\Pdo\Session\MySqlColumnMeta;
use ZtdQuery\Adapter\Pdo\Session\PreparedQuery;
use ZtdQuery\Adapter\Pdo\Session\StatementExecution;
use ZtdQuery\Config\ZtdConfig;
use ZtdQuery\Platform\Sqlite\SqlitePdoResultColumnTypeResolver;
use ZtdQuery\Platform\Sqlite\SqlitePlatform;
use ZtdQuery\Rewrite\QueryKind;
use ZtdQuery\Rewrite\RewritePlan;
use ZtdQuery\Schema\ResultColumnOrigin;

#[CoversClass(StatementExecution::class)]
#[UsesClass(\ZtdQuery\Adapter\Pdo\ZtdPdoException::class)]
#[UsesClass(\ZtdQuery\Adapter\Pdo\ZtdPdoStatement::class)]
#[UsesClass(\ZtdQuery\Adapter\Pdo\ZtdPdo::class)]
#[UsesClass(PdoConnection::class)]
#[UsesClass(\ZtdQuery\Adapter\Pdo\Driver\PdoStatement::class)]
#[UsesClass(\ZtdQuery\Adapter\Pdo\Session\Bindings::class)]
#[UsesClass(\ZtdQuery\Adapter\Pdo\Session\BufferedRow::class)]
#[UsesClass(\ZtdQuery\Adapter\Pdo\Session\DriverPlatform::class)]
#[UsesClass(\ZtdQuery\Adapter\Pdo\Session\ParameterKind::class)]
#[UsesClass(\ZtdQuery\Adapter\Pdo\Session\ParameterBinder::class)]
#[UsesClass(PreparedQuery::class)]
#[UsesClass(MySqlColumnMeta::class)]
#[\PHPUnit\Framework\Attributes\Medium]
#[UsesClass(\ZtdQuery\Adapter\Pdo\Session\ConnectionExecution::class)]
final class StatementExecutionTest extends TestCase
{
    public function testExecutePreparedRefreshesShadowReadsAndReplaysBindings(): void
    {
        $native = new PDO('sqlite::memory:');
        $native->exec('CREATE TABLE items (id INTEGER PRIMARY KEY, value TEXT)');
        $executor = new \ZtdQuery\QueryExecutor(new PdoConnection($native), new SqlitePlatform(), ZtdConfig::default());
        $query = new PreparedQuery($executor, 'SELECT value FROM items WHERE id = ?', static fn (string $sql): PDOStatement|false => $native->prepare($sql));
        $plan = $query->rewrite();
        $prepared = $query->prepare($plan->sql());
        self::assertNotFalse($prepared);
        $execution = new StatementExecution($prepared, $executor, $plan, $query);
        $execution->bindings()->parameter(1, static fn (PDOStatement $statement): bool => $statement->bindValue(1, 1, PDO::PARAM_INT));
        $executor->execStatement("INSERT INTO items VALUES (1, 'first')");
        self::assertTrue($execution->execute());
        self::assertSame([['value' => 'first']], $execution->fetchAll());
        $first = $execution->native();
        $executor->execStatement("UPDATE items SET value = 'second' WHERE id = 1");
        self::assertTrue($execution->execute());
        self::assertNotSame($first, $execution->native());
        self::assertSame([['value' => 'second']], $execution->fetchAll());
        self::assertNull($execution->result());
        self::assertCount(1, $execution->resultColumns(new SqlitePdoResultColumnTypeResolver()));
    }

    public function testColumnMetaReportsWhatTheDriverReportsForAStatementZtdDidNotPrepare(): void
    {
        $native = new PDO('sqlite::memory:');
        $executor = new \ZtdQuery\QueryExecutor(new PdoConnection($native), new SqlitePlatform(), ZtdConfig::default());
        $statement = $native->query('SELECT 1 AS id');
        self::assertNotFalse($statement);

        self::assertSame($statement->getColumnMeta(0), (new StatementExecution($statement, $executor, null))->columnMeta(0));
    }

    public function testColumnMetaReportsWhatThePreparedQueryDescribesForAColumnOfASessionTable(): void
    {
        $executor = ColumnMetas::session();
        $native = new PDO('sqlite::memory:');
        $statement = $native->query('SELECT 1 AS id');
        self::assertNotFalse($statement);
        $query = new PreparedQuery($executor, 'SELECT id FROM meta', static fn (string $sql): PDOStatement|false => $native->prepare($sql), new MySqlColumnMeta($executor, 4));
        $plan = new RewritePlan('SELECT id FROM meta', QueryKind::READ, resultColumns: [new ResultColumnOrigin('test', 'meta', 'id')]);

        $meta = (new StatementExecution($statement, $executor, $plan, $query))->columnMeta(0);

        self::assertSame(['LONG', ['not_null', 'primary_key'], 11], [$meta['native_type'] ?? null, $meta['flags'] ?? null, $meta['len'] ?? null]);
    }

    public function testResultUpdatesShadowAndReturnsItsResult(): void
    {
        $native = new PDO('sqlite::memory:');
        $native->exec('CREATE TABLE items (id INTEGER PRIMARY KEY, value TEXT)');
        $executor = new \ZtdQuery\QueryExecutor(new PdoConnection($native), new SqlitePlatform(), ZtdConfig::default());
        $query = new PreparedQuery($executor, 'INSERT INTO items VALUES (?, ?)', static fn (string $sql): PDOStatement|false => $native->prepare($sql));
        $plan = $query->rewrite();
        $prepared = $query->prepare($plan->sql());
        self::assertNotFalse($prepared);
        $execution = new StatementExecution($prepared, $executor, $plan, $query);
        self::assertTrue($execution->execute([1, 'value']));
        self::assertNotNull($execution->result());
        self::assertSame(1, $execution->result()->rowCount());
        $result1 = $native->query('SELECT COUNT(*) FROM items');
        self::assertNotFalse($result1);
        self::assertSame(0, $result1->fetchColumn());
        $shadow = $native->query($executor->rewrite('SELECT COUNT(*) AS total FROM items')->sql());
        self::assertNotFalse($shadow);
        self::assertSame(1, $shadow->fetchColumn());
    }

    public function testNativeUnrewrittenExecutionDelegatesToTheNativeStatement(): void
    {
        $native = new PDO('sqlite::memory:');
        $executor = new \ZtdQuery\QueryExecutor(new PdoConnection($native), new SqlitePlatform(), ZtdConfig::default());
        $statement = $native->prepare('SELECT ? AS value');
        $execution = new StatementExecution($statement, $executor, null);
        self::assertTrue($execution->execute([12]));
        self::assertSame($statement, $execution->native());
        self::assertSame([['value' => '12']], $execution->fetchAll());
        self::assertSame($statement->rowCount(), $execution->rowCount());
        self::assertNull($execution->result());
    }

    public function testExecuteSilentFailureDoesNotProduceAShadowResult(): void
    {
        $native = new PDO('sqlite::memory:', options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_SILENT]);
        $native->exec('CREATE TABLE items (id INTEGER PRIMARY KEY)');
        $native->exec('INSERT INTO items VALUES (1)');
        $executor = new \ZtdQuery\QueryExecutor(new PdoConnection($native), new SqlitePlatform(), ZtdConfig::default());
        $execution = new StatementExecution($native->prepare('INSERT INTO items VALUES (1)'), $executor, null);
        self::assertFalse($execution->execute());
        self::assertNull($execution->result());
    }    public function testFetchAllReturnsAssociativeRows(): void
    {
        $native = new PDO('sqlite::memory:');
        $executor = new \ZtdQuery\QueryExecutor(new PdoConnection($native), new SqlitePlatform(), ZtdConfig::default());
        $statement = $native->prepare('SELECT 7 AS id, NULL AS name');
        self::assertNotFalse($statement);
        $execution = new StatementExecution($statement, $executor, null);
        $execution->execute();
        self::assertSame([['id' => 7, 'name' => null]], $execution->fetchAll());
        self::assertSame([], $execution->fetchAll());
    }

    public function testResultColumnsRemainAvailableAfterRowsAreConsumed(): void
    {
        $native = new PDO('sqlite::memory:');
        $executor = new \ZtdQuery\QueryExecutor(new PdoConnection($native), new SqlitePlatform(), ZtdConfig::default());
        $statement = $native->prepare('SELECT 7 AS id, NULL AS name');
        self::assertNotFalse($statement);
        $execution = new StatementExecution($statement, $executor, null);
        $execution->execute();
        $execution->fetchAll();
        $columns = $execution->resultColumns(new SqlitePdoResultColumnTypeResolver());
        self::assertSame(['id', 'name'], array_map(static fn ($column): string => $column->name, $columns));
    }

    public function testRowCountTracksNativeMutations(): void
    {
        $native = new PDO('sqlite::memory:');
        $executor = new \ZtdQuery\QueryExecutor(new PdoConnection($native), new SqlitePlatform(), ZtdConfig::default());
        $statement = $native->prepare('SELECT 7 AS id, NULL AS name');
        self::assertNotFalse($statement);
        $execution = new StatementExecution($statement, $executor, null);
        $native->exec('CREATE TABLE users (id INTEGER PRIMARY KEY)');
        $insert = $native->prepare('INSERT INTO users VALUES (1), (2)');
        self::assertNotFalse($insert);
        $write = new StatementExecution($insert, $executor, null);
        self::assertTrue($write->execute());
        self::assertSame(2, $write->rowCount());
    }

    public function testBindingsRemainAvailableAcrossExecutions(): void
    {
        $native = new PDO('sqlite::memory:');
        $executor = new \ZtdQuery\QueryExecutor(new PdoConnection($native), new SqlitePlatform(), ZtdConfig::default());
        $statement = $native->prepare('SELECT 7 AS id, NULL AS name');
        self::assertNotFalse($statement);
        $execution = new StatementExecution($statement, $executor, null);
        $bindings = $execution->bindings();
        $bindings->fetch(static fn (PDOStatement $target): bool => $target->setFetchMode(PDO::FETCH_NUM));
        $bindings->apply($execution->native());
        $execution->execute();
        self::assertSame([7, null], $execution->native()->fetch());
        self::assertSame($bindings, $execution->bindings());
    }

    public function testPostProcessAppliesResultSelectRowsToTheShadow(): void
    {
        $native = new PDO('sqlite::memory:');
        $native->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT)');
        $executor = new \ZtdQuery\QueryExecutor(new PdoConnection($native), new SqlitePlatform(), ZtdConfig::default());
        $plan = $executor->rewrite("INSERT INTO users VALUES (1, 'Ada')");
        $statement = $native->prepare($plan->sql());
        self::assertNotFalse($statement);
        $statement->execute();
        $execution = new StatementExecution($statement, $executor, null);
        self::assertTrue($execution->postProcess($plan));
        self::assertNotNull($execution->result());
        self::assertSame(1, $execution->result()->rowCount());
        $read = $native->query($executor->rewrite('SELECT name FROM users')->sql());
        self::assertNotFalse($read);
        self::assertSame('Ada', $read->fetchColumn());
    }


    public function testBindParameterRetainsReferencesAcrossRepreparation(): void
    {
        $native = new PDO('sqlite::memory:');
        $executor = new \ZtdQuery\QueryExecutor(new PdoConnection($native), new SqlitePlatform(), ZtdConfig::default());
        $statement = $native->prepare('SELECT :id AS id');
        self::assertNotFalse($statement);
        $prepared = new PreparedQuery($executor, 'SELECT :id AS id', $native->prepare(...));
        $execution = new StatementExecution($statement, $executor, null, $prepared);
        $id = 7;
        self::assertTrue($execution->bindParameter(':id', static function (PDOStatement $target) use (&$id): bool {
            return $target->bindParam(':id', $id, PDO::PARAM_INT);
        }));
        self::assertTrue($execution->execute());
        self::assertSame(7, $execution->native()->fetchColumn());
        $id = 9;
        self::assertTrue($execution->execute());
        self::assertSame(9, $execution->native()->fetchColumn());
    }

    public function testErrorsAnswersWhatTheStatementLastFailedWith(): void
    {
        $native = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_SILENT]);
        $native->exec('CREATE TABLE items (id INTEGER PRIMARY KEY, value TEXT)');
        $executor = new \ZtdQuery\QueryExecutor(new PdoConnection($native), new SqlitePlatform(), ZtdConfig::default());
        $executor->execStatement("INSERT INTO items VALUES (1, 'first')");
        $query = new PreparedQuery($executor, 'INSERT INTO items VALUES (?, ?)', static fn (string $sql): PDOStatement|false => $native->prepare($sql));
        $plan = $query->rewrite();
        $prepared = $query->prepare($plan->sql());
        self::assertNotFalse($prepared);
        $execution = new StatementExecution($prepared, $executor, $plan, $query, new \ZtdQuery\Adapter\Pdo\Session\Bindings(), new \ZtdQuery\Adapter\Pdo\Session\ErrorReporting($native, $executor));

        self::assertFalse($execution->execute([1, 'again']));
        self::assertSame(['23000', 19, 'UNIQUE constraint failed: items.id'], $execution->errors()->recorded());
        self::assertTrue($execution->execute([2, 'second']));
        self::assertSame(['00000', null, null], $execution->errors()->recorded());
    }

    public function testRowsRemainTheSameAcrossExecutions(): void
    {
        $native = new PDO('sqlite::memory:');
        $executor = new \ZtdQuery\QueryExecutor(new PdoConnection($native), new SqlitePlatform(), ZtdConfig::default());
        $statement = $native->prepare('SELECT 7 AS id');
        self::assertNotFalse($statement);
        $execution = new StatementExecution($statement, $executor, null);
        $rows = $execution->rows();
        $execution->execute();

        self::assertSame($rows, $execution->rows());
        self::assertSame(PDO::FETCH_NUM, $rows->resolveMode(PDO::FETCH_NUM, PDO::FETCH_BOTH, null));
    }
}
