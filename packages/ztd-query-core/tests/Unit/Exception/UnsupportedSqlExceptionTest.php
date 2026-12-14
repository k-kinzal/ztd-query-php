<?php

declare(strict_types=1);

namespace Tests\Unit\Exception;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use ZtdQuery\Exception\UnsupportedSqlException;

#[CoversClass(UnsupportedSqlException::class)]
final class UnsupportedSqlExceptionTest extends TestCase
{
    public function testGetMessageReturnsFormattedMessage(): void
    {
        $exception = new UnsupportedSqlException(
            'GRANT SELECT ON users TO admin',
            'DCL'
        );

        self::assertSame('ZTD Write Protection: DCL SQL statement.', $exception->getMessage());
    }

    public function testGetMessageWithDefaultCategory(): void
    {
        $exception = new UnsupportedSqlException('SOME UNSUPPORTED SQL');

        self::assertSame('ZTD Write Protection: Unsupported SQL statement.', $exception->getMessage());
    }

    public function testGetSqlReturnsOriginalSql(): void
    {
        $sql = 'GRANT SELECT ON users TO admin';
        $exception = new UnsupportedSqlException($sql, 'DCL');

        self::assertSame($sql, $exception->getSql());
    }

    public function testGetCategoryReturnsCategory(): void
    {
        $exception = new UnsupportedSqlException('sql', 'DCL');

        self::assertSame('DCL', $exception->getCategory());
    }

    public function testGetCategoryReturnsDefaultCategory(): void
    {
        $exception = new UnsupportedSqlException('sql');

        self::assertSame('Unsupported', $exception->getCategory());
    }

    public function testNotSimulatedRefusesTheStatementForItsKindByDefault(): void
    {
        $exception = UnsupportedSqlException::notSimulated('GRANT SELECT ON users TO admin');

        self::assertSame('GRANT SELECT ON users TO admin', $exception->getSql());
        self::assertSame('Statement type not supported', $exception->getCategory());
        self::assertSame('ZTD Write Protection: Statement type not supported SQL statement.', $exception->getMessage());
        self::assertTrue($exception->isNotSimulated());
    }

    public function testNotSimulatedKeepsTheCategoryGiven(): void
    {
        $exception = UnsupportedSqlException::notSimulated("LOAD DATA INFILE '/tmp/a' INTO TABLE t", 'LOAD DATA without LOCAL cannot be simulated');

        self::assertSame('LOAD DATA without LOCAL cannot be simulated', $exception->getCategory());
        self::assertTrue($exception->isNotSimulated());
    }

    public function testIsNotSimulatedIsFalseForARefusalMadeOtherwise(): void
    {
        self::assertFalse((new UnsupportedSqlException('SELECT 1; SELECT 2', 'Multi-statement'))->isNotSimulated());
        self::assertFalse((new UnsupportedSqlException('SELECT', 'Empty or unparseable'))->isNotSimulated());
        self::assertFalse((new UnsupportedSqlException('INSERT INTO t SELECT 1', 'Statement type not supported by transformer'))->isNotSimulated());
        self::assertFalse((new UnsupportedSqlException('sql'))->isNotSimulated());
    }
}
