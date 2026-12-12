<?php

declare(strict_types=1);

namespace Tests\Unit\Connection;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use ZtdQuery\Connection\ConnectionInterface;
use ZtdQuery\Connection\StatementInterface;
use ZtdQuery\Platform\MySql\Connection\MySqlServerSession;

#[CoversClass(MySqlServerSession::class)]
final class MySqlServerSessionTest extends TestCase
{
    public function testOfReadsTheVersionModeAndDatabaseOfTheSession(): void
    {
        $statement = self::createStub(StatementInterface::class);
        $statement->method('fetchAll')->willReturn([
            ['ztd_version' => '8.0.36', 'ztd_sql_mode' => 'ANSI_QUOTES,STRICT_TRANS_TABLES', 'ztd_database' => 'app'],
        ]);
        $connection = self::createMock(ConnectionInterface::class);
        $connection->expects(self::once())->method('query')
            ->with('SELECT VERSION() AS ztd_version, @@SESSION.sql_mode AS ztd_sql_mode, DATABASE() AS ztd_database')
            ->willReturn($statement);

        $session = MySqlServerSession::of($connection);

        self::assertSame('8.0.36', $session->version);
        self::assertSame('ANSI_QUOTES,STRICT_TRANS_TABLES', $session->sqlMode);
        self::assertSame('app', $session->database);
    }

    public function testOfReadsNoDatabaseWhenNoneIsSelected(): void
    {
        $statement = self::createStub(StatementInterface::class);
        $statement->method('fetchAll')->willReturn([
            ['ztd_version' => '9.1.0', 'ztd_sql_mode' => '', 'ztd_database' => null],
        ]);
        $connection = self::createStub(ConnectionInterface::class);
        $connection->method('query')->willReturn($statement);

        $session = MySqlServerSession::of($connection);

        self::assertSame('9.1.0', $session->version);
        self::assertSame('', $session->sqlMode);
        self::assertNull($session->database);
    }

    public function testOfReadsEmptyAndNonStringValuesAsUnknown(): void
    {
        $statement = self::createStub(StatementInterface::class);
        $statement->method('fetchAll')->willReturn([
            ['ztd_version' => '', 'ztd_sql_mode' => null, 'ztd_database' => ''],
        ]);
        $connection = self::createStub(ConnectionInterface::class);
        $connection->method('query')->willReturn($statement);

        $session = MySqlServerSession::of($connection);

        self::assertNull($session->version);
        self::assertSame('', $session->sqlMode);
        self::assertNull($session->database);
    }

    public function testOfReadsNothingWhenTheQueryFails(): void
    {
        $connection = self::createStub(ConnectionInterface::class);
        $connection->method('query')->willReturn(false);

        $session = MySqlServerSession::of($connection);

        self::assertNull($session->version);
        self::assertSame('', $session->sqlMode);
        self::assertNull($session->database);
    }

    public function testOfReadsNothingFromAnEmptyResult(): void
    {
        $statement = self::createStub(StatementInterface::class);
        $statement->method('fetchAll')->willReturn([]);
        $connection = self::createStub(ConnectionInterface::class);
        $connection->method('query')->willReturn($statement);

        $session = MySqlServerSession::of($connection);

        self::assertNull($session->version);
        self::assertSame('', $session->sqlMode);
        self::assertNull($session->database);
    }
}
