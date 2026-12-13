<?php

declare (strict_types=1);

namespace Tests\Unit\Deriver\Evaluator\Memory;

use Deriver\Deriver\Contributions;
use Deriver\Deriver\DeriverConfig;
use Deriver\Deriver\Evaluator\Call\BoundInstruction;
use Deriver\Deriver\Evaluator\Call\Evaluators;
use Deriver\Deriver\Evaluator\Call\Registrations;
use Deriver\Deriver\Evaluator\Call\State\StateSlot;
use Deriver\Deriver\Evaluator\Evaluator;
use Deriver\Deriver\Evaluator\EvaluatorConfig;
use Deriver\Deriver\Evaluator\Index\DefinitionIndex;
use Deriver\Deriver\Evaluator\Memory\Slots;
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
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;

#[CoversNothing]
final class SlotsTest extends TestCase
{
    public function testReadRetainsAnExternalStateReference(): void
    {
        $source = 'function target($x){return $x;}';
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
        $e = new Evaluator(new Context(new DefinitionIndex($program), $settings, $evaluators, $budget));
        $symbol = 'target';
        $graph = $e->context->index->graph($symbol);
        self::assertNotNull($graph);
        $f = new Frame($graph, 'source:' . $symbol);
        $operation = 'read';
        $instruction = array_values(array_filter($f->graph->definitions, static fn ($instruction): bool => $instruction->operation === $operation))[0] ?? null;
        $local = $instruction;
        self::assertNotNull($local);
        $a = new BoundInstruction('slot', 'evaluator-state-address', $f->graph->body->source, operands: [$local->result], name: 'example.state');
        $v = (new Slots($e))->read($f, $a, 64);
        self::assertSame(TermKind::StateRead, $v->kind);
        self::assertSame('EXTERNAL_STATE', $v->operands[1]->attributes['reason']);
    }
    public function testBeforeUsesOnlyTheRequestedAllocatedDefault(): void
    {
        $source = 'function target(){return 1;}';
        $configuration = new DeriverConfig();
        $budget = new Budget();
        $contributions = new Contributions(stateSlots: [new StateSlot('example.count', 'int', Term::constant(3))]);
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
        $e = new Evaluator(new Context(new DefinitionIndex($program), $settings, $evaluators, $budget));
        $symbol = 'target';
        $graph = $e->context->index->graph($symbol);
        self::assertNotNull($graph);
        $v = (new Slots($e))->before(new Frame($graph, 'source:' . $symbol), new Term(TermKind::Object, 'allocation'), 'example.count', 0, 0, 64);
        self::assertSame(3, $v->native());
    }
    public function testEffectIgnoresUnmodeledUnrelatedSlots(): void
    {
        $source = 'function target($x){return $x->missing();}';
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
        $e = new Evaluator(new Context(new DefinitionIndex($program), $settings, $evaluators, $budget));
        $symbol = 'target';
        $graph = $e->context->index->graph($symbol);
        self::assertNotNull($graph);
        $f = new Frame($graph, 'source:' . $symbol);
        $operation = 'invoke-method';
        $instruction = array_values(array_filter($f->graph->definitions, static fn ($instruction): bool => $instruction->operation === $operation))[0] ?? null;
        self::assertNotNull($instruction);
        self::assertNull((new Slots($e))->effect($f, $instruction, 'example.slot', 64));
    }
    public function testInitialRetainsTheExternalReceiver(): void
    {
        $source = 'function target($x){return $x+2;}';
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
        $e = new Evaluator(new Context(new DefinitionIndex($program), $settings, $evaluators, $budget));
        $receiver = Term::parameter('external', 'Box');
        $symbol = 'target';
        $graph = $e->context->index->graph($symbol);
        self::assertNotNull($graph);
        $v = (new Slots($e))->initial(new Frame($graph, 'source:' . $symbol), $receiver, 'example.slot');
        self::assertSame($receiver, $v->operands[0]);
    }

    public function testCopiedKeepsMissingInitialStateOpen(): void
    {
        $engine = new Evaluator(new Context(new DefinitionIndex(new Index('s', [])), new EvaluatorConfig(), new Evaluators(), new Budget()));
        $source = new \Deriver\Deriver\Sources\SourceRef('s', 'a.php', 0, 1);
        $body = new \Deriver\Deriver\Evaluator\Index\BodyIndex(new \Deriver\Deriver\Lowerer\Graph\CallableGraph('f', [], [], $source));
        $copy = (new Slots($engine))->copied(new Frame($body, 'f'), Term::parameter('copy'), 'cache.ttl', 0, 0, 5);
        self::assertSame(TermKind::StateRead, $copy->kind);
        self::assertSame('EXTERNAL_STATE', $copy->operands[1]->attributes['reason']);
    }

    public function testReachesAnAllocatedObjectPassedToACall(): void
    {
        $source = 'function target(){$box = new Box(); other(1); scope($box); return 1;}';
        $configuration = new DeriverConfig();
        $budget = new Budget();
        $contributions = new Contributions(stateSlots: [new StateSlot('example.log', 'array', Term::array([]))]);
        $target = new TargetProfile($configuration->phpVersion, $configuration->integerBits, $configuration->floatPrecision);
        $providers = new ProviderExpansion(new Sources([new Source('candidate.php', '<?php ' . $source)]), array_map(Term::fromNative(...), $configuration->environment), $contributions);
        $contributions1 = $providers->contributions;
        $evaluators = new Evaluators(new TargetProfile($configuration->phpVersion, $configuration->integerBits, $configuration->floatPrecision), new Registrations($contributions1->evaluators, $contributions1->providers, $contributions1->domains, $contributions1->intrinsics, $contributions1->stateSlots), $configuration->standardEvaluators);
        $settings = new EvaluatorConfig($target, $providers->environment, $configuration->standardEvaluators, array_map((new MicroEvaluatorConversion())->convert(...), $configuration->evaluators));
        $input = $providers->input;
        $parser = new Parser(new ParserConfig($target->version));
        $trees = array_map(static fn (Source $source1): File => (new Resolver())->resolve($parser->parse(new Source(Path::normalize($source1->path), $source1->contents, $source1->declarationsOnly))), iterator_to_array($input, false));
        $e = new Evaluator(new Context(new DefinitionIndex(new Index('test', $trees)), $settings, $evaluators, $budget));
        $graph = $e->context->index->graph('target');
        self::assertNotNull($graph);
        $f = new Frame($graph, 'source:target');
        $allocation = array_values(array_filter($f->graph->definitions, static fn ($instruction): bool => $instruction->operation === 'new'))[0] ?? null;
        $call = array_values(array_filter($f->graph->definitions, static fn ($instruction): bool => $instruction->operation === 'invoke'))[0] ?? null;
        self::assertNotNull($allocation);
        self::assertNotNull($call);
        $object = $e->value($f, $allocation->result, 64);
        self::assertSame(TermKind::Object, $object->kind);
        $calls = array_values(array_filter($f->graph->definitions, static fn ($instruction): bool => $instruction->operation === 'invoke'));
        self::assertCount(2, $calls);
        $slots = new Slots($e);
        self::assertFalse($slots->reaches($f, $calls[0], $object, 64));
        self::assertTrue($slots->reaches($f, $calls[1], $object, 64));
        self::assertTrue($slots->reaches($f, $allocation, $object, 64));
        self::assertFalse($slots->reaches($f, $calls[1], new Term(TermKind::Object, 'elsewhere'), 64));
    }
    public function testAllocatedByMatchesOnlyTheAllocatingInstruction(): void
    {
        $source = 'function target(){$box = new Box(); other($box); return 1;}';
        $configuration = new DeriverConfig();
        $budget = new Budget();
        $contributions = new Contributions(stateSlots: [new StateSlot('example.log', 'array', Term::array([]))]);
        $target = new TargetProfile($configuration->phpVersion, $configuration->integerBits, $configuration->floatPrecision);
        $providers = new ProviderExpansion(new Sources([new Source('candidate.php', '<?php ' . $source)]), array_map(Term::fromNative(...), $configuration->environment), $contributions);
        $contributions1 = $providers->contributions;
        $evaluators = new Evaluators(new TargetProfile($configuration->phpVersion, $configuration->integerBits, $configuration->floatPrecision), new Registrations($contributions1->evaluators, $contributions1->providers, $contributions1->domains, $contributions1->intrinsics, $contributions1->stateSlots), $configuration->standardEvaluators);
        $settings = new EvaluatorConfig($target, $providers->environment, $configuration->standardEvaluators, array_map((new MicroEvaluatorConversion())->convert(...), $configuration->evaluators));
        $input = $providers->input;
        $parser = new Parser(new ParserConfig($target->version));
        $trees = array_map(static fn (Source $source1): File => (new Resolver())->resolve($parser->parse(new Source(Path::normalize($source1->path), $source1->contents, $source1->declarationsOnly))), iterator_to_array($input, false));
        $e = new Evaluator(new Context(new DefinitionIndex(new Index('test', $trees)), $settings, $evaluators, $budget));
        $graph = $e->context->index->graph('target');
        self::assertNotNull($graph);
        $f = new Frame($graph, 'source:target');
        $allocation = array_values(array_filter($f->graph->definitions, static fn ($instruction): bool => $instruction->operation === 'new'))[0] ?? null;
        $call = array_values(array_filter($f->graph->definitions, static fn ($instruction): bool => $instruction->operation === 'invoke'))[0] ?? null;
        self::assertNotNull($allocation);
        self::assertNotNull($call);
        $object = $e->value($f, $allocation->result, 64);
        self::assertSame(TermKind::Object, $object->kind);
        $slots = new Slots($e);
        self::assertTrue($slots->allocatedBy($f, $allocation->result, $object));
        self::assertFalse($slots->allocatedBy($f, $call->result, $object));
        self::assertFalse($slots->allocatedBy($f, $allocation->result, new Term(TermKind::Object, 'elsewhere')));
    }
    public function testThroughLeavesTheSlotUnknownAfterAnUnavailableCallee(): void
    {
        $source = 'function target(){$box = new Box(); missing($box); return 1;}';
        $configuration = new DeriverConfig();
        $budget = new Budget();
        $contributions = new Contributions(stateSlots: [new StateSlot('example.log', 'array', Term::array([]))]);
        $target = new TargetProfile($configuration->phpVersion, $configuration->integerBits, $configuration->floatPrecision);
        $providers = new ProviderExpansion(new Sources([new Source('candidate.php', '<?php ' . $source)]), array_map(Term::fromNative(...), $configuration->environment), $contributions);
        $contributions1 = $providers->contributions;
        $evaluators = new Evaluators(new TargetProfile($configuration->phpVersion, $configuration->integerBits, $configuration->floatPrecision), new Registrations($contributions1->evaluators, $contributions1->providers, $contributions1->domains, $contributions1->intrinsics, $contributions1->stateSlots), $configuration->standardEvaluators);
        $settings = new EvaluatorConfig($target, $providers->environment, $configuration->standardEvaluators, array_map((new MicroEvaluatorConversion())->convert(...), $configuration->evaluators));
        $input = $providers->input;
        $parser = new Parser(new ParserConfig($target->version));
        $trees = array_map(static fn (Source $source1): File => (new Resolver())->resolve($parser->parse(new Source(Path::normalize($source1->path), $source1->contents, $source1->declarationsOnly))), iterator_to_array($input, false));
        $e = new Evaluator(new Context(new DefinitionIndex(new Index('test', $trees)), $settings, $evaluators, $budget));
        $graph = $e->context->index->graph('target');
        self::assertNotNull($graph);
        $f = new Frame($graph, 'source:target');
        $allocation = array_values(array_filter($f->graph->definitions, static fn ($instruction): bool => $instruction->operation === 'new'))[0] ?? null;
        $call = array_values(array_filter($f->graph->definitions, static fn ($instruction): bool => $instruction->operation === 'invoke'))[0] ?? null;
        self::assertNotNull($allocation);
        self::assertNotNull($call);
        $object = $e->value($f, $allocation->result, 64);
        self::assertSame(TermKind::Object, $object->kind);
        $value = (new Slots($e))->through($f, $call, $object, 'example.log', 64);
        self::assertSame(TermKind::StateRead, $value->kind);
        self::assertSame('UNKNOWN_EFFECT', $value->attributes['reason']);
    }
    public function testInstructionContinuesPastACallThatDoesNotHoldTheObject(): void
    {
        $source = 'function target(){$box = new Box(); other(1); return 1;}';
        $configuration = new DeriverConfig();
        $budget = new Budget();
        $contributions = new Contributions(stateSlots: [new StateSlot('example.log', 'array', Term::array([]))]);
        $target = new TargetProfile($configuration->phpVersion, $configuration->integerBits, $configuration->floatPrecision);
        $providers = new ProviderExpansion(new Sources([new Source('candidate.php', '<?php ' . $source)]), array_map(Term::fromNative(...), $configuration->environment), $contributions);
        $contributions1 = $providers->contributions;
        $evaluators = new Evaluators(new TargetProfile($configuration->phpVersion, $configuration->integerBits, $configuration->floatPrecision), new Registrations($contributions1->evaluators, $contributions1->providers, $contributions1->domains, $contributions1->intrinsics, $contributions1->stateSlots), $configuration->standardEvaluators);
        $settings = new EvaluatorConfig($target, $providers->environment, $configuration->standardEvaluators, array_map((new MicroEvaluatorConversion())->convert(...), $configuration->evaluators));
        $input = $providers->input;
        $parser = new Parser(new ParserConfig($target->version));
        $trees = array_map(static fn (Source $source1): File => (new Resolver())->resolve($parser->parse(new Source(Path::normalize($source1->path), $source1->contents, $source1->declarationsOnly))), iterator_to_array($input, false));
        $e = new Evaluator(new Context(new DefinitionIndex(new Index('test', $trees)), $settings, $evaluators, $budget));
        $graph = $e->context->index->graph('target');
        self::assertNotNull($graph);
        $f = new Frame($graph, 'source:target');
        $allocation = array_values(array_filter($f->graph->definitions, static fn ($instruction): bool => $instruction->operation === 'new'))[0] ?? null;
        $call = array_values(array_filter($f->graph->definitions, static fn ($instruction): bool => $instruction->operation === 'invoke'))[0] ?? null;
        self::assertNotNull($allocation);
        self::assertNotNull($call);
        $object = $e->value($f, $allocation->result, 64);
        self::assertSame(TermKind::Object, $object->kind);
        $slots = new Slots($e);
        self::assertNull($slots->instruction($f, $call, $object, 'example.log', 0, 0, 64));
        self::assertSame([], $slots->instruction($f, $allocation, $object, 'example.log', 0, 0, 64)?->native());
    }
    public function testEntryUsesTheInitialValueWithoutAnInvokingCall(): void
    {
        $source = 'function target(){$box = new Box(); other(1); return 1;}';
        $configuration = new DeriverConfig();
        $budget = new Budget();
        $contributions = new Contributions(stateSlots: [new StateSlot('example.log', 'array', Term::array([]))]);
        $target = new TargetProfile($configuration->phpVersion, $configuration->integerBits, $configuration->floatPrecision);
        $providers = new ProviderExpansion(new Sources([new Source('candidate.php', '<?php ' . $source)]), array_map(Term::fromNative(...), $configuration->environment), $contributions);
        $contributions1 = $providers->contributions;
        $evaluators = new Evaluators(new TargetProfile($configuration->phpVersion, $configuration->integerBits, $configuration->floatPrecision), new Registrations($contributions1->evaluators, $contributions1->providers, $contributions1->domains, $contributions1->intrinsics, $contributions1->stateSlots), $configuration->standardEvaluators);
        $settings = new EvaluatorConfig($target, $providers->environment, $configuration->standardEvaluators, array_map((new MicroEvaluatorConversion())->convert(...), $configuration->evaluators));
        $input = $providers->input;
        $parser = new Parser(new ParserConfig($target->version));
        $trees = array_map(static fn (Source $source1): File => (new Resolver())->resolve($parser->parse(new Source(Path::normalize($source1->path), $source1->contents, $source1->declarationsOnly))), iterator_to_array($input, false));
        $e = new Evaluator(new Context(new DefinitionIndex(new Index('test', $trees)), $settings, $evaluators, $budget));
        $graph = $e->context->index->graph('target');
        self::assertNotNull($graph);
        $f = new Frame($graph, 'source:target');
        $allocation = array_values(array_filter($f->graph->definitions, static fn ($instruction): bool => $instruction->operation === 'new'))[0] ?? null;
        $call = array_values(array_filter($f->graph->definitions, static fn ($instruction): bool => $instruction->operation === 'invoke'))[0] ?? null;
        self::assertNotNull($allocation);
        self::assertNotNull($call);
        $object = $e->value($f, $allocation->result, 64);
        self::assertSame(TermKind::Object, $object->kind);
        self::assertSame([], (new Slots($e))->entry($f, $object, 'example.log', 64)->native());
        self::assertSame(TermKind::StateRead, (new Slots($e))->entry($f, new Term(TermKind::Parameter, 'box'), 'example.log', 64)->kind);
    }

    public function testCapturedReadsTheValuesAClosureCapturedWhenItWasCreated(): void
    {
        $source = new Source('captures.php', '<?php function f() { $a = "x"; $g = function () use ($a) { return $a; }; $h = fn () => 1; return [$g, $h]; }');
        $tree = (new Resolver())->resolve((new Parser(new ParserConfig('8.3')))->parse($source));
        $context = new Context(new DefinitionIndex(new Index('captures', [$tree])), new EvaluatorConfig(), new Evaluators(), new Budget());
        $graph = $context->index->graph('f');
        self::assertNotNull($graph);
        $engine = new Evaluator($context);
        $frame = new Frame($graph, 'source:f');
        $closures = array_values(array_map(static fn (\Deriver\Deriver\Lowerer\Graph\Instruction $instruction): Term => $engine->value($frame, $instruction->result, 64), array_filter($graph->definitions, static fn (\Deriver\Deriver\Lowerer\Graph\Instruction $instruction): bool => $instruction->operation === 'closure')));
        self::assertCount(2, $closures);
        self::assertSame([['x'], []], array_map(static fn (Term $closure): array => array_map(static fn (Term $value): mixed => $value->literal, (new Slots($engine))->captured($frame, $closure, 64)), $closures));
        self::assertSame([], (new Slots($engine))->captured($frame, Term::constant('x'), 64));
    }
}
