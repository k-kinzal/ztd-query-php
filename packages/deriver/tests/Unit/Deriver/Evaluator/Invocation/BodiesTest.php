<?php

declare (strict_types=1);

namespace Tests\Unit\Deriver\Evaluator\Invocation;

use Deriver\Deriver\Contributions;
use Deriver\Deriver\DeriverConfig;
use Deriver\Deriver\Evaluator\Call\CallDecision;
use Deriver\Deriver\Evaluator\Call\CallDescription;
use Deriver\Deriver\Evaluator\Call\CallDescriptor;
use Deriver\Deriver\Evaluator\Call\CallEvaluator;
use Deriver\Deriver\Evaluator\Call\Evaluators;
use Deriver\Deriver\Evaluator\Call\Plan\SemanticPlan;
use Deriver\Deriver\Evaluator\Call\Registrations;
use Deriver\Deriver\Evaluator\Evaluator;
use Deriver\Deriver\Evaluator\EvaluatorConfig;
use Deriver\Deriver\Evaluator\Index\DefinitionIndex;
use Deriver\Deriver\Evaluator\Invocation\Bodies;
use Deriver\Deriver\Evaluator\Micro\ConfiguredEvaluator;
use Deriver\Deriver\Evaluator\Micro\Request;
use Deriver\Deriver\Evaluator\Request\Budget;
use Deriver\Deriver\Evaluator\Scope\Context;
use Deriver\Deriver\Evaluator\Scope\Frame;
use Deriver\Deriver\Evaluator\TargetProfile;
use Deriver\Deriver\Evaluator\Term;
use Deriver\Deriver\Evaluator\TermKind;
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
use Override;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;

#[CoversNothing]
final class BodiesTest extends TestCase
{
    public function testSelectComputesReceiverIdentitiesOnlyForMatchingModels(): void
    {
        $model = new ConfiguredEvaluator('repo', '1', 'function', 'repo::read', static fn (Request $call): Term => Term::constant($call->receiver?->literal));
        $branch = new ConfiguredEvaluator('branch', '1', 'branch', '', static fn (): Term => Term::constant(true));
        $engine = new Evaluator(new Context(new DefinitionIndex(new Index('s', [])), new EvaluatorConfig(evaluators: [$model, $branch]), new Evaluators(), new Budget()));
        $source = new \Deriver\Deriver\Sources\SourceRef('s', 'a.php', 0, 1);
        $body = new \Deriver\Deriver\Evaluator\Index\BodyIndex(new \Deriver\Deriver\Lowerer\Graph\CallableGraph('f', [], [], $source));
        $call = new \Deriver\Deriver\Lowerer\Graph\Instruction('i', 'invoke-method', $source, 'r', ['receiver', 'name']);
        $frame = new Frame($body, 'f');
        $selector = new Bodies($engine);
        $a = new Term(TermKind::Object, 'first');
        $b = new Term(TermKind::Object, 'second');
        self::assertSame($selector->select($frame, $call, 'Other::read', 10, $a), $selector->select($frame, $call, 'Other::read', 10, $b));
        self::assertNull($engine->context->receiverKeys);
        $first = $selector->select($frame, $call, 'Repo::read', 10, $a);
        $second = $selector->select($frame, $call, 'Repo::read', 10, $b);
        self::assertInstanceOf(Term::class, $first->implementation);
        self::assertInstanceOf(Term::class, $second->implementation);
        self::assertSame('first', $first->implementation->literal);
        self::assertSame('second', $second->implementation->literal);
        self::assertSame($first, $selector->select($frame, $call, 'Repo::read', 10, $a));
        self::assertSame(2, $engine->context->evaluatorAttempts);
    }

    public function testSelectSharesOneReplacementAcrossOutputRequests(): void
    {
        $source = 'function work(){return missing();}function target(){return work();}';
        $configuration = new DeriverConfig();
        $budget = new Budget();
        $contributions = new Contributions(evaluators: [new class (new CallDescriptor('work', '1', 'work', replaceSource: true), new SemanticPlan([])) implements CallEvaluator {
            /**
             * @param CallDescriptor $metadata Stable evaluator registration
             * @param SemanticPlan $plan Ordered API semantics
             */
            public function __construct(public readonly CallDescriptor $metadata, public readonly SemanticPlan $plan)
            {
            }
            /**
             * @return CallDescriptor Stable registration
             */
            #[Override]
            public function descriptor(): CallDescriptor
            {
                return $this->metadata;
            }
            /**
             * @param CallDescription $call Selected target
             * @return CallDecision Declarative fixture semantics
             */
            #[Override]
            public function evaluate(CallDescription $call): CallDecision
            {
                return CallDecision::handled($this->plan);
            }
        }]);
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
        $frame = new Frame($graph, 'source:' . $symbol);
        $operation = 'invoke';
        $instruction = array_values(array_filter($frame->graph->definitions, static fn ($instruction): bool => $instruction->operation === $operation))[0] ?? null;
        $call = $instruction;
        self::assertNotNull($call);
        $selector = new Bodies($engine);
        $first = $selector->select($frame, $call, 'work', 32);
        self::assertTrue($first->replacement);
        self::assertSame($first, $selector->select($frame, $call, 'work', 32));
        self::assertSame(1, $engine->context->evaluatorApplications);
        self::assertSame([], $engine->context->bodies);
    }
}
