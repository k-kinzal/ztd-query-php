<?php

declare(strict_types=1);

namespace Tests\Unit\Extension\Laravel\Plan;

use Deriver\Deriver;
use Deriver\Deriver\Contributions;
use Deriver\Deriver\DeriverConfig;
use Deriver\Deriver\Evaluator\Call\CallDescriptor;
use Deriver\Deriver\Evaluator\Call\Plan\Action;
use Deriver\Deriver\Evaluator\Call\Plan\ActionKind;
use Deriver\Deriver\Evaluator\Call\Plan\Expression;
use Deriver\Deriver\Evaluator\Call\Plan\ExpressionKind;
use Deriver\Deriver\Evaluator\Call\Plan\PlannedCall;
use Deriver\Deriver\Evaluator\Call\Plan\SemanticPlan;
use Deriver\Deriver\Evaluator\Call\State\StateSlot;
use Deriver\Deriver\Evaluator\Declaration\Parameter;
use Deriver\Deriver\Evaluator\Declaration\Signature;
use Deriver\Deriver\Evaluator\Request\ValueQuery;
use Deriver\Deriver\Evaluator\Term;
use Deriver\Deriver\Sources\Source;
use Deriver\Deriver\Sources\Sources;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SqlCatalog\Core\Analysis\Record;
use SqlCatalog\Extension\Laravel\Plan\BuilderPlans;

#[CoversClass(BuilderPlans::class)]
#[UsesClass(Record::class)]
final class BuilderPlansTest extends TestCase
{
    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function providerBuilderSources(): iterable
    {
        yield 'a chain' => ['make()->where("a", 1)->get();', ['table["users"]@0', 'where["a",1]@0']];
        yield 'an identity call' => ['make()->toBase()->where("a", 1)->get();', ['table["users"]@0', 'where["a",1]@0']];
        yield 'a nested closure' => ['make()->where(function ($q) { $q->where("a", 1)->where(function ($r) { $r->where("b", 2); }); })->where("c", 3)->get();', ['table["users"]@0', '@nest?@0', 'where["a",1]@1', '@nest?@1', 'where["b",2]@2', 'where["c",3]@0']];
        yield 'a local scope' => ['class User { public static function scopeActive($q, $flag) { $q->where("active", $flag); } } make()->active(1)->get();', ['table["users"]@0', '@scope[]@0', 'where["active",1]@1']];
        yield 'a query run' => ['$q = make(); $q->first(); $q->get();', ['table["users"]@0', 'limit[1]@0']];
        yield 'an unmodelled query run' => ['$q = make(); $q->sole(); $q->get();', ['table["users"]@0', '@unmodelled[]@0']];
    }

    /**
     * @param list<string> $expected The operations, written as the method, its arguments when they are concrete, and the depth
     */
    #[DataProvider('providerBuilderSources')]
    public function testPlansRecordEachCallInTheOrderTheProgramMakesThem(string $code, array $expected): void
    {
        $plans = new BuilderPlans();
        $variadic = new Signature([new Parameter('args', variadic: true)]);
        $receiver = Expression::receiver();
        $calls = [
            new PlannedCall(new CallDescriptor('t.make', '1', 'make', $variadic), new SemanticPlan([...$plans->start(BuilderPlans::QUERY, [['method' => 'table', 'args' => ['users'], 'depth' => 0]], 'User'), Action::returns(Expression::parameter(BuilderPlans::BUILDER))], [], [BuilderPlans::OPS, BuilderPlans::MODEL])),
            new PlannedCall(new CallDescriptor('t.where', '1', BuilderPlans::QUERY . '::where', $variadic), $plans->mutate('where', $receiver)),
            new PlannedCall(new CallDescriptor('t.nest', '1', BuilderPlans::QUERY . '::nestwhere', $variadic), $plans->nested('where', $receiver)),
            new PlannedCall(new CallDescriptor('t.tobase', '1', BuilderPlans::QUERY . '::toBase', $variadic), $plans->identity($receiver)),
            new PlannedCall(new CallDescriptor('t.active', '1', BuilderPlans::QUERY . '::active', $variadic), $plans->scope('scopeActive', $receiver)),
            new PlannedCall(new CallDescriptor('t.first', '1', BuilderPlans::QUERY . '::first', $variadic), $plans->terminal('first', 'laravel.query.first', Term::constant(null), ['method' => 'limit', 'args' => [1]], $receiver)),
            new PlannedCall(new CallDescriptor('t.sole', '1', BuilderPlans::QUERY . '::sole', $variadic), $plans->terminal('sole', 'laravel.query.sole', Term::constant(null), ['method' => '@unmodelled'], $receiver)),
            new PlannedCall(new CallDescriptor('t.get', '1', BuilderPlans::QUERY . '::get', $variadic), new SemanticPlan([Action::returns(Expression::state(BuilderPlans::OPS, $receiver))], [BuilderPlans::OPS])),
        ];
        $slots = [new StateSlot(BuilderPlans::OPS, 'array', Term::array([])), new StateSlot(BuilderPlans::MODEL, 'mixed', Term::constant(null)), new StateSlot(BuilderPlans::DEPTH, 'int', Term::constant(0))];
        $code = str_replace('->where(function', '->nestwhere(function', $code);
        $prepared = Deriver::prepare(new Sources([new Source('a.php', '<?php ' . $code)]), new DeriverConfig(correlatePredicates: true, extensions: new Contributions(evaluators: $calls, stateSlots: $slots)));
        $returned = $prepared->calls('get')[0]->returned;
        self::assertNotNull($returned);
        $candidates = $prepared->derive(new ValueQuery($returned));
        self::assertCount(1, $candidates);
        $ops = $candidates[0]->result instanceof Term ? $candidates[0]->result : Term::fromNative($candidates[0]->result);
        $results = array_map(static fn (Term $op): string => $op->operands['method']->literal . ($op->operands['args']->isConcrete() ? json_encode($op->operands['args']->native()) : '?') . '@' . $op->operands['depth']->literal, array_values($ops->operands));
        self::assertSame($expected, $results);
    }

    public function testStartAllocatesTheBuilderAndWritesItsOperationsAndModel(): void
    {
        $actions = (new BuilderPlans())->start(BuilderPlans::ELOQUENT, [['method' => '@model', 'args' => ['User']]], 'User');
        self::assertSame([ActionKind::Allocate, ActionKind::StateWrite, ActionKind::StateWrite], array_map(static fn (Action $action): ActionKind => $action->operation, $actions));
        self::assertSame(BuilderPlans::BUILDER, $actions[0]->name);
        self::assertSame([BuilderPlans::OPS, BuilderPlans::MODEL], [$actions[1]->name, $actions[2]->name]);
        self::assertSame('User', $actions[2]->operands[1]->constant?->literal);
        self::assertSame(BuilderPlans::BUILDER, $actions[2]->operands[0]->name);
    }

    public function testMutateAppendsTheCallAndReturnsTheBuilder(): void
    {
        $plan = (new BuilderPlans())->mutate('where', Expression::receiver());
        self::assertSame([ActionKind::StateWrite, ActionKind::Return], array_map(static fn (Action $action): ActionKind => $action->operation, $plan->actions));
        self::assertSame([BuilderPlans::OPS, BuilderPlans::DEPTH], $plan->reads);
        self::assertSame('this', $plan->actions[1]->operands[0]->name);
    }

    public function testIdentityReturnsTheBuilderAsItIs(): void
    {
        $plan = (new BuilderPlans())->identity(Expression::parameter(BuilderPlans::BUILDER));
        self::assertSame([ActionKind::Return], array_map(static fn (Action $action): ActionKind => $action->operation, $plan->actions));
        self::assertSame(BuilderPlans::BUILDER, $plan->actions[0]->operands[0]->name);
    }

    public function testNestedRunsTheClosureOnTheBuilderOneLevelDeeper(): void
    {
        $plan = (new BuilderPlans())->nested('orWhere', Expression::receiver());
        self::assertSame([ActionKind::StateWrite, ActionKind::LocationWrite, ActionKind::StateWrite, ActionKind::Callback, ActionKind::StateWrite, ActionKind::Return], array_map(static fn (Action $action): ActionKind => $action->operation, $plan->actions));
        self::assertSame(ExpressionKind::ArrayRead, $plan->actions[3]->operands[0]->operation);
    }

    /**
     * @return iterable<string, array{bool, bool|null, list<ActionKind>, list<ActionKind>}>
     */
    public static function providerConditionals(): iterable
    {
        yield 'when without a default' => [false, false, [ActionKind::Callback], []];
        yield 'when with a default' => [false, true, [ActionKind::Callback], [ActionKind::Callback]];
        yield 'when with an unknown default' => [false, null, [ActionKind::Callback], [ActionKind::Choice]];
        yield 'unless with a default' => [true, true, [ActionKind::Callback], [ActionKind::Callback]];
        yield 'unless without a default' => [true, false, [], [ActionKind::Callback]];
    }

    /**
     * @param list<ActionKind> $yes
     * @param list<ActionKind> $no
     */
    #[DataProvider('providerConditionals')]
    public function testConditionalRunsTheCallbackOnTheBranchTheValueChooses(bool $unless, ?bool $fallback, array $yes, array $no): void
    {
        $plan = (new BuilderPlans())->conditional($unless, Expression::receiver(), [], $fallback);
        self::assertSame(ActionKind::Choice, $plan->actions[0]->operation);
        self::assertSame($yes, array_map(static fn (Action $action): ActionKind => $action->operation, $plan->actions[0]->yes));
        self::assertSame($no, array_map(static fn (Action $action): ActionKind => $action->operation, $plan->actions[0]->no));
    }

    public function testScopeInvokesTheScopeMethodOfTheBuilderModelOneLevelDeeper(): void
    {
        $plan = (new BuilderPlans())->scope('scopeActive', Expression::receiver());
        self::assertSame(ActionKind::Invoke, $plan->actions[3]->operation);
        self::assertSame('::scopeActive', $plan->actions[3]->operands[0]->operands[1]->constant?->literal);
        self::assertTrue($plan->actions[3]->arguments[1]->unpack);
    }

    public function testDeeperRestoresTheDepthAfterTheCall(): void
    {
        $plan = (new BuilderPlans())->deeper(Expression::receiver(), Expression::literal(Term::array([])), Action::returns(Expression::receiver()), []);
        self::assertSame([BuilderPlans::DEPTH, BuilderPlans::DEPTH], [$plan->actions[2]->name, $plan->actions[4]->name]);
        self::assertSame('@depth', $plan->actions[4]->operands[1]->name);
        self::assertContains('parameter:@depth', $plan->writes);
    }

    /**
     * @return iterable<string, array{array<string, mixed>|null, list<ActionKind>}>
     */
    public static function providerTerminalEffects(): iterable
    {
        yield 'no lasting effect' => [null, [ActionKind::LocationWrite, ActionKind::Return]];
        yield 'a limit' => [['method' => 'limit', 'args' => [1]], [ActionKind::LocationWrite, ActionKind::StateWrite, ActionKind::Return]];
        yield 'the call\'s own arguments' => [['method' => '@find'], [ActionKind::LocationWrite, ActionKind::StateWrite, ActionKind::Return]];
    }

    /**
     * @param array<string, mixed>|null $effect
     * @param list<ActionKind> $expected
     */
    #[DataProvider('providerTerminalEffects')]
    public function testTerminalReturnsTheRecordAndLeavesItsEffect(?array $effect, array $expected): void
    {
        $plan = (new BuilderPlans())->terminal('first', 'laravel.query.first', Record::at('a.php', 3, 1), $effect, Expression::receiver());
        self::assertSame($expected, array_map(static fn (Action $action): ActionKind => $action->operation, $plan->actions));
        self::assertSame('@record', $plan->actions[count($plan->actions) - 1]->operands[0]->name);
        self::assertContains('parameter:@record', $plan->writes);
    }

    public function testRawMarksTheExpression(): void
    {
        $plan = (new BuilderPlans())->raw();
        self::assertSame(BuilderPlans::RAW, $plan->actions[0]->operands[0]->operands[1]->constant?->literal);
    }

    public function testInstanceAllocatesAnObjectOfTheClass(): void
    {
        $plan = (new BuilderPlans())->instance('Illuminate\Database\Connection');
        self::assertSame([ActionKind::Allocate, ActionKind::Return], array_map(static fn (Action $action): ActionKind => $action->operation, $plan->actions));
        self::assertSame('Illuminate\Database\Connection', $plan->actions[0]->operands[0]->constant?->literal);
    }

    public function testAppendWritesTheOperationsOfTheReceiver(): void
    {
        $action = (new BuilderPlans())->append(Expression::parameter('@q'), Expression::literal(Term::array([])));
        self::assertSame([ActionKind::StateWrite, BuilderPlans::OPS], [$action->operation, $action->name]);
        self::assertSame('@q', $action->operands[0]->name);
    }

    public function testOpRecordsTheMethodArgumentsAndDepth(): void
    {
        $op = (new BuilderPlans())->op('where', Expression::parameter('args'), Expression::receiver());
        self::assertSame(ExpressionKind::ArraySet, $op->operation);
        self::assertSame('depth', $op->operands[1]->constant?->literal);
        self::assertSame(BuilderPlans::DEPTH, $op->operands[2]->name);
    }
}
