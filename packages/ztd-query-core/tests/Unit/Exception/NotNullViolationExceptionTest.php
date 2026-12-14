<?php

declare(strict_types=1);

namespace Tests\Unit\Exception;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use ZtdQuery\Exception\NotNullViolationException;

#[CoversClass(NotNullViolationException::class)]
final class NotNullViolationExceptionTest extends TestCase
{
    public function testGetMessageReturnsFormattedMessage(): void
    {
        $exception = new NotNullViolationException(
            'INSERT INTO users (name) VALUES (NULL)',
            'users',
            'name'
        );

        self::assertSame("Column 'name' in table 'users' cannot be NULL.", $exception->getMessage());
    }

    public function testGetSqlReturnsOriginalSql(): void
    {
        $sql = 'INSERT INTO users (name) VALUES (NULL)';
        $exception = new NotNullViolationException($sql, 'users', 'name');

        self::assertSame($sql, $exception->getSql());
    }

    public function testGetTableNameReturnsTableName(): void
    {
        $exception = new NotNullViolationException('sql', 'users', 'name');

        self::assertSame('users', $exception->getTableName());
    }

    public function testGetColumnNameReturnsColumnName(): void
    {
        $exception = new NotNullViolationException('sql', 'users', 'name');

        self::assertSame('name', $exception->getColumnName());
    }

    public function testGetRowReturnsTheRowThatHoldsTheNull(): void
    {
        $exception = new NotNullViolationException('INSERT INTO t VALUES (1, NULL)', 't', 'name', ['id' => 1, 'name' => null]);

        self::assertSame(['id' => 1, 'name' => null], $exception->getRow());
    }

    public function testIsAlteredIsFalseForARowThatHoldsANull(): void
    {
        $exception = new NotNullViolationException('INSERT INTO t VALUES (1, NULL)', 't', 'name');

        self::assertFalse($exception->isAltered());
    }

    public function testIsAlteredIsTrueForAColumnMadeNotNullOverNulls(): void
    {
        $exception = new NotNullViolationException('ALTER TABLE t ALTER name SET NOT NULL', 't', 'name', [], true);

        self::assertTrue($exception->isAltered());
    }

    public function testIsOmittedTellsAColumnTheStatementLeftOutFromOneItWroteNullTo(): void
    {
        self::assertSame(
            [false, true],
            [(new NotNullViolationException('INSERT', 't', 'c'))->isOmitted(), (new NotNullViolationException('INSERT', 't', 'c', omitted: true))->isOmitted()],
        );
    }
}
