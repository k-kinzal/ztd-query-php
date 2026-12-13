<?php

declare(strict_types=1);

namespace Tests\Unit\Exception;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use ZtdQuery\Exception\Database\DatabaseError;
use ZtdQuery\Exception\RemovedTableException;

#[CoversClass(RemovedTableException::class)]
#[UsesClass(DatabaseError::class)]
final class RemovedTableExceptionTest extends TestCase
{
    public function testGetMessageReturnsTheDatabaseMessage(): void
    {
        $exception = new RemovedTableException('SELECT * FROM users', 'users', "Table 'app.users' doesn't exist", '42S02', 1146);

        self::assertSame("Table 'app.users' doesn't exist", $exception->getMessage());
    }

    public function testGetSqlReturnsOriginalSql(): void
    {
        $exception = new RemovedTableException('SELECT * FROM users', 'users', 'no such table: users', 'HY000', 1);

        self::assertSame('SELECT * FROM users', $exception->getSql());
    }

    public function testGetTableNameReturnsTableName(): void
    {
        $exception = new RemovedTableException('SELECT * FROM users', 'users', 'no such table: users', 'HY000', 1);

        self::assertSame('users', $exception->getTableName());
    }

    public function testGetSqlStateReturnsSqlState(): void
    {
        $exception = new RemovedTableException('SELECT * FROM users', 'users', 'relation "users" does not exist', '42P01');

        self::assertSame('42P01', $exception->getSqlState());
    }

    public function testGetDriverErrorCodeReturnsCode(): void
    {
        $exception = new RemovedTableException('SELECT * FROM users', 'users', "Table 'app.users' doesn't exist", '42S02', 1146);

        self::assertSame(1146, $exception->getDriverErrorCode());
    }

    public function testGetDriverErrorCodeIsNullWhenTheDatabaseReportsNone(): void
    {
        $exception = new RemovedTableException('SELECT * FROM users', 'users', 'relation "users" does not exist', '42P01');

        self::assertNull($exception->getDriverErrorCode());
    }

    public function testDatabaseErrorCarriesWhatTheDatabaseReports(): void
    {
        $exception = new RemovedTableException('SELECT * FROM users', 'users', "Table 'app.users' doesn't exist", '42S02', 1146);

        self::assertEquals(new DatabaseError('42S02', 1146, "Table 'app.users' doesn't exist"), $exception->databaseError());
    }
}
