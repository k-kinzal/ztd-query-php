<?php

declare(strict_types=1);

namespace Tests\Unit\Rewrite;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use Tests\Fake\FakeCheckDialect;
use ZtdQuery\Exception\Constraint\CheckViolationException;
use ZtdQuery\Schema\CheckConstraint;

#[CoversNothing]
final class CheckConstraintDialectTest extends TestCase
{
    public function testCheckQueryAsksAboutTheConstraintsByKey(): void
    {
        $dialect = new FakeCheckDialect();

        self::assertSame('PROBE t 0,2', $dialect->checkQuery('t', [0 => new CheckConstraint('a', 'x > 0'), 2 => new CheckConstraint('b', 'x < 9')]));
    }

    public function testCheckViolationIsTheRefusalTheDatabaseGives(): void
    {
        $refusal = (new FakeCheckDialect())->checkViolation('INSERT', 't', new CheckConstraint('a', 'x > 0'), false);

        self::assertInstanceOf(CheckViolationException::class, $refusal);
        self::assertSame('broken a', $refusal->getMessage());
    }

    public function testFailingRowQueryIsNullWhereTheRefusalDoesNotDescribeTheRow(): void
    {
        self::assertNull((new FakeCheckDialect())->failingRowQuery('t', ['x']));
    }
}
