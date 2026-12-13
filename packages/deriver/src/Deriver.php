<?php

declare(strict_types=1);

namespace Deriver;

use Deriver\Deriver\Candidate\CandidateCollection;
use Deriver\Deriver\Contributions;
use Deriver\Deriver\DeriverConfig;
use Deriver\Deriver\Evaluator\Call\Evaluators;
use Deriver\Deriver\Evaluator\Call\Registrations;
use Deriver\Deriver\Evaluator\Declaration\DeclarationLookup;
use Deriver\Deriver\Evaluator\Declaration\Declarations;
use Deriver\Deriver\Evaluator\EvaluatorConfig;
use Deriver\Deriver\Evaluator\Evidence\Frontier;
use Deriver\Deriver\Evaluator\Index\DefinitionIndex;
use Deriver\Deriver\Evaluator\Index\FunctionNames;
use Deriver\Deriver\Evaluator\Request\EntryPoint;
use Deriver\Deriver\Evaluator\Request\Observation\Observation;
use Deriver\Deriver\Evaluator\Request\Query as AnalysisQuery;
use Deriver\Deriver\Evaluator\Search\Coverage;
use Deriver\Deriver\Evaluator\Search\Exploration;
use Deriver\Deriver\Evaluator\TargetProfile;
use Deriver\Deriver\Evaluator\Term;
use Deriver\Deriver\Lowerer\Declaration\Index;
use Deriver\Deriver\Lowerer\Graph\ExpressionRef;
use Deriver\Deriver\MicroEvaluatorConversion;
use Deriver\Deriver\Parser\Node\File;
use Deriver\Deriver\Parser\Parser;
use Deriver\Deriver\Parser\ParserConfig;
use Deriver\Deriver\Providers\ProviderExpansion;
use Deriver\Deriver\Publication\CandidateQuery;
use Deriver\Deriver\Query;
use Deriver\Deriver\Resolver\Resolver;
use Deriver\Deriver\Selection\CallObservations;
use Deriver\Deriver\Selection\SelectorResolution;
use Deriver\Deriver\SnapshotIdentity;
use Deriver\Deriver\Sources\Collector;
use Deriver\Deriver\Sources\Sources;

/**
 * Derives candidate values repeatedly from one captured set of PHP sources.
 * @visibility public
 * @example Preparing source once for independent queries
 *     $path = tempnam(sys_get_temp_dir(), 'deriver-example-');
 *     file_put_contents($path, '<?php function answer() { return 42; } function other() { return 7; }');
 *     $deriver = \Deriver\Deriver::prepare([$path]);
 *     unlink($path);
 *     $deriver->derive('answer#return')[0]->result // => 42
 *     $deriver->derive('other#return')[0]->result // => 7
 */
final class Deriver
{
    private readonly SelectorResolution $selection;
    private readonly CandidateQuery $evaluation;
    private readonly string $phpVersion;
    /**
     * @var array<string, File> Resolved sources that can be reused for the same language version
     */
    private readonly array $trees;
    /**
     * @var list<EntryPoint> Captured entry inputs
     */
    private readonly array $entries;

    /**
     * Binds a fresh model registry and lowering index to immutable source inputs.
     * @param array<string, File> $previous Reusable trees for this language version
     * @throws Exception\ParserException If a source cannot be parsed
     * @throws Exception\ResolutionException If a source cannot be resolved
     * @throws Exception\InvalidInputException If declarations or registrations conflict
     */
    private function __construct(private readonly Sources $input, DeriverConfig $settings, array $previous = [], ?string $directory = null)
    {
        $target = new TargetProfile($settings->phpVersion, $settings->integerBits, $settings->floatPrecision);
        $providers = new ProviderExpansion($input, array_map(Term::fromNative(...), $settings->environment), $settings->extensions ?? new Contributions());
        $models = $providers->contributions;
        $registrations = new Registrations($models->evaluators, $models->providers, $models->domains, $models->intrinsics, $models->stateSlots);
        $evaluators = new Evaluators($target, $registrations, $settings->standardEvaluators);
        $evaluationConfig = new EvaluatorConfig($target, $providers->environment, $settings->standardEvaluators, array_map((new MicroEvaluatorConversion())->convert(...), $settings->evaluators), $settings->correlatePredicates, $evaluators->refinements !== []);
        $identity = new SnapshotIdentity($providers->input, $evaluationConfig, $evaluators, $providers->manifest);
        $parser = new Parser(new ParserConfig($settings->phpVersion));
        $resolver = new Resolver();
        $trees = [];
        foreach ($providers->input as $source) {
            $path = Deriver\Sources\Path::normalize($source->path);
            if ($source->path !== $path) {
                $source = new Deriver\Sources\Source($path, $source->contents, $source->declarationsOnly);
            }
            $existing = $previous[$source->path] ?? null;
            $trees[$source->path] = $existing !== null && $existing->source->contents === $source->contents && $existing->source->declarationsOnly === $source->declarationsOnly ? $existing : $resolver->resolve($parser->parse($source));
        }
        $program = new Index($identity->id, array_values($trees));
        $diagnostics = $program->diagnostics();
        foreach ($diagnostics as $diagnostic) {
            if ($diagnostic->code === 'INCOMPLETE_SOURCE') {
                throw new Exception\InvalidInputException('Malformed captured PHP in ' . $diagnostic->at->path . ': ' . $diagnostic->operation);
            }
        }
        $snapshot = $identity->snapshot(array_map(Frontier::fromDiagnostic(...), $diagnostics));
        $functions = new FunctionNames($program, $evaluators, $evaluationConfig);
        $this->selection = new SelectorResolution($program, $directory, new CallObservations($program, $evaluators, $functions));
        $this->evaluation = new CandidateQuery(new DefinitionIndex($program, $evaluators->dispatch, $functions), $evaluationConfig, $evaluators, $snapshot);
        $this->trees = $trees;
        $this->phpVersion = $settings->phpVersion;
        $this->entries = $providers->entries;
    }

    /**
     * Captures and parses the selected files without executing application code.
     * Builds reverse indexes for calls, property writes, closure owners and script globals.
     * Function, method and closure bodies are compiled on demand and reused by later queries.
     * The returned instance keeps these contents even if the files later change or disappear.
     * @param list<string>|Sources $files Selected local paths or in-memory source files
     * @param DeriverConfig|null $configuration Independent language and evaluation settings; null selects the defaults
     * @throws Exception\CollectorException If a selected file cannot be collected
     * @throws Exception\ParserException If a selected source cannot be parsed
     * @throws Exception\ResolutionException If a selected source cannot be resolved
     * @throws Exception\InvalidInputException If declarations are incomplete or declarations or evaluator registrations conflict
     */
    public static function prepare(array|Sources $files, ?DeriverConfig $configuration = null): self
    {
        $input = $files instanceof Sources ? $files : (new Collector())->collect($files);
        return new self($input, $configuration ?? DeriverConfig::default());
    }

    /**
     * Applies another model set to the captured bytes. Unchanged files reuse parsed trees
     * for the same language version. Lowered references belong to the new snapshot.
     * @throws Exception\ParserException If a source cannot be parsed
     * @throws Exception\ResolutionException If a source cannot be resolved
     * @throws Exception\InvalidInputException If declarations or registrations conflict
     */
    public function withConfig(DeriverConfig $configuration): self
    {
        return new self($this->input, $configuration, $this->phpVersion === $configuration->phpVersion ? $this->trees : [], $this->selection->directory);
    }

    /**
     * Lists syntactic call occurrences, including unresolved calls with the wildcard.
     * @param string $symbol Function name, method spelling, Class::__construct or *
     * @param string|null $path Optional captured source file
     * @return list<Observation> Queryable occurrences in source order
     */
    public function calls(string $symbol = '*', ?string $path = null): array
    {
        return $this->selection->calls($symbol, $path);
    }

    /**
     * Reads signatures, class facts and the callable inventory without executing source.
     */
    public function declarations(): DeclarationLookup
    {
        return new Declarations($this->selection->program);
    }

    /**
     * @return list<EntryPoint> Captured framework inputs for explicit selection with QueryScope::fromEntrypoints()
     */
    public function entries(): array
    {
        return $this->entries;
    }

    /**
     * @return list<ExpressionRef> Definitions at the exact half-open byte range in one callable
     */
    public function expressions(string $callable, int $start, int $end): array
    {
        $body = $this->selection->program->callable($callable);
        $expressions = [];
        foreach ($body->blocks ?? [] as $block) {
            foreach ($block->instructions as $instruction) {
                if ($instruction->source->start === $start && $instruction->source->end === $end && $instruction->result !== '') {
                    $expressions[] = new ExpressionRef($instruction->source, $callable, $instruction->result);
                }
            }
        }
        return $expressions;
    }

    /**
     * Converts a configured coverage name into a query policy.
     * @throws Exception\InvalidInputException If the mode is unknown
     */
    public static function coverage(string $mode): Exploration
    {
        $coverage = Coverage::tryFrom($mode);
        if ($coverage === null) {
            throw new Exception\InvalidInputException('coverage must be witnesses or origins.');
        }
        return new Exploration($coverage);
    }

    /**
     * Answers a selector or typed observation with fresh traversal state.
     * Each result owns its evidence and coverage report.
     * @throws Exception\InvalidInputException If the query cannot identify a supported target
     */
    public function derive(string|AnalysisQuery $query, Exploration $exploration = new Exploration()): CandidateCollection
    {
        $request = is_string($query) ? $this->selection->resolve(Query::parse($query)) : $query;
        return $this->evaluation->derive($request, $exploration);
    }
}
