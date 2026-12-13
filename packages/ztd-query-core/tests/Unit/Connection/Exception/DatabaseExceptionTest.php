<?php

declare(strict_types=1);

namespace Tests\Unit\Connection\Exception;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tests\Fake\FakeErrorDialect;
use ZtdQuery\Connection\Exception\DatabaseException;
use ZtdQuery\Exception\Database\DatabaseError;
use ZtdQuery\Exception\DuplicateKeyException;
use ZtdQuery\Exception\RemovedTableException;

#[CoversClass(DatabaseException::class)]
#[UsesClass(DatabaseError::class)]
#[UsesClass(DuplicateKeyException::class)]
#[UsesClass(RemovedTableException::class)]
final class DatabaseExceptionTest extends TestCase
{
    public function testCarriesEverythingADriverSaidAboutTheFailure(): void
    {
        $previous = new RuntimeException('root cause');
        $exception = new DatabaseException('Query failed', 1045, 42, $previous);

        self::assertSame('Query failed', $exception->getMessage());
        self::assertSame(1045, $exception->getDriverErrorCode());
        self::assertSame(42, $exception->getCode());
        self::assertSame($previous, $exception->getPrevious());
    }

    public function testCarriesNothingTheDriverDidNotSay(): void
    {
        $exception = new DatabaseException('Error');

        self::assertSame('Error', $exception->getMessage());
        self::assertNull($exception->getDriverErrorCode());
        self::assertSame(0, $exception->getCode());
        self::assertNull($exception->getPrevious());
    }

    public function testGetDriverErrorCodeReturnsNull(): void
    {
        $exception = new DatabaseException('No driver code');

        self::assertNull($exception->getDriverErrorCode());
    }

    public function testGetDriverErrorCodeReturnsCode(): void
    {
        $exception = new DatabaseException('Driver error', 2002);

        self::assertSame(2002, $exception->getDriverErrorCode());
    }

    public function testRefusingCarriesWhatTheRefusalSaysTheDatabaseReports(): void
    {
        $refusal = new RemovedTableException('SELECT * FROM t', 't', "Table 'app.t' doesn't exist", '42S02', 1146);

        $exception = DatabaseException::refusing($refusal);

        self::assertSame("Table 'app.t' doesn't exist", $exception->getMessage());
        self::assertSame(1146, $exception->getDriverErrorCode());
        self::assertSame($refusal, $exception->getPrevious());
        self::assertEquals(new DatabaseError('42S02', 1146, "Table 'app.t' doesn't exist"), $exception->databaseError());
    }

    public function testRefusingWordsARefusalAsTheDialectSays(): void
    {
        $refusal = new DuplicateKeyException('INSERT INTO t VALUES (1)', 't', 'PRIMARY', ['id' => 1]);
        $exception = DatabaseException::refusing($refusal, new FakeErrorDialect());

        self::assertSame("Duplicate entry '1' for key 't.PRIMARY'", $exception->getMessage());
        self::assertSame(1062, $exception->getDriverErrorCode());
        self::assertEquals(new DatabaseError('23000', 1062, "Duplicate entry '1' for key 't.PRIMARY'"), $exception->databaseError());
    }

    public function testRefusingKeepsZtdsOwnWordsWhenNoDatabaseWouldReportTheRefusal(): void
    {
        $refusal = new DuplicateKeyException('INSERT INTO t VALUES (1)', 't', 'PRIMARY', ['id' => 1]);

        $exception = DatabaseException::refusing($refusal);

        self::assertSame($refusal->getMessage(), $exception->getMessage());
        self::assertNull($exception->getDriverErrorCode());
        self::assertNull($exception->databaseError());
    }

    public function testDatabaseErrorIsNullForAFailureOfTheDriver(): void
    {
        self::assertNull((new DatabaseException('gone', 2006))->databaseError());
    }
}
