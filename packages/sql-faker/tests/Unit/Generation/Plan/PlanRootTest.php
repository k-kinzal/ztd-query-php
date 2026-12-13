<?php

declare(strict_types=1);

namespace Tests\Unit\Generation\Plan;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SqlFaker\Generation\Plan\PlanRoot;
use SqlFaker\Generation\Plan\ProductionPattern;
use SqlFaker\Generation\Plan\RulePlan;

#[CoversClass(PlanRoot::class)]
#[UsesClass(ProductionPattern::class)]
#[UsesClass(RulePlan::class)]
final class PlanRootTest extends TestCase
{
    public function testPatternsMovesEachOccurrenceOfTheRequestedRule(): void
    {
        $first = ProductionPattern::containing('A');
        $second = ProductionPattern::containing('B');
        $other = ProductionPattern::containing('C');

        $patterns = (new PlanRoot('requested', 'rule'))->patterns(['requested' => [$first, $second], 'other' => [$other]], null);

        self::assertSame(['other' => [$other], 'rule' => [$first, $second]], $patterns);
    }

    public function testPatternsRequiresTheAlternativeTogetherWithEveryConditionAtTheFirstOccurrence(): void
    {
        $patterns = (new PlanRoot('requested', 'rule'))->patterns(
            ['requested' => [ProductionPattern::containing('A')], 'rule' => [ProductionPattern::containing('B'), ProductionPattern::containing('D')]],
            ProductionPattern::containing('C'),
        );

        self::assertArrayNotHasKey('requested', $patterns);
        self::assertCount(2, $patterns['rule']);
        self::assertTrue($patterns['rule'][0]->matches(['A', 'B', 'C']));
        self::assertFalse($patterns['rule'][0]->matches(['A', 'B']));
        self::assertFalse($patterns['rule'][0]->matches(['A', 'C']));
        self::assertFalse($patterns['rule'][0]->matches(['B', 'C']));
        self::assertTrue($patterns['rule'][1]->matches(['D']));
    }

    public function testPatternsKeepsThePatternsOfTheRuleWhenItIsTheRequestedOne(): void
    {
        $existing = ProductionPattern::containing('A');

        self::assertSame(['rule' => [$existing]], (new PlanRoot('rule', 'rule'))->patterns(['rule' => [$existing]], null));
    }

    public function testPatternsLeavesPatternsAloneWhenNothingDirectsEitherRule(): void
    {
        $other = ProductionPattern::containing('C');

        self::assertSame(['other' => [$other]], (new PlanRoot('requested', 'rule'))->patterns(['other' => [$other]], null));
    }

    public function testPatternsAddsOnlyTheAlternativeWhenTheRulesAreTheSame(): void
    {
        $existing = ProductionPattern::containing('A');

        $patterns = (new PlanRoot('rule', 'rule'))->patterns(['rule' => [$existing]], ProductionPattern::containing('B'));

        self::assertCount(1, $patterns['rule']);
        self::assertTrue($patterns['rule'][0]->matches(['A', 'B']));
        self::assertFalse($patterns['rule'][0]->matches(['A']));
    }

    public function testRecurringMovesAndCombinesThePatternOfTheRequestedRule(): void
    {
        $moved = ProductionPattern::containing('A');
        $root = new PlanRoot('requested', 'rule');

        self::assertSame(['rule' => $moved], $root->recurring(['requested' => $moved]));
        $combined = $root->recurring(['requested' => $moved, 'rule' => ProductionPattern::containing('B')]);
        self::assertSame(['rule'], array_keys($combined));
        self::assertTrue($combined['rule']->matches(['A', 'B']));
        self::assertFalse($combined['rule']->matches(['B']));
    }

    public function testRecurringLeavesPatternsAloneWhenThereIsNothingToMove(): void
    {
        $pattern = ProductionPattern::containing('A');

        self::assertSame(['rule' => $pattern], (new PlanRoot('rule', 'rule'))->recurring(['rule' => $pattern]));
        self::assertSame(['other' => $pattern], (new PlanRoot('requested', 'rule'))->recurring(['other' => $pattern]));
    }

    public function testRulesMovesTheScopedConditionsOfTheRequestedRule(): void
    {
        $scoped = new RulePlan(ProductionPattern::containing('A'));

        $rules = (new PlanRoot('requested', 'rule'))->rules(['requested' => $scoped]);

        self::assertSame(['rule'], array_keys($rules));
    }

    public function testRulesLeavesConditionsAloneWhenThereIsNothingToMove(): void
    {
        $scoped = new RulePlan(ProductionPattern::containing('A'));

        self::assertSame(['rule' => $scoped], (new PlanRoot('rule', 'rule'))->rules(['rule' => $scoped]));
        self::assertSame(['other' => $scoped], (new PlanRoot('requested', 'rule'))->rules(['other' => $scoped]));
    }
}
