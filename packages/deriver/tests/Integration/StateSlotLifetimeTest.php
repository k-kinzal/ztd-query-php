<?php

declare(strict_types=1);

namespace Tests\Integration;

use Deriver\Deriver;
use Deriver\Deriver\Contributions;
use Deriver\Deriver\DeriverConfig;
use Deriver\Deriver\Evaluation;
use Deriver\Deriver\EvaluationOperation;
use Deriver\Deriver\Evaluator\Call\CallDescriptor;
use Deriver\Deriver\Evaluator\Call\Plan\Action;
use Deriver\Deriver\Evaluator\Call\Plan\Expression;
use Deriver\Deriver\Evaluator\Call\Plan\ExpressionKind;
use Deriver\Deriver\Evaluator\Call\Plan\PlannedCall;
use Deriver\Deriver\Evaluator\Call\Plan\SemanticPlan;
use Deriver\Deriver\Evaluator\Call\State\StateSlot;
use Deriver\Deriver\Evaluator\Declaration\Parameter;
use Deriver\Deriver\Evaluator\Declaration\Signature;
use Deriver\Deriver\Evaluator\Request\ValueQuery;
use Deriver\Deriver\Evaluator\Term;
use Deriver\Deriver\Evaluator\TermKind;
use Deriver\Deriver\MicroEvaluator;
use Deriver\Deriver\Sources\Source;
use Deriver\Deriver\Sources\Sources;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Medium;
use PHPUnit\Framework\TestCase;

#[CoversNothing]
#[Medium]
final class StateSlotLifetimeTest extends TestCase
{
    /**
     * @return iterable<string, array{string, list<list<string>>|list<string>}>
     */
    public static function providerPrograms(): iterable
    {
        yield 'an object configured in a factory keeps its slot in the caller' => [
            'function make() { $box = new Box(); $box->add("a"); return $box; } function run() { $box = make(); $box->add("b"); return $box->log(); }',
            [['a', 'b']],
        ];
        yield 'a plan that allocates and writes an object returns it with the written slot' => [
            'function run() { return Box::start("a")->add("b")->log(); }',
            [['a', 'b']],
        ];
        yield 'a function that receives the object contributes its writes' => [
            'function scope($box) { $box->add("scoped"); } function run() { $box = new Box(); scope($box); $box->add("last"); return $box->log(); }',
            [['scoped', 'last']],
        ];
        yield 'a callback invoked by a plan contributes its writes' => [
            'function run() { $box = new Box(); $box->tap(function ($inner) { $inner->add("callback"); }); return $box->log(); }',
            [['callback']],
        ];
        yield 'an object returned by a micro evaluator keeps the state it had before the call' => [
            'function run() { $box = new Box(); $box->add("a"); $same = identity($box); $same->add("b"); return $same->log(); }',
            [['a', 'b']],
        ];
        yield 'a function that does not receive the object leaves its slot unchanged' => [
            'function other($value) { return $value; } function run() { $box = new Box(); $box->add("a"); other(1); return $box->log(); }',
            [['a']],
        ];
        yield 'a closure that captures the object contributes its writes when it is called' => [
            'function run() { $box = new Box(); $f = function () use ($box) { $box->add("closure"); }; $f(); return $box->log(); }',
            [['closure']],
        ];
        yield 'an object inside an array passed to code without source is left unknown' => [
            'function run() { $box = new Box(); $box->add("a"); unknown([$box]); return $box->log(); }',
            ['UNKNOWN_EFFECT'],
        ];
        yield 'a closure capturing the object passed to code without source leaves it unknown' => [
            'function run() { $box = new Box(); $box->add("a"); unknown(fn () => $box->add("b")); return $box->log(); }',
            ['UNKNOWN_EFFECT'],
        ];
        yield 'a closure that does not capture the object leaves its slot unchanged' => [
            'function run() { $box = new Box(); $box->add("a"); unknown(fn () => 1); return $box->log(); }',
            [['a']],
        ];
        yield 'an unmodelled method in the factory leaves the slot unknown' => [
            'function make() { $box = new Box(); $box->unknown(); return $box; } function run() { $box = make(); $box->add("b"); return $box->log(); }',
            ['UNKNOWN_EFFECT'],
        ];
    }

    /**
     * @param list<list<string>>|list<string> $expected Concrete logs, or the reasons left open
     */
    #[DataProvider('providerPrograms')]
    public function testASlotKeepsTheWritesOfEveryFrameThatHeldItsObject(string $php, array $expected): void
    {
        $append = Expression::literal(new Term(TermKind::Append));
        $add = new PlannedCall(
            new CallDescriptor('box.add', '1', 'Box::add', new Signature([new Parameter('value')])),
            new SemanticPlan([
                Action::write('box.log', new Expression(ExpressionKind::ArraySet, '', [Expression::state('box.log'), $append, Expression::parameter('value')])),
                Action::returns(Expression::receiver()),
            ], reads: ['box.log'], writes: ['box.log']),
        );
        $start = new PlannedCall(
            new CallDescriptor('box.start', '1', 'Box::start', new Signature([new Parameter('value')])),
            new SemanticPlan([
                Action::allocate('@box', Expression::literal(Term::constant('Box'))),
                Action::write('box.log', new Expression(ExpressionKind::ArraySet, '', [Expression::literal(Term::array([])), $append, Expression::parameter('value')]), Expression::parameter('@box')),
                Action::returns(Expression::parameter('@box')),
            ], writes: ['box.log']),
        );
        $tap = new PlannedCall(
            new CallDescriptor('box.tap', '1', 'Box::tap', new Signature([new Parameter('callback')])),
            new SemanticPlan([
                Action::callback('@ignored', Expression::parameter('callback'), [Expression::receiver()]),
                Action::returns(Expression::receiver()),
            ], reads: ['box.log'], writes: ['box.log']),
        );
        $read = new PlannedCall(
            new CallDescriptor('box.log', '1', 'Box::log'),
            new SemanticPlan([Action::returns(Expression::state('box.log'))], reads: ['box.log']),
        );
        $identity = new MicroEvaluator('box.identity', '1', EvaluationOperation::Function, 'identity', static fn (Evaluation $call): Term => $call->input(0));
        $config = new DeriverConfig(evaluators: [$identity], extensions: new Contributions(
            evaluators: [$add, $start, $tap, $read],
            stateSlots: [new StateSlot('box.log', 'array', Term::array([]))],
        ));
        $program = Deriver::prepare(new Sources([new Source('box.php', '<?php ' . $php)]), $config);
        $calls = $program->calls('log');
        $returned = $calls[count($calls) - 1]->returned;
        self::assertNotNull($returned);

        $rows = $program->derive(new ValueQuery($returned));

        self::assertSame($expected, $rows->exploration->reasons === [] ? array_column(iterator_to_array($rows), 'result') : $rows->exploration->reasons);
    }
}
