<?php

declare(strict_types=1);

namespace Tests\Unit\Deriver\Evaluator\Invocation;

use Deriver\Deriver\Evaluator\Call\Evaluators;
use Deriver\Deriver\Evaluator\Call\Provider\DispatchRequest;
use Deriver\Deriver\Evaluator\Call\Provider\DispatchTarget;
use Deriver\Deriver\Evaluator\Call\Provider\MethodBinding;
use Deriver\Deriver\Evaluator\Call\Provider\Resolution;
use Deriver\Deriver\Evaluator\Call\Registrations;
use Deriver\Deriver\Evaluator\Evaluator;
use Deriver\Deriver\Evaluator\EvaluatorConfig;
use Deriver\Deriver\Evaluator\Index\BodyIndex;
use Deriver\Deriver\Evaluator\Index\DefinitionIndex;
use Deriver\Deriver\Evaluator\Invocation\ProviderDispatch;
use Deriver\Deriver\Evaluator\Micro\Request;
use Deriver\Deriver\Evaluator\Request\Budget;
use Deriver\Deriver\Evaluator\Scope\Context;
use Deriver\Deriver\Evaluator\Scope\Frame;
use Deriver\Deriver\Evaluator\TargetProfile;
use Deriver\Deriver\Evaluator\Term;
use Deriver\Deriver\Lowerer\Declaration\Index;
use Deriver\Deriver\Lowerer\Graph\CallableGraph;
use Deriver\Deriver\Lowerer\Graph\Instruction;
use Deriver\Deriver\Sources\SourceRef;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

#[CoversClass(ProviderDispatch::class)]
#[Small]
final class ProviderDispatchTest extends TestCase
{
    public function testApplyKeepsTheOriginalTargetWhenNoProviderApplies(): void
    {
        $engine = new Evaluator(new Context(new DefinitionIndex(new Index('s', [])), new EvaluatorConfig(), new Evaluators(), new Budget()));
        $source = new SourceRef('s', 'f.php', 0, 1);
        $frame = new Frame(new BodyIndex(new CallableGraph('f', [], [], $source)), 'f');
        $call = new Instruction('i', 'invoke-method', $source, 'r', ['receiver', 'method']);
        $value = (new ProviderDispatch($engine))->apply($frame, $call, 2, 'get', 'A::get', Term::parameter('a'), static fn (string $symbol): Term => Term::constant($symbol));
        self::assertSame('A::get', $value->literal);
    }

    public function testDescribeBindsContextWithoutReadingTheCall(): void
    {
        $engine = new Evaluator(new Context(new DefinitionIndex(new Index('s', [])), new EvaluatorConfig(), new Evaluators(), new Budget()));
        $source = new SourceRef('s', 'f.php', 0, 1);
        $frame = new Frame(new BodyIndex(new CallableGraph('f', [], [], $source)), 'f');
        $call = new Instruction('i', 'invoke-method', $source, 'r', ['receiver', 'method']);
        $request = new Request($engine, $frame, $call, 5, 'A::get');
        $description = (new ProviderDispatch($engine))->describe($request, Term::parameter('a'), 'get', false);
        self::assertSame('f', $description->owner);
        self::assertSame('f', $description->entry);
        self::assertSame($source, $description->source);
        self::assertSame([], $request->inputs());
    }

    public function testResolvePublishesAssumptionsWithTheSelectedProvider(): void
    {
        $model = new MethodBinding('profile', '2', 'get', ['Service::read'], exhaustive: true, assumptions: ['export']);
        $evaluators = new Evaluators(contributions: new Registrations(providers: [$model]));
        $engine = new Evaluator(new Context(new DefinitionIndex(new Index('s', [])), new EvaluatorConfig(), $evaluators, new Budget()));
        $description = new DispatchRequest(Term::parameter('service'), 'get', false, new SourceRef('s', 'a', 0, 1), new TargetProfile());
        [[$resolution, $targets]] = (new ProviderDispatch($engine))->resolve($description);
        self::assertTrue($resolution->exhaustive);
        self::assertSame(['export'], $resolution->assumptions);
        self::assertSame('Service::read', $targets[0]->symbol);
        self::assertSame([$resolution], $engine->context->resolutions);
    }

    public function testSelectedPassesTheSuppliedReceiverToTheDependency(): void
    {
        $engine = new Evaluator(new Context(new DefinitionIndex(new Index('s', [])), new EvaluatorConfig(), new Evaluators(), new Budget()));
        $source = new SourceRef('s', 'f.php', 0, 1);
        $frame = new Frame(new BodyIndex(new CallableGraph('f', [], [], $source)), 'f');
        $call = new Instruction('i', 'invoke-method', $source, 'r', ['receiver', 'method']);
        $request = new Request($engine, $frame, $call, 5, 'A::get');
        $resolution = new Resolution('binding', '1', 'f', 'frame', $source, ['Service::read'], false, []);
        $target = new DispatchTarget('Service::read', Term::constant('replacement'));
        $result = (new ProviderDispatch($engine))->selected(array_values($request->inputs()), $resolution, $target, Term::parameter('original'), static fn (string $symbol, ?Term $receiver): Term => $receiver ?? Term::constant(null));
        self::assertSame('replacement', $result->literal);
    }

    public function testMatchesRejectsUnrelatedCallsDuringReverseDiscovery(): void
    {
        $engine = new Evaluator(new Context(new DefinitionIndex(new Index('s', [])), new EvaluatorConfig(), new Evaluators(), new Budget()));
        $resolution = new Resolution('binding', '1', 'f', 'frame', new SourceRef('s', 'a', 0, 1), ['Service::read'], false, []);
        $dispatch = new ProviderDispatch($engine);
        self::assertTrue($dispatch->matches('Service::read', 'get', 'A::get', [[$resolution, [], []]]));
        self::assertFalse($dispatch->matches('Service::write', 'get', 'A::get', [[$resolution, [], []]]));
    }
}
