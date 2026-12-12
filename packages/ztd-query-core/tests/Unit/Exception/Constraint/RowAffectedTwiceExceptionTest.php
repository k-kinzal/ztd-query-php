<?php

declare(strict_types=1);

namespace Tests\Unit\Exception\Constraint;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use ZtdQuery\Exception\Constraint\RowAffectedTwiceException;

#[CoversClass(RowAffectedTwiceException::class)]
final class RowAffectedTwiceExceptionTest extends TestCase
{
    public function testCarriesTheMessagePostgreSqlGives(): void
    {
        $exception = new RowAffectedTwiceException('INSERT INTO t VALUES (1), (1) ON CONFLICT (id) DO UPDATE SET n = 1', 't');

        self::assertSame('ON CONFLICT DO UPDATE command cannot affect row a second time', $exception->getMessage());
    }

    public function testGetSqlReturnsTheRefusedStatement(): void
    {
        $exception = new RowAffectedTwiceException('INSERT INTO t VALUES (1), (1) ON CONFLICT (id) DO UPDATE SET n = 1', 't');

        self::assertSame('INSERT INTO t VALUES (1), (1) ON CONFLICT (id) DO UPDATE SET n = 1', $exception->getSql());
    }

    public function testGetTableNameReturnsTheTableTheRowBelongsTo(): void
    {
        $exception = new RowAffectedTwiceException('INSERT INTO t VALUES (1), (1) ON CONFLICT (id) DO UPDATE SET n = 1', 't');

        self::assertSame('t', $exception->getTableName());
    }
}
