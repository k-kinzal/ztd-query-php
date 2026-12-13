<?php

declare (strict_types=1);

namespace Tests\Unit\Deriver\Evaluator\Invocation;

use Deriver\Deriver\Contributions;
use Deriver\Deriver\DeriverConfig;
use Deriver\Deriver\Evaluator\Call\Evaluators;
use Deriver\Deriver\Evaluator\Call\Registrations;
use Deriver\Deriver\Evaluator\Enumeration\Choices;
use Deriver\Deriver\Evaluator\Evaluator;
use Deriver\Deriver\Evaluator\EvaluatorConfig;
use Deriver\Deriver\Evaluator\Index\DefinitionIndex;
use Deriver\Deriver\Evaluator\Request\Budget;
use Deriver\Deriver\Evaluator\Scalar\Identity;
use Deriver\Deriver\Evaluator\Scope\Context;
use Deriver\Deriver\Evaluator\Scope\Frame;
use Deriver\Deriver\Evaluator\TargetProfile;
use Deriver\Deriver\Evaluator\Term;
use Deriver\Deriver\Lowerer\Declaration\Index;
use Deriver\Deriver\MicroEvaluatorConversion;
use Deriver\Deriver\Parser\Node\File;
use Deriver\Deriver\Parser\Parser;
use Deriver\Deriver\Parser\ParserConfig;
use Deriver\Deriver\Providers\ProviderExpansion;
use Deriver\Deriver\Resolver\Resolver;
use Deriver\Deriver\Sources\Path;
use Deriver\Deriver\Sources\Source;
use Deriver\Deriver\Sources\Sources;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;

#[CoversNothing]
final class DispatchTest extends TestCase
{
    public function testApplyPreservesReceiverChoicesThroughInheritedMethods(): void
    {
        $source = 'class A{public $name="a";function get(){return $this->name;}}class B extends A{public $name="b";}function target($flag){$repo=$flag?new A:new B;return $repo->get();}';
        $configuration = new DeriverConfig();
        $budget = new Budget();
        $contributions = new Contributions();
        $target = new TargetProfile($configuration->phpVersion, $configuration->integerBits, $configuration->floatPrecision);
        $providers = new ProviderExpansion(new Sources([new Source('candidate.php', '<?php ' . $source)]), array_map(Term::fromNative(...), $configuration->environment), $contributions);
        $contributions1 = $providers->contributions;
        $evaluators = new Evaluators(new TargetProfile($configuration->phpVersion, $configuration->integerBits, $configuration->floatPrecision), new Registrations($contributions1->evaluators, $contributions1->providers, $contributions1->domains, $contributions1->intrinsics, $contributions1->stateSlots), $configuration->standardEvaluators);
        $settings = new EvaluatorConfig($target, $providers->environment, $configuration->standardEvaluators, array_map((new MicroEvaluatorConversion())->convert(...), $configuration->evaluators));
        $snapshotId = 'test';
        $input = $providers->input;
        $parser = new Parser(new ParserConfig($target->version));
        $trees = array_map(static fn (Source $source1): File => (new Resolver())->resolve($parser->parse(new Source(Path::normalize($source1->path), $source1->contents, $source1->declarationsOnly))), iterator_to_array($input, false));
        $program = new Index($snapshotId, $trees);
        $engine = new Evaluator(new Context(new DefinitionIndex($program), $settings, $evaluators, $budget));
        $symbol = 'target';
        $graph = $engine->context->index->graph($symbol);
        self::assertNotNull($graph);
        $values = array_map(static fn (array $choice) => $choice[0]->native(), iterator_to_array((new Choices())->alternatives($engine->returns(new Frame($graph, 'source:' . $symbol), 64)), false));
        sort($values);
        self::assertSame(['a', 'b'], $values);
    }
    public function testTargetKeepsPrivateMethodsLexicallyBound(): void
    {
        $source = 'class A{private function name(){return "private";}function get(){return $this->name();}}class B extends A{function name(){return "child";}}function target(){return (new B)->get();}';
        $configuration = new DeriverConfig();
        $budget = new Budget();
        $contributions = new Contributions();
        $target = new TargetProfile($configuration->phpVersion, $configuration->integerBits, $configuration->floatPrecision);
        $providers = new ProviderExpansion(new Sources([new Source('candidate.php', '<?php ' . $source)]), array_map(Term::fromNative(...), $configuration->environment), $contributions);
        $contributions1 = $providers->contributions;
        $evaluators = new Evaluators(new TargetProfile($configuration->phpVersion, $configuration->integerBits, $configuration->floatPrecision), new Registrations($contributions1->evaluators, $contributions1->providers, $contributions1->domains, $contributions1->intrinsics, $contributions1->stateSlots), $configuration->standardEvaluators);
        $settings = new EvaluatorConfig($target, $providers->environment, $configuration->standardEvaluators, array_map((new MicroEvaluatorConversion())->convert(...), $configuration->evaluators));
        $snapshotId = 'test';
        $input = $providers->input;
        $parser = new Parser(new ParserConfig($target->version));
        $trees = array_map(static fn (Source $source1): File => (new Resolver())->resolve($parser->parse(new Source(Path::normalize($source1->path), $source1->contents, $source1->declarationsOnly))), iterator_to_array($input, false));
        $program = new Index($snapshotId, $trees);
        $engine = new Evaluator(new Context(new DefinitionIndex($program), $settings, $evaluators, $budget));
        $symbol = 'target';
        $graph = $engine->context->index->graph($symbol);
        self::assertNotNull($graph);
        $alternatives = (new Choices())->alternatives($engine->returns(new Frame($graph, 'source:' . $symbol), 64));
        $values = array_reduce(iterator_to_array($alternatives, false), static function (array $values, array $alternative): array {
            [$value, $_] = $alternative;
            $values[(new Identity())->key($value)] = $value;
            return $values;
        }, []);
        self::assertCount(1, $values);
        $resolvedValue = array_values($values)[0];
        self::assertInstanceOf(Term::class, $resolvedValue);
        self::assertSame('private', $resolvedValue->native());
        self::assertArrayNotHasKey('B::name', $engine->context->bodies);
    }

    public function testClassCallResolvesConstructorsWithoutOpeningTheirBody(): void
    {
        $engine = new Evaluator(new Context(new DefinitionIndex(new Index('s', [])), new EvaluatorConfig(), new Evaluators(), new Budget()));
        $source = new \Deriver\Deriver\Sources\SourceRef('s', 'a.php', 0, 1);
        $body = new \Deriver\Deriver\Evaluator\Index\BodyIndex(new \Deriver\Deriver\Lowerer\Graph\CallableGraph('f', [], [], $source));
        $body->definitions['a'] = new \Deriver\Deriver\Lowerer\Graph\Instruction('n', 'constant', $source, 'a', constant: \Deriver\Deriver\Lowerer\Graph\Literal::constant('A'));
        $call = new \Deriver\Deriver\Lowerer\Graph\Instruction('i', 'new', $source, 'r', ['a']);
        $result = (new \Deriver\Deriver\Evaluator\Invocation\Dispatch($engine))->classCall(new Frame($body, 'f'), $call, 5, static fn (string $symbol): Term => Term::constant($symbol));
        self::assertSame('A::__construct', $result->literal);
        self::assertSame(0, $engine->context->bodyExpansions);
    }

    public function testMethodCallKeepsAnUnknownReceiverAttachedToItsDependency(): void
    {
        $engine = new Evaluator(new Context(new DefinitionIndex(new Index('s', [])), new EvaluatorConfig(), new Evaluators(), new Budget()));
        $source = new \Deriver\Deriver\Sources\SourceRef('s', 'a.php', 0, 1);
        $body = new \Deriver\Deriver\Evaluator\Index\BodyIndex(new \Deriver\Deriver\Lowerer\Graph\CallableGraph('f', [], [], $source));
        $call = new \Deriver\Deriver\Lowerer\Graph\Instruction('i', 'invoke-method', $source, 'r', ['receiver', 'name']);
        $result = (new \Deriver\Deriver\Evaluator\Invocation\Dispatch($engine))->methodCall(new Frame($body, 'f'), $call, 5, '', static fn (string $symbol, ?Term $receiver): Term => $receiver ?? Term::constant(null));
        self::assertSame('MISSING_DEFINITION', $result->attributes['reason']);
        self::assertSame('receiver', $result->literal);
    }

    public function testDistributeKeepsTheChosenCallableGuardWhenAPolicyEndsTheGroup(): void
    {
        $search = new \Deriver\Deriver\Evaluator\Search\Exploration(id: 'first', version: '1', after: static fn (): \Deriver\Deriver\Evaluator\Search\Decision => \Deriver\Deriver\Evaluator\Search\Decision::Cut);
        $engine = new Evaluator(new Context(new DefinitionIndex(new Index('s', [])), new EvaluatorConfig(), new Evaluators(), new Budget(), $search));
        $source = new \Deriver\Deriver\Sources\SourceRef('s', 'a.php', 0, 1);
        $body = new \Deriver\Deriver\Evaluator\Index\BodyIndex(new \Deriver\Deriver\Lowerer\Graph\CallableGraph('f', [], [], $source));
        $choices = new Choices();
        $input = $choices->make([[Term::constant('a'), ['flag' => true]], [Term::constant('b'), ['flag' => false]]]);
        $result = (new \Deriver\Deriver\Evaluator\Invocation\Dispatch($engine))->distribute(new Frame($body, 'f'), 'function-target', [$input], static fn (array $values): Term => $values[0]);
        $rows = iterator_to_array($choices->alternatives($result), false);
        self::assertCount(1, $rows);
        self::assertSame('a', $rows[0][0]->literal);
        self::assertSame(['flag' => true], $rows[0][1]);
        self::assertSame(1, $engine->context->controller->boundaries[0]->remaining);
    }
}
