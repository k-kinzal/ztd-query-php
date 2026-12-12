<?php

declare(strict_types=1);

namespace Tests\Unit\Exception;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use ZtdQuery\Exception\InvalidStatementException;

#[CoversClass(InvalidStatementException::class)]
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
}
