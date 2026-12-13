<?php

declare(strict_types=1);

namespace Tests\Unit\Exception\Constraint;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use ZtdQuery\Exception\Constraint\CheckViolationException;
use ZtdQuery\Exception\Database\DatabaseError;

#[CoversClass(CheckViolationException::class)]
#[UsesClass(DatabaseError::class)]
final class CheckViolationExceptionTest extends TestCase
{
    public function testGetMessageReturnsTheDatabaseMessage(): void
    {
        $refusal = new CheckViolationException('INSERT INTO t VALUES (-1)', 't', 't_chk_1', "Check constraint 't_chk_1' is violated.", 'HY000', 3819);

        self::assertSame("Check constraint 't_chk_1' is violated.", $refusal->getMessage());
    }

    public function testGetSqlReturnsTheRefusedStatement(): void
    {
        $refusal = new CheckViolationException('INSERT INTO t VALUES (-1)', 't', 't_chk_1', "Check constraint 't_chk_1' is violated.", 'HY000', 3819);

        self::assertSame('INSERT INTO t VALUES (-1)', $refusal->getSql());
    }

    public function testGetTableNameReturnsTheTable(): void
    {
        $refusal = new CheckViolationException('INSERT INTO t VALUES (-1)', 't', 't_chk_1', "Check constraint 't_chk_1' is violated.", 'HY000', 3819);

        self::assertSame('t', $refusal->getTableName());
    }

    public function testGetConstraintReturnsTheConstraint(): void
    {
        $refusal = new CheckViolationException('INSERT INTO t VALUES (-1)', 't', 't_chk_1', "Check constraint 't_chk_1' is violated.", 'HY000', 3819);

        self::assertSame('t_chk_1', $refusal->getConstraint());
    }

    public function testGetSqlStateReturnsTheSqlState(): void
    {
        $refusal = new CheckViolationException('INSERT INTO t VALUES (-1)', 't', 't_chk_1', "Check constraint 't_chk_1' is violated.", 'HY000', 3819);

        self::assertSame('HY000', $refusal->getSqlState());
    }

    public function testGetDriverErrorCodeReturnsTheCode(): void
    {
        $refusal = new CheckViolationException('INSERT INTO t VALUES (-1)', 't', 't_chk_1', "Check constraint 't_chk_1' is violated.", 'HY000', 3819);

        self::assertSame(3819, $refusal->getDriverErrorCode());
    }

    public function testGetDriverErrorCodeIsNullWhenTheDatabaseReportsNone(): void
    {
        $refusal = new CheckViolationException('UPDATE t SET a = -1', 't', 't_a_check', 'new row for relation "t" violates check constraint "t_a_check"', '23514');

        self::assertNull($refusal->getDriverErrorCode());
    }

    public function testDatabaseErrorCarriesWhatTheDatabaseReports(): void
    {
        $exception = new CheckViolationException('INSERT INTO t VALUES (0)', 't', 't_chk_1', "Check constraint 't_chk_1' is violated.", 'HY000', 3819);

        self::assertEquals(new DatabaseError('HY000', 3819, "Check constraint 't_chk_1' is violated."), $exception->databaseError());
    }

    public function testDatabaseErrorCarriesTheDetailLineAsTheDetail(): void
    {
        $exception = new CheckViolationException('INSERT INTO t VALUES (0)', 't', 'c', "new row for relation \"t\" violates check constraint \"c\"\nDETAIL:  Failing row contains (0).", '23514');

        self::assertEquals(
            new DatabaseError('23514', null, 'new row for relation "t" violates check constraint "c"', 'Failing row contains (0).'),
            $exception->databaseError(),
        );
    }
}
