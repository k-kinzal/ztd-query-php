<?php

declare(strict_types=1);

namespace Tests\Unit\Exception;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use ZtdQuery\Exception\Database\DatabaseError;
use ZtdQuery\Exception\InvalidStatementException;

#[CoversClass(InvalidStatementException::class)]
#[UsesClass(DatabaseError::class)]
final class InvalidStatementExceptionTest extends TestCase
{
    public function testGetMessageNamesWhatBreaksTheRule(): void
    {
        $exception = new InvalidStatementException('UPDATE items SET name = 1', 'unknown_column', "Target column 'name' does not exist on 'items'.");

        self::assertSame("ZTD Invalid Statement: Target column 'name' does not exist on 'items'.", $exception->getMessage());
    }

    public function testGetSqlReturnsTheRejectedStatement(): void
    {
        $exception = new InvalidStatementException('UPDATE items SET name = 1', 'unknown_column', 'detail');

        self::assertSame('UPDATE items SET name = 1', $exception->getSql());
    }

    public function testGetReasonReturnsTheRuleCode(): void
    {
        $exception = new InvalidStatementException('sql', 'duplicate_alias', 'detail');

        self::assertSame('duplicate_alias', $exception->getReason());
    }

    public function testDatabaseErrorIsNullWhenTheRefusalCarriesNone(): void
    {
        $exception = new InvalidStatementException('SELECT nope FROM t', 'unknown_column', 'Unknown column nope.');

        self::assertNull($exception->databaseError());
    }

    public function testDatabaseErrorIsWhatTheRefusalCarries(): void
    {
        $error = new DatabaseError('42S22', 1054, "Unknown column 'nope' in 'field list'");
        $exception = new InvalidStatementException('SELECT nope FROM t', 'unknown_column', 'Unknown column nope.', $error);

        self::assertSame($error, $exception->databaseError());
    }
}
