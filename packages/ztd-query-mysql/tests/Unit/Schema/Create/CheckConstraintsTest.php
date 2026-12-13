<?php

declare(strict_types=1);

namespace Tests\Unit\Schema\Create;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use ZtdQuery\Platform\MySql\Schema\Create\CheckConstraints;
use ZtdQuery\Platform\MySql\Sql\Analysis\MySqlStatementAnalyzer;
use ZtdQuery\Schema\CheckConstraint;

#[CoversClass(CheckConstraints::class)]
#[UsesClass(CheckConstraint::class)]
#[UsesClass(MySqlStatementAnalyzer::class)]
final class CheckConstraintsTest extends TestCase
{
    public function testOfNamesTheUnnamedConstraintsInDeclarationOrderAsMySqlDoes(): void
    {
        $statement = (new MySqlStatementAnalyzer())->analyze('CREATE TABLE t (a INT CHECK (a > 0), b INT, CONSTRAINT mid CHECK (b > 0), CHECK (a < b) NOT ENFORCED)');
        self::assertNotNull($statement);

        $checks = (new CheckConstraints())->of($statement->declarations()[0]);

        self::assertSame(['t_chk_1', 'mid', 't_chk_2'], array_map(static fn (CheckConstraint $check): ?string => $check->name, $checks));
        self::assertSame(['a > 0', 'b > 0', 'a < b'], array_map(static fn (CheckConstraint $check): string => $check->expression, $checks));
        self::assertSame([true, true, false], array_map(static fn (CheckConstraint $check): bool => $check->enforced, $checks));
    }

    public function testColumnsAnswersEachColumnAConditionNamesOnce(): void
    {
        self::assertSame(['a', 'B', 'c'], (new CheckConstraints())->columns("`a` > 0 AND B IN ('x', 'y') AND lower(a) IS NOT NULL AND t.c IS NULL"));
    }

    public function testColumnsIsEmptyForAConditionItCannotRead(): void
    {
        self::assertSame([], (new CheckConstraints())->columns('a >'));
    }

    #[TestWith(['AND_SYM', true])]
    #[TestWith(['NULL_SYM', true])]
    #[TestWith(['IDENT', false])]
    #[TestWith(['IDENT_QUOTED', false])]
    #[TestWith(['STATUS_SYM', false])]
    public function testIsKeywordAnswersWhetherATokenIsAnOperatorOrALiteral(string $token, bool $expected): void
    {
        self::assertSame($expected, CheckConstraints::isKeyword($token));
    }

    #[TestWith(['`a``b`', 'a`b'])]
    #[TestWith(['"a"', 'a'])]
    #[TestWith(['a', 'a'])]
    #[TestWith(['`', '`'])]
    public function testUnquotedRemovesTheQuotesAroundAName(string $text, string $expected): void
    {
        self::assertSame($expected, CheckConstraints::unquoted($text));
    }

    public function testOfDoesNotSkipANumberADeclaredNameTakes(): void
    {
        $statement = (new MySqlStatementAnalyzer())->analyze('CREATE TABLE t (a INT, CONSTRAINT t_chk_1 CHECK (a > 0), CHECK (a < 9))');
        self::assertNotNull($statement);

        $checks = (new CheckConstraints())->of($statement->declarations()[0]);

        self::assertSame(['t_chk_1', 't_chk_1'], array_map(static fn (CheckConstraint $check): ?string => $check->name, $checks));
    }

    public function testDuplicateNameAnswersTheLaterOfTwoNamesThatDifferOnlyInCase(): void
    {
        self::assertSame('X', CheckConstraints::duplicateName([new CheckConstraint('x', 'a > 0'), new CheckConstraint('y', 'a > 1'), new CheckConstraint('X', 'a > 2')]));
        self::assertNull(CheckConstraints::duplicateName([new CheckConstraint('x', 'a > 0'), new CheckConstraint('y', 'a > 1')]));
    }

    public function testCopiedRenamesEachConstraintAfterTheNewTableInTheOrderOfTheNames(): void
    {
        $copied = CheckConstraints::copied([new CheckConstraint('zz', 'a <> 1'), new CheckConstraint('aa', 'a <> 2'), new CheckConstraint('B', 'a <> 3', false)], 't2');

        self::assertSame(['t2_chk_1', 't2_chk_2', 't2_chk_3'], array_map(static fn (CheckConstraint $check): ?string => $check->name, $copied));
        self::assertSame(['a <> 2', 'a <> 3', 'a <> 1'], array_map(static fn (CheckConstraint $check): string => $check->expression, $copied));
        self::assertSame([true, false, true], array_map(static fn (CheckConstraint $check): bool => $check->enforced, $copied));
    }

    public function testRenamedWithTableRenamesTheNamesThatBeginWithTheTableNameInTheSameCase(): void
    {
        $renamed = CheckConstraints::renamedWithTable([new CheckConstraint('t_chk_1', 'a > 0'), new CheckConstraint('t_chk_x', 'a < 9', false), new CheckConstraint('T_CHK_5', 'a <> 5'), new CheckConstraint('other', 'a <> 6')], 't', 'u');

        self::assertSame(['u_chk_1', 'u_chk_x', 'T_CHK_5', 'other'], array_map(static fn (CheckConstraint $check): ?string => $check->name, $renamed));
        self::assertFalse($renamed[1]->enforced);
    }
}
