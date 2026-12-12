<?php

declare(strict_types=1);

namespace Tests\Unit\Shadow\Mutation\Table\Alter;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use ZtdQuery\Exception\InvalidStatementException;
use ZtdQuery\Platform\MySql\Schema\Create\CheckConstraints;
use ZtdQuery\Platform\MySql\Shadow\Mutation\Table\Alter\AlteredChecks;
use ZtdQuery\Platform\MySql\Sql\Analysis\MySqlStatementAnalyzer;
use ZtdQuery\Schema\CheckConstraint;

#[CoversClass(AlteredChecks::class)]
#[UsesClass(CheckConstraints::class)]
#[UsesClass(CheckConstraint::class)]
#[UsesClass(MySqlStatementAnalyzer::class)]
final class AlteredChecksTest extends TestCase
{
    public function testAfterColumnChangesDropsAConstraintWhoseOnlyColumnIsDropped(): void
    {
        $kept = new CheckConstraint('t_chk_2', 'b > 0');

        $checks = (new AlteredChecks())->afterColumnChanges([new CheckConstraint('t_chk_1', '`A` > 0'), $kept], ['a', 'b'], ['a'], [], 'ALTER TABLE t DROP COLUMN a');

        self::assertSame([$kept], $checks);
    }

    public function testAfterColumnChangesRefusesDroppingAColumnAConstraintReadsWithAnother(): void
    {
        $this->expectException(InvalidStatementException::class);
        $this->expectExceptionMessage("Check constraint 'both' uses column 'a', hence column cannot be dropped or renamed.");

        (new AlteredChecks())->afterColumnChanges([new CheckConstraint('both', 'a < b')], ['a', 'b'], ['a'], [], 'ALTER TABLE t DROP COLUMN a');
    }

    public function testAfterColumnChangesRefusesRenamingAColumnAConstraintReads(): void
    {
        $this->expectException(InvalidStatementException::class);
        $this->expectExceptionMessage("Check constraint 'pos' uses column 'a', hence column cannot be dropped or renamed.");

        (new AlteredChecks())->afterColumnChanges([new CheckConstraint('pos', 'a > 0')], ['a', 'b'], [], ['a' => 'c'], 'ALTER TABLE t RENAME COLUMN a TO c');
    }

    public function testAfterColumnChangesKeepsConstraintsAChangeInCaseOnlyOrToOtherColumnsLeaves(): void
    {
        $checks = [new CheckConstraint('pos', 'a > 0'), new CheckConstraint('neg', 'b < 0')];

        self::assertSame($checks, (new AlteredChecks())->afterColumnChanges($checks, ['a', 'b', 'c'], ['c'], ['a' => 'A'], 'ALTER TABLE t RENAME COLUMN a TO A, DROP COLUMN c'));
    }

    public function testDistinctKeepsConstraintsWithDifferentNames(): void
    {
        $checks = [new CheckConstraint('x', 'a > 0'), new CheckConstraint('y', 'a > 1')];

        self::assertSame($checks, (new AlteredChecks())->distinct($checks, 'CREATE TABLE t'));
    }

    public function testDistinctRefusesTwoConstraintsSharingAName(): void
    {
        $this->expectException(InvalidStatementException::class);
        $this->expectExceptionMessage("Duplicate check constraint name 'X'.");

        (new AlteredChecks())->distinct([new CheckConstraint('x', 'a > 0'), new CheckConstraint('X', 'a > 1')], 'CREATE TABLE t');
    }
}
