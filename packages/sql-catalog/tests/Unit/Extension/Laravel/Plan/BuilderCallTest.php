<?php

declare(strict_types=1);

namespace Tests\Unit\Extension\Laravel\Plan;

use Deriver\Deriver\Evaluator\Call\ArgumentBindings;
use Deriver\Deriver\Evaluator\Call\BoundArgument;
use Deriver\Deriver\Evaluator\Call\CallDescription;
use Deriver\Deriver\Evaluator\Call\DecisionKind;
use Deriver\Deriver\Evaluator\Call\Plan\ActionKind;
use Deriver\Deriver\Evaluator\Call\Plan\Expression;
use Deriver\Deriver\Evaluator\Declaration\Signature;
use Deriver\Deriver\Evaluator\TargetProfile;
use Deriver\Deriver\Evaluator\Term;
use Deriver\Deriver\Evaluator\TermKind;
use Deriver\Deriver\Sources\SourceRef;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SqlCatalog\Core\Analysis\Record;
use SqlCatalog\Extension\Laravel\Plan\BuilderCall;
use SqlCatalog\Extension\Laravel\Plan\BuilderPlans;
use SqlCatalog\Extension\Laravel\Plan\CallRole;

#[CoversClass(BuilderCall::class)]
#[UsesClass(BuilderPlans::class)]
#[UsesClass(Record::class)]
#[UsesClass(CallRole::class)]
final class BuilderCallTest extends TestCase
{
    public function testDescriptorKeepsWhatTheCallIsModelledAs(): void
    {
        $call = new BuilderCall('User::first', 'first', CallRole::Terminal, null, 'laravel.model.static.first', effect: ['method' => 'limit', 'args' => [1]]);
        self::assertSame(['User::first', 'first', CallRole::Terminal, 'laravel.model.static.first', ['method' => 'limit', 'args' => [1]]], [$call->symbol, $call->method, $call->role, $call->sink, $call->effect]);
    }

    public function testDescriptorIsUniquePerSymbolAndDoesNotReplaceSource(): void
    {
        $descriptor = (new BuilderCall('Illuminate\\Database\\Query\\Builder::orWhere', 'orWhere', CallRole::Mutate))->descriptor();
        self::assertSame('sql-catalog.laravel.illuminate\\database\\query\\builder::orwhere', $descriptor->id);
        self::assertSame('Illuminate\\Database\\Query\\Builder::orWhere', $descriptor->symbol);
        self::assertFalse($descriptor->replaceSource);
    }

    /**
     * @return iterable<string, array{string, CallRole, list<string>}>
     */
    public static function providerDemands(): iterable
    {
        yield 'where' => ['where', CallRole::Mutate, ['args']];
        yield 'orWhere' => ['orWhere', CallRole::Mutate, ['args']];
        yield 'whereNull' => ['whereNull', CallRole::Mutate, []];
        yield 'when' => ['when', CallRole::When, ['default']];
        yield 'unless' => ['unless', CallRole::Unless, ['default']];
        yield 'get' => ['get', CallRole::Terminal, []];
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('providerDemands')]
    public function testDemandAsksOnlyForTheArgumentsThatChooseThePlan(string $method, CallRole $role, array $expected): void
    {
        self::assertSame($expected, (new BuilderCall('B::' . $method, $method, $role))->demand(new CallDescription('B::' . $method, new Signature(), new TargetProfile())));
    }

    public function testEvaluateAllocatesTheBuilderACallOnAClassForwardsTo(): void
    {
        $call = new BuilderCall('Illuminate\\Support\\Facades\\DB::table', 'table', CallRole::Mutate, ['class' => BuilderPlans::QUERY, 'ops' => [], 'model' => null]);
        $decision = $call->evaluate(new CallDescription($call->symbol, $call->signature(), new TargetProfile()));
        $plan = $decision->plan;
        self::assertSame(DecisionKind::Handled, $decision->kind);
        self::assertNotNull($plan);
        self::assertSame(ActionKind::Allocate, $plan->actions[0]->operation);
        self::assertSame(BuilderPlans::BUILDER, $plan->actions[count($plan->actions) - 1]->operands[0]->name);
    }

    public function testEvaluateRunsOnTheReceiverOfACallOnABuilder(): void
    {
        $call = new BuilderCall(BuilderPlans::QUERY . '::where', 'where', CallRole::Mutate);
        $plan = $call->evaluate(new CallDescription($call->symbol, $call->signature(), new TargetProfile()))->plan;
        self::assertNotNull($plan);
        self::assertSame(ActionKind::StateWrite, $plan->actions[0]->operation);
        self::assertSame('this', $plan->actions[0]->operands[0]->name);
    }

    /**
     * @return iterable<string, array{CallRole, ActionKind}>
     */
    public static function providerPlans(): iterable
    {
        yield 'mutate' => [CallRole::Mutate, ActionKind::StateWrite];
        yield 'identity' => [CallRole::Identity, ActionKind::Return];
        yield 'when' => [CallRole::When, ActionKind::Choice];
        yield 'unless' => [CallRole::Unless, ActionKind::Choice];
        yield 'scope' => [CallRole::Scope, ActionKind::StateWrite];
        yield 'terminal' => [CallRole::Terminal, ActionKind::LocationWrite];
        yield 'raw' => [CallRole::Raw, ActionKind::Return];
        yield 'connection' => [CallRole::Connection, ActionKind::Allocate];
    }

    #[DataProvider('providerPlans')]
    public function testPlanFollowsTheRole(CallRole $role, ActionKind $first): void
    {
        $call = new BuilderCall('B::m', 'm', $role, scope: 'scopeM');
        self::assertSame($first, $call->plan(new CallDescription('B::m', $call->signature(), new TargetProfile()), Expression::receiver(), [])->actions[0]->operation);
    }

    public function testPlanOfAWhereGivenAClosureRunsTheClosure(): void
    {
        $call = new BuilderCall('B::where', 'where', CallRole::Mutate);
        $description = new CallDescription('B::where', $call->signature(), new TargetProfile(), arguments: new ArgumentBindings(['args' => new BoundArgument('args', new Term(TermKind::Closure, 'closure:a.php:1'))], true));
        self::assertContains(ActionKind::Callback, array_map(static fn ($action): ActionKind => $action->operation, $call->plan($description, Expression::receiver(), [])->actions));
    }

    /**
     * @return iterable<string, array{BoundArgument|null, bool|null}>
     */
    public static function providerDefaults(): iterable
    {
        yield 'not asked for' => [null, null];
        yield 'not given' => [new BoundArgument('default', Term::constant(null), supplied: false), false];
        yield 'null' => [new BoundArgument('default', Term::constant(null), supplied: true), false];
        yield 'a closure' => [new BoundArgument('default', new Term(TermKind::Closure, 'closure:a.php:1'), supplied: true), true];
        yield 'an unknown value' => [new BoundArgument('default', Term::parameter('default'), supplied: true), null];
    }

    #[DataProvider('providerDefaults')]
    public function testFallbackTellsWhetherADefaultCallbackWasGiven(?BoundArgument $default, ?bool $expected): void
    {
        $call = new BuilderCall('B::when', 'when', CallRole::When);
        $arguments = new ArgumentBindings($default === null ? [] : ['default' => $default], true);
        self::assertSame($expected, $call->fallback(new CallDescription('B::when', $call->signature(), new TargetProfile(), arguments: $arguments)));
    }

    /**
     * @return iterable<string, array{Term|null, bool}>
     */
    public static function providerNestingArguments(): iterable
    {
        yield 'no arguments' => [null, false];
        yield 'a closure' => [new Term(TermKind::Closure, 'closure:a.php:1'), true];
        yield 'a column' => [Term::constant('id'), false];
        yield 'every argument with a closure first' => [Term::array([new Term(TermKind::Closure, 'closure:a.php:1')]), true];
        yield 'every argument with a column first' => [Term::array([Term::constant('id'), Term::constant(1)]), false];
    }

    #[DataProvider('providerNestingArguments')]
    public function testNestsReadsTheFirstArgumentInEitherShape(?Term $value, bool $expected): void
    {
        $call = new BuilderCall('B::where', 'where', CallRole::Mutate);
        $arguments = new ArgumentBindings($value === null ? [] : ['args' => new BoundArgument('args', $value)], true);
        self::assertSame($expected, $call->nests(new CallDescription('B::where', $call->signature(), new TargetProfile(), arguments: $arguments)));
    }

    public function testAtIsWhereTheCallIsOrNullWithoutASource(): void
    {
        $call = new BuilderCall('B::get', 'get', CallRole::Terminal);
        self::assertSame(Record::at('a.php', 10, 2)->native(), $call->at(new CallDescription('B::get', $call->signature(), new TargetProfile(), source: new SourceRef('s', 'a.php', 10, 20, 2)))->native());
        self::assertNull($call->at(new CallDescription('B::get', $call->signature(), new TargetProfile()))->literal);
    }

    /**
     * @return iterable<string, array{CallRole, list<string>, bool}>
     */
    public static function providerSignatures(): iterable
    {
        yield 'when' => [CallRole::When, ['value', 'callback', 'default'], false];
        yield 'unless' => [CallRole::Unless, ['value', 'callback', 'default'], false];
        yield 'raw' => [CallRole::Raw, ['value'], false];
        yield 'where' => [CallRole::Mutate, ['args'], true];
        yield 'get' => [CallRole::Terminal, ['args'], true];
    }

    /**
     * @param list<string> $names
     */
    #[DataProvider('providerSignatures')]
    public function testSignatureNamesTheParametersThePlansRead(CallRole $role, array $names, bool $variadic): void
    {
        $parameters = (new BuilderCall('B::m', 'm', $role))->signature()->parameters;
        self::assertSame($names, array_map(static fn ($parameter): string => $parameter->name, $parameters));
        self::assertSame($variadic, $parameters[0]->variadic);
    }
}
