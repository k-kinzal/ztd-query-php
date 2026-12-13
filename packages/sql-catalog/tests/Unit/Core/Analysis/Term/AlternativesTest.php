<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Analysis\Term;

use Deriver\Deriver\Evaluator\Term;
use Deriver\Deriver\Evaluator\TermKind;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SqlCatalog\Core\Analysis\Term\Alternatives;

#[CoversClass(Alternatives::class)]
final class AlternativesTest extends TestCase
{
    public function testExpandPairsTwoChoicesMadeByTheSameCondition(): void
    {
        $choice = static fn (string $yes, string $no): Term => new Term(TermKind::Choice, operands: [
            new Term(TermKind::Alternative, operands: [Term::constant($yes)], attributes: ['guard:flag' => true]),
            new Term(TermKind::Alternative, operands: [Term::constant($no)], attributes: ['guard:flag' => false]),
        ]);
        $value = Term::array(['sql' => $choice('SELECT * FROM a', 'SELECT * FROM b'), 'value' => $choice('a', 'b')]);

        $rows = (new Alternatives())->expand($value, [], 10);

        self::assertNotNull($rows);
        self::assertCount(2, $rows);
        self::assertSame(['flag' => true], $rows[0][0]);
        self::assertSame(['sql' => 'SELECT * FROM a', 'value' => 'a'], $rows[0][1]->native());
        self::assertSame(['flag' => false], $rows[1][0]);
        self::assertSame(['sql' => 'SELECT * FROM b', 'value' => 'b'], $rows[1][1]->native());
    }

    public function testExpandCrossesChoicesMadeByDifferentConditions(): void
    {
        $choice = static fn (string $guard, string $yes, string $no): Term => new Term(TermKind::Choice, operands: [
            new Term(TermKind::Alternative, operands: [Term::constant($yes)], attributes: ['guard:' . $guard => true]),
            new Term(TermKind::Alternative, operands: [Term::constant($no)], attributes: ['guard:' . $guard => false]),
        ]);
        $value = Term::array([$choice('a', 'A', 'a'), $choice('b', 'B', 'b')]);

        $rows = (new Alternatives())->expand($value, [], 10);

        self::assertNotNull($rows);
        self::assertSame([['A', 'B'], ['A', 'b'], ['a', 'B'], ['a', 'b']], [$rows[0][1]->native(), $rows[1][1]->native(), $rows[2][1]->native(), $rows[3][1]->native()]);
        self::assertSame([['a' => true, 'b' => true], ['a' => true, 'b' => false], ['a' => false, 'b' => true], ['a' => false, 'b' => false]], array_column($rows, 0));
    }

    public function testExpandKeepsOnlyTheAlternativesAgreeingWithTheSelectionsMade(): void
    {
        $choice = new Term(TermKind::Choice, operands: [
            new Term(TermKind::Alternative, operands: [Term::constant('yes')], attributes: ['guard:flag' => true]),
            new Term(TermKind::Alternative, operands: [Term::constant('no')], attributes: ['guard:flag' => false]),
        ]);

        $rows = (new Alternatives())->expand($choice, ['flag' => false, 'other' => 1], 10);

        self::assertNotNull($rows);
        self::assertCount(1, $rows);
        self::assertSame(['flag' => false, 'other' => 1], $rows[0][0]);
        self::assertSame('no', $rows[0][1]->literal);
    }

    public function testExpandOfAValueWithoutChoicesIsTheValue(): void
    {
        $value = Term::fromNative(['SELECT 1', [1, 2]]);

        self::assertSame([[['flag' => true], $value]], (new Alternatives())->expand($value, ['flag' => true], 1));
    }

    public function testExpandGivesUpBeyondTheLimit(): void
    {
        $choice = static fn (string $guard): Term => new Term(TermKind::Choice, operands: [
            new Term(TermKind::Alternative, operands: [Term::constant(1)], attributes: ['guard:' . $guard => true]),
            new Term(TermKind::Alternative, operands: [Term::constant(2)], attributes: ['guard:' . $guard => false]),
        ]);

        self::assertNull((new Alternatives())->expand(Term::array([$choice('a'), $choice('b')]), [], 3));
        self::assertNull((new Alternatives())->expand(Term::array(['nested' => Term::array([$choice('a'), $choice('b')])]), [], 3));
        self::assertCount(4, (new Alternatives())->expand(Term::array([$choice('a'), $choice('b')]), [], 4) ?? []);
    }

    public function testExpandWithCollapseKeepsAChoiceBetweenPlainValuesWhole(): void
    {
        $choice = new Term(TermKind::Choice, operands: [Term::constant('SELECT 1'), Term::constant('SELECT 2')]);
        $value = Term::array(['sql' => $choice]);

        $rows = (new Alternatives(collapse: true))->expand($value, [], 1);

        self::assertSame([[[], $value]], $rows);
    }

    public function testExpandWithCollapseStillSplitsAChoiceBetweenArrays(): void
    {
        $choice = new Term(TermKind::Choice, operands: [Term::fromNative([1]), Term::fromNative([2])]);

        $rows = (new Alternatives(collapse: true))->expand($choice, [], 5);

        self::assertNotNull($rows);
        self::assertSame([[1], [2]], [$rows[0][1]->native(), $rows[1][1]->native()]);
    }

    public function testChooseReadsTheOptionsOfAChoice(): void
    {
        $choice = new Term(TermKind::Choice, operands: [
            Term::constant('plain'),
            new Term(TermKind::Alternative, operands: [Term::constant('guarded')], attributes: ['guard:flag' => true]),
            new Term(TermKind::Alternative, attributes: ['guard:flag' => false]),
        ]);

        $rows = (new Alternatives())->choose($choice, [], 10);

        self::assertNotNull($rows);
        self::assertSame([[], ['flag' => true], ['flag' => false]], array_column($rows, 0));
        self::assertSame(['plain', 'guarded', null], [$rows[0][1]->literal, $rows[1][1]->literal, $rows[2][1]->literal]);
    }

    public function testChooseReadsASingleAlternative(): void
    {
        $alternative = new Term(TermKind::Alternative, operands: [Term::constant('only')], attributes: ['guard:flag' => true, 'note' => 'x']);

        $rows = (new Alternatives())->choose($alternative, [], 10);

        self::assertNotNull($rows);
        self::assertCount(1, $rows);
        self::assertSame(['flag' => true], $rows[0][0]);
        self::assertSame('only', $rows[0][1]->literal);
        self::assertSame([], (new Alternatives())->choose($alternative, ['flag' => false], 10));
    }

    public function testChooseGivesUpBeyondTheLimit(): void
    {
        $choice = new Term(TermKind::Choice, operands: [Term::constant(1), Term::constant(2), Term::constant(3)]);

        self::assertNull((new Alternatives())->choose($choice, [], 2));
    }

    public function testChooseGivesUpWhenAnOptionHasTooManyAlternatives(): void
    {
        $choice = static fn (string $guard): Term => new Term(TermKind::Choice, operands: [
            new Term(TermKind::Alternative, operands: [Term::constant(1)], attributes: ['guard:' . $guard => true]),
            new Term(TermKind::Alternative, operands: [Term::constant(2)], attributes: ['guard:' . $guard => false]),
        ]);
        $outer = new Term(TermKind::Choice, operands: [Term::array([$choice('a'), $choice('b')])]);

        self::assertNull((new Alternatives())->choose($outer, [], 3));
        self::assertCount(4, (new Alternatives())->choose($outer, [], 4) ?? []);
    }

    /**
     * @param array<string, scalar|null> $left
     * @param array<string, scalar|null> $right
     * @param array<string, scalar|null>|null $expected
     */
    #[DataProvider('providerMerge')]
    public function testMergeJoinsSelectionsThatAgree(array $left, array $right, ?array $expected): void
    {
        self::assertSame($expected, (new Alternatives())->merge($left, $right));
    }

    /**
     * @return array<string, array{array<string, scalar|null>, array<string, scalar|null>, array<string, scalar|null>|null}>
     */
    public static function providerMerge(): array
    {
        return [
            'disjoint' => [['a' => true], ['b' => 1], ['a' => true, 'b' => 1]],
            'the same selection' => [['a' => true], ['a' => true], ['a' => true]],
            'a disagreement' => [['a' => true], ['a' => false], null],
            'a disagreement of type' => [['a' => 1], ['a' => '1'], null],
            'nothing on the right' => [['a' => null], [], ['a' => null]],
        ];
    }

    #[DataProvider('providerChoiceFree')]
    public function testChoiceFreeTellsWhetherAnythingIsLeftToSplit(bool $collapse, Term $term, bool $expected): void
    {
        self::assertSame($expected, (new Alternatives($collapse))->choiceFree($term));
    }

    /**
     * @return array<string, array{bool, Term, bool}>
     */
    public static function providerChoiceFree(): array
    {
        $scalars = new Term(TermKind::Choice, operands: [Term::constant(1), Term::constant(2)]);
        $arrays = new Term(TermKind::Choice, operands: [Term::fromNative([1]), Term::fromNative([2])]);

        return [
            'a constant' => [false, Term::constant(1), true],
            'an array of constants' => [false, Term::fromNative([1, [2]]), true],
            'a choice' => [false, $scalars, false],
            'a nested choice' => [false, Term::array(['x' => Term::array([$scalars])]), false],
            'a choice of scalars when collapsing' => [true, Term::array([$scalars]), true],
            'a choice of arrays when collapsing' => [true, Term::array([$arrays]), false],
        ];
    }

    public function testChoiceFreeAnswersTheSameForTheSameTermAgain(): void
    {
        $alternatives = new Alternatives();
        $term = Term::array([new Term(TermKind::Choice, operands: [Term::constant(1), Term::constant(2)])]);

        self::assertFalse($alternatives->choiceFree($term));
        self::assertFalse($alternatives->choiceFree($term));
    }

    #[DataProvider('providerScalarChoice')]
    public function testScalarChoiceAcceptsOnlyValuesNeverReadAsStructure(Term $choice, bool $expected): void
    {
        self::assertSame($expected, (new Alternatives())->scalarChoice($choice));
    }

    /**
     * @return array<string, array{Term, bool}>
     */
    public static function providerScalarChoice(): array
    {
        $alternative = static fn (Term $value): Term => new Term(TermKind::Alternative, operands: [$value], attributes: ['guard:a' => true]);

        return [
            'constants' => [new Term(TermKind::Choice, operands: [Term::constant(1), $alternative(Term::constant('x'))]), true],
            'a concatenation' => [new Term(TermKind::Choice, operands: [new Term(TermKind::Concat, operands: [Term::constant('a')])]), true],
            'a nested choice of constants' => [new Term(TermKind::Choice, operands: [new Term(TermKind::Choice, operands: [Term::constant(1)])]), true],
            'an array' => [new Term(TermKind::Choice, operands: [Term::constant(1), Term::fromNative([1])]), false],
            'an object' => [new Term(TermKind::Choice, operands: [$alternative(new Term(TermKind::Object, 'o'))]), false],
            'a closure' => [new Term(TermKind::Choice, operands: [new Term(TermKind::Closure)]), false],
            'an alternative without a value' => [new Term(TermKind::Choice, operands: [new Term(TermKind::Alternative)]), false],
            'a nested choice of arrays' => [new Term(TermKind::Choice, operands: [new Term(TermKind::Choice, operands: [Term::fromNative([1])])]), false],
        ];
    }

    public function testGuardsReadTheSelectionsWithoutThePrefix(): void
    {
        $alternative = new Term(TermKind::Alternative, operands: [Term::constant(1)], attributes: ['guard:source:f:input:flag' => true, 'guard:n' => 2, 'reason' => 'BRANCH']);

        self::assertSame(['source:f:input:flag' => true, 'n' => 2], Alternatives::guards($alternative));
        self::assertSame([], Alternatives::guards(Term::constant(1)));
    }
}
