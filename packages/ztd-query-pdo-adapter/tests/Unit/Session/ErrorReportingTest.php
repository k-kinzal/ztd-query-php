<?php

declare(strict_types=1);

namespace Tests\Unit\Session;

use PDO;
use PDOException;
use PDOStatement;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use ZtdQuery\Adapter\Pdo\Driver\PdoConnection;
use ZtdQuery\Adapter\Pdo\Session\ErrorReporting;
use ZtdQuery\Adapter\Pdo\Session\ErrorState;
use ZtdQuery\Adapter\Pdo\Session\PdoError;
use ZtdQuery\Adapter\Pdo\Session\SqlStateDescriptions;
use ZtdQuery\Adapter\Pdo\ZtdPdoException;
use ZtdQuery\Config\ZtdConfig;
use ZtdQuery\Connection\Exception\DatabaseException;
use ZtdQuery\Exception\Database\DatabaseError;
use ZtdQuery\Exception\UnsupportedSqlException;
use ZtdQuery\Platform\Sqlite\Sql\Value\ColumnStorage;
use ZtdQuery\Platform\Sqlite\SqlitePlatform;
use ZtdQuery\QueryExecutor;

#[CoversClass(ErrorReporting::class)]
#[UsesClass(ErrorState::class)]
#[UsesClass(PdoError::class)]
#[UsesClass(SqlStateDescriptions::class)]
#[UsesClass(ZtdPdoException::class)]
#[UsesClass(PdoConnection::class)]
#[\PHPUnit\Framework\Attributes\Medium]
final class ErrorReportingTest extends TestCase
{
    public function testRefusedRaisesWhatTheDatabaseReportsForTheRefusal(): void
    {
        $native = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $reporting = new ErrorReporting($native, new QueryExecutor(new PdoConnection($native), new SqlitePlatform(), ZtdConfig::default()));
        $state = new ErrorState();
        $failure = new DatabaseException('UNIQUE constraint failed: t.id', 19, 0, null, new DatabaseError('23000', 19, 'UNIQUE constraint failed: t.id'));

        try {
            $reporting->refused($failure, $state, 'INSERT INTO t VALUES (1)', 'PDO::exec()');
            self::fail('The refusal was not raised.');
        } catch (ZtdPdoException $exception) {
            self::assertSame(['23000', 19, 'UNIQUE constraint failed: t.id'], $exception->errorInfo);
            self::assertSame($failure, $exception->getPrevious());
        }
        self::assertSame(['23000', 19, 'UNIQUE constraint failed: t.id'], $state->recorded());
    }

    public function testRefusedAnswersFalseInSilentMode(): void
    {
        $native = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_SILENT]);
        $reporting = new ErrorReporting($native, new QueryExecutor(new PdoConnection($native), new SqlitePlatform(), ZtdConfig::default()));
        $state = new ErrorState();

        $reporting->refused(new DatabaseException('m', 1, 0, null, new DatabaseError('HY000', 1, 'm')), $state, 'SELEC 1', 'PDO::query()');

        self::assertSame(['HY000', 1, 'm'], $state->recorded());
    }

    public function testRefusedKeepsWhatTheDriverReportedForAFailureOfTheDatabase(): void
    {
        $native = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_SILENT]);
        $reporting = new ErrorReporting($native, new QueryExecutor(new PdoConnection($native), new SqlitePlatform(), ZtdConfig::default()));
        $state = new ErrorState();
        $cause = new PDOException('SQLSTATE[HY000]: General error: 1 no such table: t');
        $cause->errorInfo = ['HY000', 1, 'no such table: t'];

        $reporting->refused(new DatabaseException('no such table: t', 1, 0, $cause), $state, 'SELECT * FROM t', 'PDO::query()');
        self::assertSame(['HY000', 1, 'no such table: t'], $state->recorded());
    }

    public function testRefusedThrowsARefusalNoDatabaseReportsInEveryErrorMode(): void
    {
        $native = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_SILENT]);
        $reporting = new ErrorReporting($native, new QueryExecutor(new PdoConnection($native), new SqlitePlatform(), ZtdConfig::default()));
        $refusal = new UnsupportedSqlException('ATTACH DATABASE x AS y');

        $this->expectException(ZtdPdoException::class);
        $this->expectExceptionCode(0);

        $reporting->refused(new DatabaseException($refusal->getMessage(), null, 0, $refusal), new ErrorState(), 'ATTACH DATABASE x AS y', 'PDO::exec()');
    }

    public function testReturnedRecordsWhatTheDriverReported(): void
    {
        $native = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_SILENT]);
        $reporting = new ErrorReporting($native, new QueryExecutor(new PdoConnection($native), new SqlitePlatform(), ZtdConfig::default()));
        $state = new ErrorState();
        $native->exec('SELEC 1');

        $reporting->returned($native, $state, 'SELEC 1');
        self::assertSame(['HY000', 1, 'near "SELEC": syntax error'], $state->recorded());
    }

    public function testReturnedHandsTheAnswerToTheDriverWhenItReportedNothing(): void
    {
        $native = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_SILENT]);
        $reporting = new ErrorReporting($native, new QueryExecutor(new PdoConnection($native), new SqlitePlatform(), ZtdConfig::default()));
        $state = new ErrorState();
        $state->clear();

        $reporting->returned($native, $state, 'SELECT 1');
        self::assertNull($state->recorded());
    }

    public function testStandsForIsNullForAFailureOfTheDatabasesOwn(): void
    {
        $native = new PDO('sqlite::memory:');
        $reporting = new ErrorReporting($native, new QueryExecutor(new PdoConnection($native), new SqlitePlatform(), ZtdConfig::default()));

        self::assertNull($reporting->standsFor(PdoError::fromInfo(['HY000', 1, 'no such table: t']), 'SELECT * FROM t'));
        self::assertNull($reporting->standsFor(PdoError::fromInfo(['HY000', null, null]), 'SELECT * FROM t'));
    }

    public function testRaiseRecordsTheErrorAndRaisesItInTheConnectionsErrorMode(): void
    {
        $native = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_SILENT]);
        $reporting = new ErrorReporting($native, new QueryExecutor(new PdoConnection($native), new SqlitePlatform(), ZtdConfig::default()));
        $state = new ErrorState();

        $reporting->raise(PdoError::fromInfo(['23000', 19, 'm']), $state, 'PDO::exec()');
        self::assertSame(['23000', 19, 'm'], $state->recorded());
    }

    public function testDeferredIsNullForSqliteWhichFindsAnErrorWhenItPrepares(): void
    {
        $native = new PDO('sqlite::memory:');
        $reporting = new ErrorReporting($native, new QueryExecutor(new PdoConnection($native), new SqlitePlatform(), ZtdConfig::default()));

        self::assertNull($reporting->deferred('SELECT 1', []));
    }

    public function testSilentlyRunsTheOperationWithoutRaisingWhatItFailsWith(): void
    {
        $native = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $reporting = new ErrorReporting($native, new QueryExecutor(new PdoConnection($native), new SqlitePlatform(), ZtdConfig::default()));

        self::assertFalse($reporting->silently(static fn (): int|false => $native->exec('SELEC 1')));
        self::assertSame(PDO::ERRMODE_EXCEPTION, $native->getAttribute(PDO::ATTR_ERRMODE));
    }

    public function testRaisedRaisesWhatTheDriverAnsweredFalseFor(): void
    {
        $native = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $reporting = new ErrorReporting($native, new QueryExecutor(new PdoConnection($native), new SqlitePlatform(), ZtdConfig::default()));
        $state = new ErrorState();
        $reporting->silently(static fn (): int|false => $native->exec('SELEC 1'));

        try {
            $reporting->raised($native, $state, 'SELEC 1', 'PDO::exec()');
            self::fail('The failure was not raised.');
        } catch (ZtdPdoException $exception) {
            self::assertSame('SQLSTATE[HY000]: General error: 1 near "SELEC": syntax error', $exception->getMessage());
        }
        self::assertSame(['HY000', 1, 'near "SELEC": syntax error'], $state->recorded());
    }

    public function testRaisedRaisesTheRefusalAFailureOfTheDatabaseStandsFor(): void
    {
        $native = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_SILENT]);
        $reporting = new ErrorReporting($native, new QueryExecutor(new PdoConnection($native), new SqlitePlatform(), ZtdConfig::default()));
        $state = new ErrorState();
        $statement = $native->prepare("SELECT json_extract('{}', '" . ColumnStorage::RAISED . "23000/19/cannot store TEXT value in INTEGER column t.a')");
        self::assertNotFalse($statement);
        $statement->execute();

        $reporting->raised($statement, $state, "INSERT INTO t VALUES ('x')", 'PDO::exec()');

        self::assertSame(['23000', 19, 'cannot store TEXT value in INTEGER column t.a'], $state->recorded());
    }

    public function testRaisedHandsTheAnswerToTheDriverWhenItReportedNothing(): void
    {
        $native = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_SILENT]);
        $reporting = new ErrorReporting($native, new QueryExecutor(new PdoConnection($native), new SqlitePlatform(), ZtdConfig::default()));
        $state = new ErrorState();
        $state->clear();

        $reporting->raised($native, $state, 'SELECT 1', 'PDO::exec()');

        self::assertNull($state->recorded());
    }

    public function testRaisedOnConnectionRaisesWhatTheConnectionAnsweredFalseFor(): void
    {
        $native = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_SILENT]);
        $reporting = new ErrorReporting($native, new QueryExecutor(new PdoConnection($native), new SqlitePlatform(), ZtdConfig::default()));
        $state = new ErrorState();
        $reporting->silently(static fn (): PDOStatement|false => $native->prepare('SELECT * FROM missing'));

        $reporting->raisedOnConnection($state, 'SELECT * FROM missing', 'PDO::prepare()');

        self::assertSame(['HY000', 1, 'no such table: missing'], $state->recorded());
    }

    public function testRanLetsTheDriverRaiseOutsideErrmodeWarning(): void
    {
        $native = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_SILENT]);
        $reporting = new ErrorReporting($native, new QueryExecutor(new PdoConnection($native), new SqlitePlatform(), ZtdConfig::default()));
        $state = new ErrorState();

        self::assertSame(1, $reporting->ran(static fn (): int|false => $native->exec('CREATE TABLE t (a INT)') === false ? false : 1, $state, 'CREATE TABLE t (a INT)', 'PDO::exec()'));
        self::assertFalse($reporting->ran(static fn (): int|false => $native->exec('SELEC 1'), $state, 'SELEC 1', 'PDO::exec()'));
        self::assertSame(['HY000', 1, 'near "SELEC": syntax error'], $state->recorded());
    }

    public function testRanWarnsOnceUnderTheCalledMethodInErrmodeWarning(): void
    {
        $native = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_WARNING]);
        $reporting = new ErrorReporting($native, new QueryExecutor(new PdoConnection($native), new SqlitePlatform(), ZtdConfig::default()));
        $state = new ErrorState();
        $warnings = [];
        set_error_handler(static function (int $level, string $message) use (&$warnings): bool {
            $warnings[] = $message;

            return true;
        });
        try {
            $result = $reporting->ran(static fn (): int|false => $native->query('SELEC 1') === false ? false : 1, $state, 'SELEC 1', 'PDO::exec()');
        } finally {
            restore_error_handler();
        }

        self::assertFalse($result);
        self::assertSame(['PDO::exec(): SQLSTATE[HY000]: General error: 1 near "SELEC": syntax error'], $warnings);
        self::assertSame(PDO::ERRMODE_WARNING, $native->getAttribute(PDO::ATTR_ERRMODE));
    }
}
