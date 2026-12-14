<?php

declare(strict_types=1);

namespace Tests\Unit\Session;

use PDO;
use PDOException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use ZtdQuery\Adapter\Pdo\Driver\UnraisedError;
use ZtdQuery\Adapter\Pdo\Session\PdoError;
use ZtdQuery\Adapter\Pdo\Session\PostgreSqlErrorCursor;
use ZtdQuery\Adapter\Pdo\Session\SqlStateDescriptions;
use ZtdQuery\Adapter\Pdo\ZtdPdoException;
use ZtdQuery\Exception\Database\DatabaseError;

#[CoversClass(PdoError::class)]
#[UsesClass(PostgreSqlErrorCursor::class)]
#[UsesClass(SqlStateDescriptions::class)]
#[UsesClass(ZtdPdoException::class)]
#[UsesClass(DatabaseError::class)]
#[UsesClass(UnraisedError::class)]
final class PdoErrorTest extends TestCase
{
    public function testOfReportsWhatMySqlAndSqliteReportAsTheirDriversDo(): void
    {
        $error = PdoError::of(new DatabaseError('23000', 1062, "Duplicate entry '1' for key 't.PRIMARY'"), 'mysql', 'INSERT INTO t VALUES (1)');

        self::assertSame(['23000', 1062, "Duplicate entry '1' for key 't.PRIMARY'"], $error->info);
        self::assertSame("SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry '1' for key 't.PRIMARY'", $error->message);
    }

    public function testOfLaysOutWhatPostgreSqlReportsAsLibpqDoes(): void
    {
        $error = PdoError::of(new DatabaseError('23505', null, 'duplicate key value violates unique constraint "t_pkey"', 'Key (id)=(1) already exists.'), 'pgsql', 'INSERT INTO t VALUES (1)');

        self::assertSame(['23505', 7, "ERROR:  duplicate key value violates unique constraint \"t_pkey\"\nDETAIL:  Key (id)=(1) already exists."], $error->info);
        self::assertSame("SQLSTATE[23505]: Unique violation: 7 ERROR:  duplicate key value violates unique constraint \"t_pkey\"\nDETAIL:  Key (id)=(1) already exists.", $error->message);
    }

    public function testOfPointsAtThePositionInAPostgreSqlStatement(): void
    {
        $error = PdoError::of(new DatabaseError('42601', null, 'syntax error at or near "SELEC"', null, 1), 'pgsql', 'SELEC 1');

        self::assertSame("ERROR:  syntax error at or near \"SELEC\"\nLINE 1: SELEC 1\n        ^", $error->info[2]);
    }

    public function testOfAddsTheHintPostgreSqlReports(): void
    {
        $error = PdoError::of(new DatabaseError('21000', null, 'cannot affect row a second time', null, null, 'Ensure it.'), 'pgsql', 'INSERT');

        self::assertSame("ERROR:  cannot affect row a second time\nHINT:  Ensure it.", $error->info[2]);
    }

    public function testFromExceptionReadsTheErrorInformationOfTheDriver(): void
    {
        $exception = new PDOException('SQLSTATE[HY000]: General error: 1 no such table: t');
        $exception->errorInfo = ['HY000', 1, 'no such table: t'];

        $error = PdoError::fromException($exception);

        self::assertSame(['HY000', 1, 'no such table: t'], $error->info);
        self::assertSame('SQLSTATE[HY000]: General error: 1 no such table: t', $error->message);
        self::assertSame($exception, $error->cause);
    }

    public function testFromExceptionWordsAnErrorTheDriverDidNotRaiseFromItsInformation(): void
    {
        $exception = new UnraisedError(['23000', 19, 'cannot store TEXT value in INT column t.v']);

        $error = PdoError::fromException($exception);

        self::assertSame(['23000', 19, 'cannot store TEXT value in INT column t.v'], $error->info);
        self::assertSame('SQLSTATE[23000]: Integrity constraint violation: 19 cannot store TEXT value in INT column t.v', $error->message);
        self::assertSame($exception, $error->cause);
    }

    public function testFromExceptionFallsBackToTheCodeOfAnExceptionWithoutErrorInformation(): void
    {
        $exception = new PDOException('failed');

        self::assertSame(['0', null, null], PdoError::fromException($exception)->info);
    }

    public function testFromInfoFormatsTheMessageAsPdoDoes(): void
    {
        self::assertSame('SQLSTATE[HY000]: General error: 1 m', PdoError::fromInfo(['HY000', 1, 'm'])->message);
        self::assertSame('SQLSTATE[HY000]: General error: m', PdoError::fromInfo(['HY000', null, 'm'])->message);
        self::assertSame('SQLSTATE[HY000]: General error', PdoError::fromInfo(['HY000', null, null])->message);
    }

    public function testReportedByReadsAnErrorOfAConnectionOrAStatement(): void
    {
        $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_SILENT]);
        $pdo->exec('SELEC 1');

        self::assertSame(['HY000', 1, 'near "SELEC": syntax error'], PdoError::reportedBy($pdo));
    }

    public function testReportedByIsNullWhereNothingFailed(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $statement = $pdo->query('SELECT 1');
        self::assertNotFalse($statement);

        self::assertNull(PdoError::reportedBy($pdo));
        self::assertNull(PdoError::reportedBy($statement));
        self::assertNull(PdoError::reportedBy(new PDOException('failed')));
    }

    public function testRaiseThrowsInExceptionMode(): void
    {
        $cause = new RuntimeException('refused');

        try {
            PdoError::fromInfo(['23000', 19, 'm'], $cause)->raise(PDO::ERRMODE_EXCEPTION, 'PDO::exec()');
            self::fail('Nothing was raised.');
        } catch (ZtdPdoException $exception) {
            self::assertSame('SQLSTATE[23000]: Integrity constraint violation: 19 m', $exception->getMessage());
            self::assertSame('23000', $exception->getCode());
            self::assertSame(['23000', 19, 'm'], $exception->errorInfo);
            self::assertSame($cause, $exception->getPrevious());
        }
    }

    public function testRaiseWarnsInWarningModeNamingTheMethod(): void
    {
        $warnings = [];
        set_error_handler(static function (int $level, string $message) use (&$warnings): bool {
            $warnings[] = $message;

            return true;
        });
        try {
            PdoError::fromInfo(['23000', 19, 'm'])->raise(PDO::ERRMODE_WARNING, 'PDO::exec()');
        } finally {
            restore_error_handler();
        }

        self::assertSame(['PDO::exec(): SQLSTATE[23000]: Integrity constraint violation: 19 m'], $warnings);
    }

    public function testRaiseDoesNothingInSilentMode(): void
    {
        $this->expectNotToPerformAssertions();

        PdoError::fromInfo(['23000', 19, 'm'])->raise(PDO::ERRMODE_SILENT, 'PDO::exec()');
    }
}
