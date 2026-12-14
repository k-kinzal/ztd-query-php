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
use ZtdQuery\Adapter\Pdo\ZtdPdoException;
use ZtdQuery\Config\ZtdConfig;
use ZtdQuery\Platform\Sqlite\SqlitePlatform;
use ZtdQuery\Rewrite\QueryKind;
use ZtdQuery\Rewrite\RewritePlan;
use ZtdQuery\Schema\ResultColumnOrigin;

#[CoversClass(PreparedQuery::class)]
#[UsesClass(MySqlColumnMeta::class)]
#[UsesClass(ZtdPdoException::class)]
#[UsesClass(\ZtdQuery\Adapter\Pdo\ZtdPdoStatement::class)]
#[UsesClass(\ZtdQuery\Adapter\Pdo\ZtdPdo::class)]
#[UsesClass(PdoConnection::class)]
#[UsesClass(\ZtdQuery\Adapter\Pdo\Driver\PdoStatement::class)]
#[UsesClass(\ZtdQuery\Adapter\Pdo\Session\StatementExecution::class)]
#[UsesClass(\ZtdQuery\Adapter\Pdo\Session\Bindings::class)]
#[UsesClass(\ZtdQuery\Adapter\Pdo\Session\BufferedRow::class)]
#[UsesClass(\ZtdQuery\Adapter\Pdo\Session\DriverPlatform::class)]
#[UsesClass(\ZtdQuery\Adapter\Pdo\Session\ParameterKind::class)]
#[UsesClass(\ZtdQuery\Adapter\Pdo\Session\ParameterBinder::class)]
#[\PHPUnit\Framework\Attributes\Medium]
#[UsesClass(\ZtdQuery\Adapter\Pdo\Session\ConnectionExecution::class)]
final class PreparedQueryTest extends TestCase
{
    public function testRewriteUsesTheCurrentShadowOnEveryExecution(): void
    {
        $native = new PDO('sqlite::memory:');
        $native->exec('CREATE TABLE items (id INTEGER PRIMARY KEY, value TEXT)');
        $executor = new \ZtdQuery\QueryExecutor(new PdoConnection($native), new SqlitePlatform(), ZtdConfig::default());
        $query = new PreparedQuery($executor, 'SELECT value FROM items WHERE id = ?', static fn (string $sql): PDOStatement|false => $native->prepare($sql));
        $executor->execStatement("INSERT INTO items VALUES (1, 'before')");
        $before = $query->prepare($query->rewrite()->sql());
        self::assertNotFalse($before);
        self::assertTrue($before->execute([1]));
        self::assertSame('before', $before->fetchColumn());
        $executor->execStatement("UPDATE items SET value = 'after' WHERE id = 1");
        $after = $query->prepare($query->rewrite()->sql());
        self::assertNotFalse($after);
        self::assertTrue($after->execute([1]));
        self::assertSame('after', $after->fetchColumn());
        $result1 = $native->query('SELECT COUNT(*) FROM items');
        self::assertNotFalse($result1);
        self::assertSame(0, $result1->fetchColumn());
    }

    public function testPrepareAnswersFalseAndLeavesTheErrorOnTheConnectionWhenASilentDriverFails(): void
    {
        $native = new PDO('sqlite::memory:', options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_SILENT]);
        $executor = new \ZtdQuery\QueryExecutor(new PdoConnection($native), new SqlitePlatform(), ZtdConfig::default());
        $query = new PreparedQuery($executor, 'SELECT 1', static fn (string $sql): PDOStatement|false => $native->prepare($sql));

        self::assertFalse($query->prepare('SELECT * FROM missing_table'));
        self::assertSame(['HY000', 1, 'no such table: missing_table'], $native->errorInfo());
    }

    public function testSqlAnswersTheStatementAsTheApplicationWroteIt(): void
    {
        $native = new PDO('sqlite::memory:');
        $executor = new \ZtdQuery\QueryExecutor(new PdoConnection($native), new SqlitePlatform(), ZtdConfig::default());
        $query = new PreparedQuery($executor, 'SELECT ? AS id', static fn (string $sql): PDOStatement|false => $native->prepare($sql));

        self::assertSame('SELECT ? AS id', $query->sql());
    }

    public function testColumnMetaReportsWhatTheDriverReportsWhenNothingDescribesTheColumns(): void
    {
        $native = new PDO('sqlite::memory:');
        $executor = new \ZtdQuery\QueryExecutor(new PdoConnection($native), new SqlitePlatform(), ZtdConfig::default());
        $query = new PreparedQuery($executor, 'SELECT id FROM meta', static fn (string $sql): PDOStatement|false => $native->prepare($sql));
        $plan = new RewritePlan('SELECT id FROM meta', QueryKind::READ, resultColumns: [new ResultColumnOrigin('test', 'meta', 'id')]);
        $meta = ['native_type' => 'LONGLONG', 'pdo_type' => PDO::PARAM_INT, 'flags' => ['not_null'], 'table' => 'meta', 'name' => 'id', 'len' => 21, 'precision' => 0];

        self::assertSame($meta, $query->columnMeta($meta, $plan, 0, 1));
    }

    public function testColumnMetaReportsWhatTheMySqlDescriptionAnswersForAColumnOfASessionTable(): void
    {
        $executor = ColumnMetas::session();
        $query = new PreparedQuery($executor, 'SELECT id FROM meta', static fn (string $sql): bool => false, new MySqlColumnMeta($executor, 4));
        $plan = new RewritePlan('SELECT id FROM meta', QueryKind::READ, resultColumns: [new ResultColumnOrigin('test', 'meta', 'id')]);

        self::assertSame(
            ['native_type' => 'LONG', 'pdo_type' => PDO::PARAM_INT, 'flags' => ['not_null', 'primary_key'], 'table' => 'meta', 'name' => 'id', 'len' => 11, 'precision' => 0],
            $query->columnMeta(['native_type' => 'LONGLONG', 'pdo_type' => PDO::PARAM_INT, 'flags' => ['not_null'], 'table' => 'meta', 'name' => 'id', 'len' => 21, 'precision' => 0], $plan, 0, 1),
        );
    }
}
