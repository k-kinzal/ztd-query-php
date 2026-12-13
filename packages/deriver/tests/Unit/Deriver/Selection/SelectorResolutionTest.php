<?php

declare (strict_types=1);

namespace Tests\Unit\Deriver\Selection;

use Deriver\Deriver\Contributions;
use Deriver\Deriver\DeriverConfig;
use Deriver\Deriver\Evaluator\Call\Evaluators;
use Deriver\Deriver\Evaluator\Call\Registrations;
use Deriver\Deriver\Evaluator\EvaluatorConfig;
use Deriver\Deriver\Evaluator\Evidence\Frontier;
use Deriver\Deriver\Evaluator\Index\DefinitionIndex;
use Deriver\Deriver\Evaluator\Request\ParameterQuery;
use Deriver\Deriver\Evaluator\Request\ReturnQuery;
use Deriver\Deriver\Evaluator\TargetProfile;
use Deriver\Deriver\Evaluator\Term;
use Deriver\Deriver\Lowerer\Declaration\Index;
use Deriver\Deriver\MicroEvaluatorConversion;
use Deriver\Deriver\Parser\Node\File;
use Deriver\Deriver\Parser\Parser;
use Deriver\Deriver\Parser\ParserConfig;
use Deriver\Deriver\Providers\ProviderExpansion;
use Deriver\Deriver\Publication\CandidateQuery;
use Deriver\Deriver\Query;
use Deriver\Deriver\Resolver\Resolver;
use Deriver\Deriver\Selection\SelectorResolution;
use Deriver\Deriver\SnapshotIdentity;
use Deriver\Deriver\Sources\Path;
use Deriver\Deriver\Sources\Source;
use Deriver\Deriver\Sources\Sources;
use Deriver\Exception\InvalidInputException;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversNothing]
final class SelectorResolutionTest extends TestCase
{
    public function testResolveBindsSymbolSelectors(): void
    {
        $prepared1Input = new Sources([new Source('a.php', '<?php function f($id){return $id;}')]);
        $prepared1Configuration = new DeriverConfig();
        $prepared1Contributions = new Contributions();
        $prepared1Target = new TargetProfile($prepared1Configuration->phpVersion, $prepared1Configuration->integerBits, $prepared1Configuration->floatPrecision);
        $prepared1Providers = new ProviderExpansion($prepared1Input, array_map(Term::fromNative(...), $prepared1Configuration->environment), $prepared1Contributions);
        $contributions = $prepared1Providers->contributions;
        $prepared1Evaluators = new Evaluators(new TargetProfile($prepared1Configuration->phpVersion, $prepared1Configuration->integerBits, $prepared1Configuration->floatPrecision), new Registrations($contributions->evaluators, $contributions->providers, $contributions->domains, $contributions->intrinsics, $contributions->stateSlots), $prepared1Configuration->standardEvaluators);
        $prepared1Settings = new EvaluatorConfig($prepared1Target, $prepared1Providers->environment, $prepared1Configuration->standardEvaluators, array_map((new MicroEvaluatorConversion())->convert(...), $prepared1Configuration->evaluators));
        $prepared1Identity = new SnapshotIdentity($prepared1Providers->input, $prepared1Settings, $prepared1Evaluators, $prepared1Providers->manifest);
        $snapshotId = $prepared1Identity->id;
        $input = $prepared1Providers->input;
        $parser = new Parser(new ParserConfig($prepared1Target->version));
        $trees = array_map(static fn (Source $source): File => (new Resolver())->resolve($parser->parse(new Source(Path::normalize($source->path), $source->contents, $source->declarationsOnly))), iterator_to_array($input, false));
        $prepared1Program = new Index($snapshotId, $trees);
        $prepared1Snapshot = $prepared1Identity->snapshot(array_map(Frontier::fromDiagnostic(...), $prepared1Program->diagnostics()));
        $session = new CandidateQuery(new DefinitionIndex($prepared1Program), $prepared1Settings, $prepared1Evaluators, $prepared1Snapshot);
        $resolver = new SelectorResolution($prepared1Program);
        self::assertEquals(new ReturnQuery('f'), $resolver->resolve(Query::parse('f#return')));
        self::assertEquals(new ParameterQuery('f', 'id'), $resolver->resolve(Query::parse('f#parameter(id)')));
    }
    public function testCallAtSelectsAnExactCallAmongCallsOnTheSameLine(): void
    {
        $prepared2Input = new Sources([new Source('a.php', '<?php sink(1); sink(2);')]);
        $prepared2Configuration = new DeriverConfig();
        $prepared2Contributions = new Contributions();
        $prepared2Target = new TargetProfile($prepared2Configuration->phpVersion, $prepared2Configuration->integerBits, $prepared2Configuration->floatPrecision);
        $prepared2Providers = new ProviderExpansion($prepared2Input, array_map(Term::fromNative(...), $prepared2Configuration->environment), $prepared2Contributions);
        $contributions = $prepared2Providers->contributions;
        $prepared2Evaluators = new Evaluators(new TargetProfile($prepared2Configuration->phpVersion, $prepared2Configuration->integerBits, $prepared2Configuration->floatPrecision), new Registrations($contributions->evaluators, $contributions->providers, $contributions->domains, $contributions->intrinsics, $contributions->stateSlots), $prepared2Configuration->standardEvaluators);
        $prepared2Settings = new EvaluatorConfig($prepared2Target, $prepared2Providers->environment, $prepared2Configuration->standardEvaluators, array_map((new MicroEvaluatorConversion())->convert(...), $prepared2Configuration->evaluators));
        $prepared2Identity = new SnapshotIdentity($prepared2Providers->input, $prepared2Settings, $prepared2Evaluators, $prepared2Providers->manifest);
        $snapshotId = $prepared2Identity->id;
        $input = $prepared2Providers->input;
        $parser = new Parser(new ParserConfig($prepared2Target->version));
        $trees = array_map(static fn (Source $source): File => (new Resolver())->resolve($parser->parse(new Source(Path::normalize($source->path), $source->contents, $source->declarationsOnly))), iterator_to_array($input, false));
        $prepared2Program = new Index($snapshotId, $trees);
        $prepared2Snapshot = $prepared2Identity->snapshot(array_map(Frontier::fromDiagnostic(...), $prepared2Program->diagnostics()));
        $session = new CandidateQuery(new DefinitionIndex($prepared2Program), $prepared2Settings, $prepared2Evaluators, $prepared2Snapshot);
        $call = (new SelectorResolution($prepared2Program))->callAt(Query::parse('a.php:1:16#argument(0)'));
        self::assertSame(15, $call->source->start);
        self::assertSame('sink', $call->target);
    }
    #[DataProvider('providerInvalidSelections')]
    public function testResolveRejectsUnsupportedOrMissingTargets(string $query): void
    {
        $prepared3Input = new Sources([new Source('a.php', '<?php function f($id){return $id;} sink(1);')]);
        $prepared3Configuration = new DeriverConfig();
        $prepared3Contributions = new Contributions();
        $prepared3Target = new TargetProfile($prepared3Configuration->phpVersion, $prepared3Configuration->integerBits, $prepared3Configuration->floatPrecision);
        $prepared3Providers = new ProviderExpansion($prepared3Input, array_map(Term::fromNative(...), $prepared3Configuration->environment), $prepared3Contributions);
        $contributions = $prepared3Providers->contributions;
        $prepared3Evaluators = new Evaluators(new TargetProfile($prepared3Configuration->phpVersion, $prepared3Configuration->integerBits, $prepared3Configuration->floatPrecision), new Registrations($contributions->evaluators, $contributions->providers, $contributions->domains, $contributions->intrinsics, $contributions->stateSlots), $prepared3Configuration->standardEvaluators);
        $prepared3Settings = new EvaluatorConfig($prepared3Target, $prepared3Providers->environment, $prepared3Configuration->standardEvaluators, array_map((new MicroEvaluatorConversion())->convert(...), $prepared3Configuration->evaluators));
        $prepared3Identity = new SnapshotIdentity($prepared3Providers->input, $prepared3Settings, $prepared3Evaluators, $prepared3Providers->manifest);
        $snapshotId = $prepared3Identity->id;
        $input = $prepared3Providers->input;
        $parser = new Parser(new ParserConfig($prepared3Target->version));
        $trees = array_map(static fn (Source $source): File => (new Resolver())->resolve($parser->parse(new Source(Path::normalize($source->path), $source->contents, $source->declarationsOnly))), iterator_to_array($input, false));
        $prepared3Program = new Index($snapshotId, $trees);
        $prepared3Snapshot = $prepared3Identity->snapshot(array_map(Frontier::fromDiagnostic(...), $prepared3Program->diagnostics()));
        $session = new CandidateQuery(new DefinitionIndex($prepared3Program), $prepared3Settings, $prepared3Evaluators, $prepared3Snapshot);
        $this->expectException(InvalidInputException::class);
        (new SelectorResolution($prepared3Program))->resolve(Query::parse($query));
    }
    /**
     * @return iterable<string, array{string}>
     */
    public static function providerInvalidSelections(): iterable
    {
        foreach (['missing#return', 'f#return(id)', 'f#parameter', 'f#parameter(0)', 'f#parameter(id,extra)', 'f#unknown', 'f#argument(0)', 'a.php:1:1#return', 'a.php:1:1#argument', 'a.php:1:1#argument(0)', 'missing.php:1:34#argument(0)', 'a.php:1:36#argument(1)'] as $query) {
            yield $query => [$query];
        }
    }

    public function testCallsFilterByFileBeforeOpeningOtherBodies(): void
    {
        $parser = new Parser(new ParserConfig('8.3'));
        $index = new Index('s', [
            (new Resolver())->resolve($parser->parse(new Source('a.php', '<?php function f(){sink();}'))),
            (new Resolver())->resolve($parser->parse(new Source('b.php', '<?php function g(){sink();}'))),
        ]);
        $resolver = new SelectorResolution($index, '/project');
        self::assertSame('g', $resolver->calls('sink', '/project/b.php')[0]->callable);
        self::assertSame(1, $index->graphCount());
    }

    public function testPositionsKeepMultipleCallsStartingAtTheSameByte(): void
    {
        $source = new Source('f.php', '<?php function f($x){$x->a()->b();}');
        $index = new Index('s', [(new Resolver())->resolve((new Parser(new ParserConfig('8.3')))->parse($source))]);
        $resolver = new SelectorResolution($index, '/project');
        self::assertCount(2, $resolver->positions('f')['1:22']);
        self::assertSame([], $resolver->positions('missing'));
    }

    public function testAbsoluteResolvesAgainstCapturedDirectory(): void
    {
        $resolver = new SelectorResolution(new Index('s', []), '/project');
        self::assertSame('/project/a.php', $resolver->absolute('src/../a.php'));
        self::assertSame('/other/a.php', $resolver->absolute('/other/a.php'));
    }
}
