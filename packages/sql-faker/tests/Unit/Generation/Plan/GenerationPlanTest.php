<?php

declare (strict_types=1);

namespace Tests\Unit\Generation\Plan;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SqlFaker\Generation\Plan\GenerationPlan;
use SqlFaker\Generation\Plan\ProductionPattern;

#[CoversClass(GenerationPlan::class)]
#[UsesClass(ProductionPattern::class)]
#[UsesClass(\SqlFaker\Generation\Plan\RulePlan::class)]
#[UsesClass(\SqlFaker\Generation\Plan\PlanRoot::class)]
final class GenerationPlanTest extends TestCase
{
    public function testAllCoversTheGrammarWithoutProductionConstraints(): void
    {
        $plan = GenerationPlan::all();
        self::assertNull($plan->startRule());
        self::assertNull($plan->patternAt('statement', 0));
        self::assertSame(PHP_INT_MAX, $plan->maxDepth());
    }

    public function testFromRuleRestrictsTheGenerationRangeWithoutDirectingProductions(): void
    {
        $plan = GenerationPlan::fromRule('select_statement');
        self::assertSame('select_statement', $plan->startRule());
        self::assertNull($plan->patternAt('select_statement', 0));
    }

    public function testConstrainedDirectsEachRuleOccurrence(): void
    {
        $first = ProductionPattern::containing('CONSTRAINT');
        $second = ProductionPattern::containing('FOREIGN', 'KEY');
        $plan = GenerationPlan::constrained('create_table', ['constraint' => [$first, $second]]);
        self::assertSame('create_table', $plan->startRule());
        self::assertSame($first, $plan->patternAt('constraint', 0));
        self::assertSame($second, $plan->patternAt('constraint', 1));
        self::assertNull($plan->patternAt('constraint', 2));
        self::assertNull($plan->patternAt('unknown', 0));
    }

    public function testRootedAtMovesThePatternsOnTheRequestedRuleToTheRuleBegunAt(): void
    {
        $first = ProductionPattern::containing('table_element_list');
        $second = ProductionPattern::nonEmpty();
        $plan = GenerationPlan::constrained('create_table_stmt', ['create_table_stmt' => [$first, $second], 'other' => [$second]]);

        $rooted = $plan->rootedAt('create');

        self::assertSame('create', $rooted->startRule());
        self::assertSame($first, $rooted->patternAt('create', 0));
        self::assertSame($second, $rooted->patternAt('create', 1));
        self::assertNull($rooted->patternAt('create_table_stmt', 0));
        self::assertSame($second, $rooted->patternAt('other', 0));
        self::assertSame('create_table_stmt', $plan->startRule());
    }

    public function testRootedAtRequiresTheAlternativeTogetherWithTheMovedPatternAtTheFirstOccurrence(): void
    {
        $plan = GenerationPlan::constrained('create_table_stmt', ['create_table_stmt' => [ProductionPattern::containing('IF')]]);

        $pattern = $plan->rootedAt('create', ProductionPattern::containing('TABLE_SYM'))->patternAt('create', 0);

        self::assertNotNull($pattern);
        self::assertTrue($pattern->matches(['CREATE', 'TABLE_SYM', 'IF']));
        self::assertFalse($pattern->matches(['CREATE', 'TABLE_SYM']));
        self::assertFalse($pattern->matches(['CREATE', 'DATABASE', 'IF']));
    }

    public function testRootedAtCombinesWithPatternsAlreadyOnTheRuleBegunAt(): void
    {
        $plan = GenerationPlan::constrained('create_table_stmt', ['create' => [ProductionPattern::containing('IF')]]);

        $rooted = $plan->rootedAt('create', ProductionPattern::containing('TABLE_SYM'));
        $pattern = $rooted->patternAt('create', 0);

        self::assertNotNull($pattern);
        self::assertTrue($pattern->matches(['TABLE_SYM', 'IF']));
        self::assertFalse($pattern->matches(['TABLE_SYM']));
        self::assertFalse($pattern->matches(['IF']));
        self::assertNull($rooted->patternAt('create', 1));
    }

    public function testRootedAtTakesOnlyTheAlternativeWhenNothingDirectedTheRequestedRule(): void
    {
        $alternative = ProductionPattern::containing('TABLE_SYM');

        $rooted = GenerationPlan::fromRule('create_table_stmt')->rootedAt('create', $alternative);

        self::assertSame($alternative, $rooted->patternAt('create', 0));
        self::assertNull($rooted->patternAt('create', 1));
    }

    public function testRootedAtMovesRecurringPatternsAndScopedConditions(): void
    {
        $recurring = ProductionPattern::nonEmpty();
        $existing = ProductionPattern::containing('TABLE_SYM');
        $scoped = new \SqlFaker\Generation\Plan\RulePlan(ProductionPattern::containing('LIKE'));
        $plan = GenerationPlan::fromRule('create_table_stmt')
            ->withPatternForEveryOccurrence('create_table_stmt', $recurring)
            ->withRule('create_table_stmt', $scoped);

        $rooted = $plan->rootedAt('create');

        self::assertSame($recurring, $rooted->patternAt('create', 3));
        self::assertNull($rooted->patternAt('create_table_stmt', 3));
        self::assertArrayHasKey('create', $rooted->rules());
        self::assertArrayNotHasKey('create_table_stmt', $rooted->rules());

        $both = $plan->withPatternForEveryOccurrence('create', $existing)->rootedAt('create')->patternAt('create', 3);
        self::assertNotNull($both);
        self::assertTrue($both->matches(['TABLE_SYM']));
        self::assertFalse($both->matches([]));
        self::assertFalse($both->matches(['DATABASE']));
    }

    public function testRootedAtTheRequestedRuleWithoutAnAlternativeKeepsItsPatterns(): void
    {
        $pattern = ProductionPattern::nonEmpty();
        $plan = GenerationPlan::constrained('create', ['create' => [$pattern]]);

        $rooted = $plan->rootedAt('create');

        self::assertSame('create', $rooted->startRule());
        self::assertSame($pattern, $rooted->patternAt('create', 0));
    }

    public function testRootedAtTheRequestedRuleWithAnAlternativeDirectsItsFirstOccurrence(): void
    {
        $alternative = ProductionPattern::containing('TABLE_SYM');
        $plan = GenerationPlan::constrained('create', ['create' => [ProductionPattern::containing('IF')]]);

        $pattern = $plan->rootedAt('create', $alternative)->patternAt('create', 0);

        self::assertNotNull($pattern);
        self::assertTrue($pattern->matches(['TABLE_SYM', 'IF']));
        self::assertFalse($pattern->matches(['IF']));
    }

    public function testRootedAtGivesAPlanWithoutAStartRuleTheRule(): void
    {
        $pattern = ProductionPattern::nonEmpty();
        $plan = GenerationPlan::all()->withPatternForEveryOccurrence('create', $pattern);

        $rooted = $plan->rootedAt('create');

        self::assertSame('create', $rooted->startRule());
        self::assertSame($pattern, $rooted->patternAt('create', 2));
        self::assertNull($plan->startRule());
    }

    public function testWithPatternForEveryOccurrenceProducesANewPlanAndActsAsFallback(): void
    {
        $specific = ProductionPattern::exactly();
        $recurring = ProductionPattern::nonEmpty();
        $plan = GenerationPlan::constrained('insert', ['opt_values' => [$specific]]);
        $directed = $plan->withPatternForEveryOccurrence('opt_values', $recurring);
        self::assertNotSame($plan, $directed);
        self::assertNull($plan->patternAt('opt_values', 1));
        self::assertSame($specific, $directed->patternAt('opt_values', 0));
        self::assertSame($recurring, $directed->patternAt('opt_values', 1));
        self::assertSame($recurring, $directed->patternAt('opt_values', 100));
        self::assertNull($directed->patternAt('unknown', 0));
    }

    public function testWithPatternForEveryOccurrenceAccumulatesAcrossRules(): void
    {
        $values = ProductionPattern::nonEmpty();
        $columns = ProductionPattern::containing('IDENT');
        $plan = GenerationPlan::all()->withPatternForEveryOccurrence('opt_values', $values)->withPatternForEveryOccurrence('opt_columns', $columns);
        self::assertSame($values, $plan->patternAt('opt_values', 100));
        self::assertSame($columns, $plan->patternAt('opt_columns', 100));
    }

    public function testRequiringNonEmptyProducesANewPlan(): void
    {
        $plan = GenerationPlan::fromRule('statement');
        $required = $plan->requiringNonEmpty();
        self::assertNotSame($plan, $required);
        self::assertSame('statement', $required->startRule());
    }

    public function testRequiresNonEmptyAnswersWhatThePlanWasBuiltWith(): void
    {
        /** @param GenerationPlan<bool> $plan */
        $requiresNonEmpty = static fn (GenerationPlan $plan): bool => $plan->requiresNonEmpty();
        self::assertFalse($requiresNonEmpty(GenerationPlan::all()));
        self::assertFalse($requiresNonEmpty(GenerationPlan::fromRule('statement')));
        self::assertFalse($requiresNonEmpty(GenerationPlan::constrained('statement', ['statement' => [ProductionPattern::nonEmpty()]])));
        self::assertTrue($requiresNonEmpty(GenerationPlan::all()->requiringNonEmpty()));
    }

    public function testWithMaxDepthProducesANewPlanAndNormalizesItsLowerBound(): void
    {
        $plan = GenerationPlan::fromRule('statement');
        $limited = $plan->withMaxDepth(5);
        $minimum = $plan->withMaxDepth(0);
        self::assertNotSame($plan, $limited);
        self::assertSame(PHP_INT_MAX, $plan->maxDepth());
        self::assertSame(5, $limited->maxDepth());
        self::assertSame(1, $minimum->maxDepth());
    }

    public function testWithLexemesDirectsEachTerminalOccurrenceWithoutMutableState(): void
    {
        $plan = GenerationPlan::fromRule('statement')->withLexemes(['operator' => ['@@', '?|']]);
        self::assertSame('@@', $plan->lexemeAt('operator', 0));
        self::assertSame('?|', $plan->lexemeAt('operator', 1));
        self::assertNull($plan->lexemeAt('operator', 2));
        self::assertNull($plan->lexemeAt('unknown', 0));
    }

    public function testLexicalSelectsOneTargetWithParameters(): void
    {
        $plan = GenerationPlan::lexical('quoted_identifier', ['minLength' => 2, 'maxLength' => 8]);
        self::assertNull($plan->startRule());
        self::assertSame('quoted_identifier', $plan->lexicalTarget());
        self::assertSame(['minLength' => 2, 'maxLength' => 8], $plan->parameters());
    }

    public function testStartRuleAnswersNothingWhenTheWalkBeginsAtTheGrammarEntryPoint(): void
    {
        self::assertNull(GenerationPlan::all()->startRule());
    }

    public function testPatternAtPrefersTheOccurrenceNamedDirectly(): void
    {
        $named = ProductionPattern::containing('CONSTRAINT');
        $fallback = ProductionPattern::nonEmpty();
        $plan = GenerationPlan::constrained('create_table', ['constraint' => [$named]])->withPatternForEveryOccurrence('constraint', $fallback);
        self::assertSame($named, $plan->patternAt('constraint', 0));
        self::assertSame($fallback, $plan->patternAt('constraint', 1));
    }

    public function testLexemeAtAnswersNothingForATerminalThePlanDoesNotDirect(): void
    {
        self::assertNull(GenerationPlan::all()->lexemeAt('IDENT', 0));
    }

    public function testLexicalTargetAnswersNothingWhenTheGrammarIsWalked(): void
    {
        self::assertNull(GenerationPlan::all()->lexicalTarget());
    }

    public function testParametersAnswerNothingWhenTheGrammarIsWalked(): void
    {
        self::assertSame([], GenerationPlan::all()->parameters());
    }

    public function testMaxDepthIsUnboundedUntilTheCallerBoundsIt(): void
    {
        self::assertSame(PHP_INT_MAX, GenerationPlan::all()->maxDepth());
    }

    public function testWithStepBudgetPreservesPolicyAcrossEveryRefinement(): void
    {
        $original = GenerationPlan::fromRule('stmt');
        $bounded = $original->withStepBudget()->requiringNonEmpty()->withLexemes(['TOKEN' => ['literal']])->withMaxDepth(2)->withPatternForEveryOccurrence('stmt', ProductionPattern::exactly('TOKEN'));
        self::assertFalse($original->usesStepBudget());
        self::assertTrue($bounded->usesStepBudget());
        self::assertSame('stmt', $bounded->startRule());
        self::assertSame('literal', $bounded->lexemeAt('TOKEN', 0));
        self::assertSame(2, $bounded->maxDepth());
        self::assertNotNull($bounded->patternAt('stmt', 0));
    }

    public function testUsesStepBudgetDefaultsToFalse(): void
    {
        self::assertFalse(GenerationPlan::all()->usesStepBudget());
        self::assertFalse(GenerationPlan::lexical('identifier', [])->usesStepBudget());
    }

    public function testStatementBoundsTheWalkAtTheRuleItIsGrownFrom(): void
    {
        $plan = GenerationPlan::statement('select_stmt', 12);
        self::assertSame('select_stmt', $plan->startRule());
        self::assertSame(12, $plan->maxDepth());
    }

    public function testStatementWalksTheWholeGrammarWhenNoRuleIsNamed(): void
    {
        self::assertNull(GenerationPlan::statement(null, 12)->startRule());
    }

    public function testWithExpansionBudgetPreservesTheOtherConstraints(): void
    {
        $base = GenerationPlan::all()->withMaxDepth(7);
        $plan = $base->withExpansionBudget(300)->requiringNonEmpty()->withCandidateKeys(['T' => ['candidate']]);
        self::assertNull($base->expansionBudget());
        self::assertSame(300, $plan->expansionBudget());
        self::assertSame(7, $plan->maxDepth());
    }

    /**
     * @return list<array{GenerationPlan<bool>}>
     */

    public static function providerRefinedPlans(): array
    {
        $base = GenerationPlan::constrained('stmt', ['stmt' => [ProductionPattern::at(1)]])->withLexemes(['T' => ['name']])->withCandidateKeys(['T' => ['candidate']]);
        return [
            [$base->requiringNonEmpty()],
            [$base->withMaxDepth(7)],
            [$base->withExpansionBudget(9)],
            [$base->withStepBudget()],
            [$base->withLexemes(['T' => ['name']])],
            [$base->withPatternForEveryOccurrence('tail', ProductionPattern::exactly())],
        ];
    }

    /**
     * @param GenerationPlan<bool> $plan
     */
    #[DataProvider('providerRefinedPlans')]

    public function testWithCandidateKeysPreservesExplicitInstructionsAcrossRefinements(GenerationPlan $plan): void
    {
        self::assertSame('stmt', $plan->startRule());
        self::assertEquals(ProductionPattern::at(1), $plan->patternAt('stmt', 0));
        self::assertSame('name', $plan->lexemeAt('T', 0));
        self::assertSame('candidate', $plan->candidateKeyAt('T', 0));
    }

    public function testCandidateKeyAtDistinguishesPinnedAndUnspecifiedOccurrences(): void
    {
        self::assertNull(GenerationPlan::all()->candidateKeyAt('T', 0));
        $plan = GenerationPlan::all()->withCandidateKeys(['T' => ['one', 'two']]);
        self::assertSame('one', $plan->candidateKeyAt('T', 0));
        self::assertSame('two', $plan->candidateKeyAt('T', 1));
        self::assertNull($plan->candidateKeyAt('T', 2));
        self::assertNull($plan->candidateKeyAt('U', 0));
    }

    public function testExpansionBudgetIsOptionalForExistingPlans(): void
    {
        self::assertNull(GenerationPlan::all()->expansionBudget());
    }

    public function testHasRemainingPatternsRetainsRecurringConstraintsAfterExplicitOccurrences(): void
    {
        $plan = GenerationPlan::constrained('root', ['leaf' => [ProductionPattern::at(0), ProductionPattern::at(1)]]);
        self::assertTrue($plan->hasRemainingPatterns([]));
        self::assertTrue($plan->hasRemainingPatterns(['leaf' => 1]));
        self::assertFalse($plan->hasRemainingPatterns(['leaf' => 2]));
        self::assertTrue($plan->withPatternForEveryOccurrence('leaf', ProductionPattern::at(0))->hasRemainingPatterns(['leaf' => 2]));
        self::assertFalse(GenerationPlan::all()->hasRemainingPatterns([]));
    }

    public function testPatternStateCapsOnlyEquivalentFutureOccurrenceCounters(): void
    {
        $plan = GenerationPlan::constrained('root', ['leaf' => [ProductionPattern::at(0), ProductionPattern::at(1)]])->withPatternForEveryOccurrence('other', ProductionPattern::at(0));
        self::assertSame(['leaf' => 0, 'other' => 0], $plan->patternState([]));
        self::assertSame(['leaf' => 1, 'other' => 0], $plan->patternState(['leaf' => 1, 'other' => 8, 'unused' => 4]));
        self::assertSame(['leaf' => 2, 'other' => 0], $plan->patternState(['leaf' => 8]));
    }
    public function testWithRuleConditionsSurviveEveryImmutableModifier(): void
    {
        $rules = \SqlFaker\Generation\Plan\RulePlan::any();
        $original = GenerationPlan::fromRule('stmt');
        $plan = $original->withRule('name', $rules)->requiringNonEmpty()->withMaxDepth(3)
            ->withExpansionBudget(50)->withStepBudget()->withLexemes(['ID' => ['users']])
            ->withCandidateKeys(['ID' => ['key']])->withPatternForEveryOccurrence('stmt', ProductionPattern::nonEmpty());
        self::assertSame([], $original->rules());
        self::assertSame(['name' => $rules], $plan->rules());
    }


    public function testRulesExposeMergedConditionsWithoutMutatingTheOriginal(): void
    {
        $original = GenerationPlan::all()->withRule('stmt', \SqlFaker\Generation\Plan\RulePlan::any()->allowing(ProductionPattern::containing('SELECT')));
        $refined = $original->withRule('stmt', \SqlFaker\Generation\Plan\RulePlan::any()->allowing(ProductionPattern::excluding(ProductionPattern::containing('WITH'))));
        self::assertTrue($original->rules()['stmt']->pattern?->matches(['WITH', 'SELECT']));
        self::assertFalse($refined->rules()['stmt']->pattern?->matches(['WITH', 'SELECT']));
        self::assertTrue($refined->rules()['stmt']->pattern->matches(['SELECT']));
    }


    public function testRefineCanClearOptionalInstructionsWhilePreservingOtherSettings(): void
    {
        $original = GenerationPlan::statement('stmt', 5)->withRule('name', \SqlFaker\Generation\Plan\RulePlan::any())
            ->withLexemes(['ID' => ['users']])->withCandidateKeys(['ID' => ['key']])->withStepBudget();
        $refined = $original->refine(lexemes: [], candidateKeys: [], rules: [], reserveSteps: false);
        self::assertSame('stmt', $refined->startRule());
        self::assertSame(5, $refined->maxDepth());
        self::assertNull($refined->lexemeAt('ID', 0));
        self::assertNull($refined->candidateKeyAt('ID', 0));
        self::assertSame([], $refined->rules());
        self::assertFalse($refined->usesStepBudget());
        self::assertSame('users', $original->lexemeAt('ID', 0));
        self::assertTrue($original->usesStepBudget());
    }


    public function testWithExpansionBudgetReplacesThePreviousBudgetWithoutChangingTheOriginal(): void
    {
        $original = GenerationPlan::fromRule('stmt')->withExpansionBudget(10);
        self::assertSame(30, $original->withExpansionBudget(30)->expansionBudget());
        self::assertSame(5, $original->withExpansionBudget(5)->expansionBudget());
        self::assertSame(10, $original->expansionBudget());
    }

}
