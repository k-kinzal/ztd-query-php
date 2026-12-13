<?php

declare(strict_types=1);

namespace Tests\Unit\MySql\Generation;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SqlFaker\Generation\Plan\GenerationPlan;
use SqlFaker\Generation\Plan\ProductionPattern;
use SqlFaker\Generation\Plan\RulePlan;
use SqlFaker\Grammar\Model\Grammar;
use SqlFaker\Grammar\Model\NonTerminal;
use SqlFaker\Grammar\Model\Production;
use SqlFaker\Grammar\Model\ProductionRule;
use SqlFaker\Grammar\Model\Terminal;
use SqlFaker\Grammar\Resource\SqlVersion;
use SqlFaker\Grammar\Resource\SqlVersionRegistry;
use SqlFaker\MySql\Generation\StartRuleResolver;
use SqlFaker\MySql\Grammar\MySqlGrammar;

#[CoversClass(StartRuleResolver::class)]
#[UsesClass(Grammar::class)]
#[CoversClass(ProductionRule::class)]
#[CoversClass(Production::class)]
#[CoversClass(Terminal::class)]
#[CoversClass(NonTerminal::class)]
#[UsesClass(SqlVersion::class)]
#[UsesClass(SqlVersionRegistry::class)]
#[UsesClass(MySqlGrammar::class)]
#[UsesClass(GenerationPlan::class)]
#[UsesClass(ProductionPattern::class)]
#[UsesClass(RulePlan::class)]
final class StartRuleResolverTest extends TestCase
{
    public function testStartSymbolForTakesARuleThisReleaseDeclaresAsItStands(): void
    {
        $grammar = MySqlGrammar::load('mysql-8.4.7');

        self::assertSame('select_stmt', (new StartRuleResolver($grammar))->startSymbolFor('select_stmt'));
    }

    public function testStartSymbolForFallsBackToTheEntryPointOfTheReleaseItWasAskedOf(): void
    {
        $grammar = new Grammar('start', ['start' => new ProductionRule('start', [new Production([new Terminal('A')])])]);

        self::assertSame('start', (new StartRuleResolver($grammar))->startSymbolFor(null));
    }

    public function testStartSymbolForHandsBackARequestNothingMatches(): void
    {
        $grammar = new Grammar('start', ['start' => new ProductionRule('start', [new Production([new Terminal('A')])])]);

        self::assertSame('no_such_rule', (new StartRuleResolver($grammar))->startSymbolFor('no_such_rule'));
    }
    public function testStartSymbolForMapsModernRequestsToLegacyGrammarRules(): void
    {
        $grammar = MySqlGrammar::load('mysql-5.6.51');
        $resolver = new StartRuleResolver($grammar);

        self::assertSame('select', $resolver->startSymbolFor('select_stmt'));
        self::assertSame('insert', $resolver->startSymbolFor('insert_stmt'));
        self::assertSame('update', $resolver->startSymbolFor('update_stmt'));
        self::assertSame('delete', $resolver->startSymbolFor('delete_stmt'));
        self::assertSame($grammar->startSymbol, $resolver->startSymbolFor('simple_statement_or_begin'));
    }
    public function testStartSymbolForMapsTableRequestsToTheSharedRuleOfLegacyGrammars(): void
    {
        $resolver = new StartRuleResolver(MySqlGrammar::load('mysql-5.7.44'));

        self::assertSame('create', $resolver->startSymbolFor('create_table_stmt'));
        self::assertSame('alter', $resolver->startSymbolFor('alter_table_stmt'));
        self::assertSame('drop', $resolver->startSymbolFor('drop_table_stmt'));
        self::assertSame('statement', $resolver->startSymbolFor('simple_statement'));
    }

    public function testFallbackForAnswersTheTableAlternativeOfTheSharedLegacyRule(): void
    {
        [$rule, $alternative] = (new StartRuleResolver(MySqlGrammar::load('mysql-5.6.51')))->fallbackFor('create_table_stmt');

        self::assertSame('create', $rule);
        self::assertNotNull($alternative);
        self::assertTrue($alternative->matches(['CREATE', 'TABLE_SYM']));
    }

    public function testFallbackForHandsBackARequestNothingMatchesWithoutAnAlternative(): void
    {
        self::assertSame(['no_such_rule', null], (new StartRuleResolver(MySqlGrammar::load('mysql-5.6.51')))->fallbackFor('no_such_rule'));
    }

    public function testFallbackForHandsBackAFallbackThisReleaseDoesNotDeclare(): void
    {
        $grammar = new Grammar('start', ['start' => new ProductionRule('start', [new Production([new Terminal('A')])])]);

        self::assertSame(['create_table_stmt', null], (new StartRuleResolver($grammar))->fallbackFor('create_table_stmt'));
    }

    public function testPlanForKeepsAPlanWhoseStartRuleThisReleaseDeclares(): void
    {
        $plan = GenerationPlan::fromRule('create_table_stmt');

        self::assertSame($plan, (new StartRuleResolver(MySqlGrammar::load('mysql-8.4.7')))->planFor($plan));
    }

    public function testPlanForKeepsAPlanWithoutAStartRule(): void
    {
        $plan = GenerationPlan::all();

        self::assertSame($plan, (new StartRuleResolver(MySqlGrammar::load('mysql-5.6.51')))->planFor($plan));
    }

    public function testPlanForKeepsAPlanWhoseStartRuleNothingMatches(): void
    {
        $plan = GenerationPlan::fromRule('no_such_rule');

        self::assertSame($plan, (new StartRuleResolver(MySqlGrammar::load('mysql-5.6.51')))->planFor($plan));
    }

    /**
     * @return list<array{string, string, string, list<string>, list<string>}>
     */
    public static function providerLegacyTableRequests(): array
    {
        return [
            ['mysql-5.6.51', 'create_table_stmt', 'create', ['CREATE', 'TABLE_SYM'], ['CREATE', 'DATABASE']],
            ['mysql-5.7.44', 'alter_table_stmt', 'alter', ['ALTER', 'TABLE_SYM'], ['ALTER', 'SERVER_SYM']],
            ['mysql-5.7.44', 'drop_table_stmt', 'drop', ['DROP', 'table_or_tables'], ['DROP', 'FUNCTION_SYM']],
        ];
    }

    /**
     * @param list<string> $table
     * @param list<string> $other
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('providerLegacyTableRequests')]
    public function testPlanForBeginsALegacyTableRequestAtTheTableAlternativeOfTheSharedRule(string $version, string $requested, string $rule, array $table, array $other): void
    {
        $plan = (new StartRuleResolver(MySqlGrammar::load($version)))->planFor(GenerationPlan::fromRule($requested));
        $pattern = $plan->patternAt($rule, 0);

        self::assertSame($rule, $plan->startRule());
        self::assertNotNull($pattern);
        self::assertTrue($pattern->matches($table));
        self::assertFalse($pattern->matches($other));
    }

    public function testPlanForBeginsALegacySelectRequestWithoutDirectingIt(): void
    {
        $plan = (new StartRuleResolver(MySqlGrammar::load('mysql-5.6.51')))->planFor(GenerationPlan::fromRule('select_stmt'));

        self::assertSame('select', $plan->startRule());
        self::assertNull($plan->patternAt('select', 0));
    }

    /**
     * @return list<array{string}>
     */
    public static function providerEntryVersions(): array
    {
        return [['mysql-5.6.51'], ['mysql-8.4.7']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('providerEntryVersions')]
    public function testStartSymbolForPreservesGrammarEntryEvenWhenStatementRulesExist(string $version): void
    {
        $grammar = MySqlGrammar::load($version);
        self::assertSame($grammar->startSymbol, (new StartRuleResolver($grammar))->startSymbolFor(null));
    }
}
