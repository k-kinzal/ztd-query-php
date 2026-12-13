<?php

declare(strict_types=1);

namespace SqlCatalog\Core\Analysis;

use Deriver\Deriver;
use Deriver\Deriver\BranchEvaluators;
use Deriver\Deriver\Contributions;
use Deriver\Deriver\DeriverConfig;
use Deriver\Deriver\Evaluator\Declaration\DeclarationLookup;
use Deriver\Deriver\Evaluator\Request\Observation\Observation;
use Deriver\Deriver\Evaluator\Term;
use Deriver\Deriver\Evaluator\TermKind;
use Deriver\Deriver\Sources\Source;
use Deriver\Deriver\Sources\Sources;
use SqlCatalog\Core\Analysis\FunctionModel\ModelEvaluators;
use SqlCatalog\Core\Analysis\FunctionModel\Registry;
use SqlCatalog\Core\Analysis\Sink\SinkModels;
use SqlCatalog\Core\Analysis\Term\Domains;
use SqlCatalog\Core\Extension\Model\ModelContext;
use SqlCatalog\Core\Extension\Model\ModelProviderInterface;
use SqlCatalog\Core\Extension\Model\ModelSet;
use SqlCatalog\Core\Php\ClassShape;
use SqlCatalog\Core\Php\ProgramIndex;
use SqlCatalog\Core\Sql\StatementKind;

/**
 * Finds the database calls of a source tree and reads what each one sends.
 *
 * The source is handed to the deriver with a model of every database call the
 * enabled extensions recognise. Each call written with a database call's name
 * is then asked for the value it returns: a modelled call returns a record of
 * the statement text and the values it sends, which the site reader splits
 * into statements and their parameter sets.
 *
 * @visibility public
 *
 * @example Reading a query
 *     $spec = new \SqlCatalog\Core\Extension\SinkSpec('pdo.query', \SqlCatalog\Core\Extension\SinkCallKind::Method, 'PDO', 'query', \SqlCatalog\Core\Extension\SinkRole::Query, sqlParameter: 0);
 *     $reader = new \SqlCatalog\Core\Analysis\SourceReader(new \SqlCatalog\Core\Analysis\Sink\SinkModels([$spec]));
 *     $records = $reader->analyze(['a.php' => '<?php function f(PDO $db) { $db->query("SELECT 1"); }']);
 *     $records[0]->pattern->display() // => 'SELECT 1'
 */
final class SourceReader
{
    /**
     * @param SinkModels $sinks The database calls the enabled extensions recognise
     * @param list<ModelProviderInterface> $providers The extensions that model calls themselves
     * @param array<string, string> $globals Global variables the extensions know the class of, by name
     * @param Registry $functions The function models that read calls the deriver leaves unevaluated
     * @param string|null $dialect The SQL grammar selected for framework builders
     * @param ProgramIndex|null $index The declarations of the sources, for extensions that read them
     */
    public function __construct(
        private readonly SinkModels $sinks,
        private readonly array $providers = [],
        private readonly array $globals = [],
        private readonly EvaluationBudget $budget = new EvaluationBudget(),
        private readonly Registry $functions = new Registry(),
        private readonly ?string $dialect = null,
        private readonly ?ProgramIndex $index = null,
    ) {
    }

    /**
     * The statements every database call in the sources sends.
     *
     * @param array<string, string> $sources Source text, keyed by the path reported
     * @return list<StatementRecord>
     */
    public function analyze(array $sources): array
    {
        if ($sources === []) {
            return [];
        }
        $deriver = Deriver::prepare(new Sources(array_map(static fn (string $path, string $code): Source => new Source($path, $code), array_keys($sources), array_values($sources))));
        $models = $this->models($deriver);
        $deriver = $deriver->withConfig($this->configuration($deriver, $models, $sources));
        $sites = $this->sites($deriver, $this->sinkModels($models));
        $functions = [];
        foreach ($sites as $site) {
            $functions[$site->source->path . ':' . $site->source->start] = SiteReader::function($site->callable);
        }
        $reader = new SiteReader(new Domains($this->functions, passes: max(0, $this->budget->maxLoopPasses)), $models->compilers, $this->budget, $this->kinds(), $functions);
        $records = [];
        foreach ($sites as $site) {
            array_push($records, ...$reader->read($deriver, $site, $sources[$site->source->path] ?? '', $this->sinks->carriesText($site->target), $this->sinks->functionSink($site->target)));
        }

        return $records;
    }

    /**
     * The sinks with what the extensions and the declarations of the source tell about classes.
     */
    public function sinkModels(ModelSet $models): SinkModels
    {
        $classes = array_values(array_map(static fn (ClassShape $class): string => $class->name, $this->index->classes ?? []));

        return new SinkModels($this->sinks->sinks, $models->ancestors, $classes);
    }

    /**
     * The kind each sink implies when the text does not say.
     *
     * @return array<string, StatementKind>
     */
    public function kinds(): array
    {
        $kinds = [];
        foreach ($this->sinks->sinks as $sink) {
            if ($sink->kind !== null) {
                $kinds[$sink->id] = $sink->kind;
            }
        }

        return $kinds;
    }

    /**
     * The models the extensions build for these sources.
     */
    public function models(Deriver $deriver): ModelSet
    {
        $context = new ModelContext($this->index ?? new ProgramIndex(), $deriver->declarations(), $this->dialect);
        $models = new ModelSet();
        foreach ($this->providers as $provider) {
            $models = $models->merge($provider->models($context));
        }

        return $models;
    }

    /**
     * The deriver configuration with every model installed.
     *
     * @param array<string, string> $sources Source text, read for `@var` tags on `global` statements
     */
    public function configuration(Deriver $deriver, ModelSet $models, array $sources = []): DeriverConfig
    {
        $sinks = $this->sinkModels($models);
        $environment = [];
        foreach ($this->globals + $this->documentedGlobals($deriver->declarations()) + $this->annotatedGlobals($sources) as $variable => $class) {
            $environment['$' . ltrim($variable, '$')] = new Term(TermKind::Object, 'sql-catalog:global:' . $variable, [], ['type' => $class, 'class' => $class]);
        }

        return new DeriverConfig(
            evaluators: array_merge(BranchEvaluators::truth(), (new ModelEvaluators($this->functions))->evaluators(), $sinks->prepares($deriver->declarations()), $models->evaluators),
            extensions: new Contributions(
                evaluators: array_merge($sinks->evaluators($deriver->declarations()), $models->calls),
                stateSlots: array_merge($sinks->slots(), $models->slots),
                environment: $environment,
                providers: [new Implementations($this->index ?? new ProgramIndex())],
            ),
            correlatePredicates: true,
        );
    }

    /**
     * The globals the source documents with an `@global Class $name` tag on a function or method.
     *
     * @return array<string, string>
     */
    public function documentedGlobals(DeclarationLookup $declarations): array
    {
        $globals = [];
        foreach ($declarations->symbols() as $symbol) {
            $comment = $declarations->signature($symbol)->docComment ?? '';
            preg_match_all('/@global\s+\\\\?([A-Za-z_][A-Za-z0-9_\\\\]*)\s+\$([A-Za-z_][A-Za-z0-9_]*)/', $comment, $matches, PREG_SET_ORDER);
            foreach ($matches as $match) {
                $globals[$match[2]] ??= $match[1];
            }
        }

        return $globals;
    }

    /**
     * The globals the source documents with a `@var Class $name` or `@global Class $name` tag written just before `global $name;`.
     *
     * @param array<string, string> $sources Source text
     * @return array<string, string>
     */
    public function annotatedGlobals(array $sources): array
    {
        $globals = [];
        foreach ($sources as $code) {
            preg_match_all('/\/\*\*?\s*@(?:var|global)\s+\\\\?([A-Za-z_][A-Za-z0-9_\\\\]*)\s+\$([A-Za-z_][A-Za-z0-9_]*)\s*\*\/\s*global\s[^;]*\$\2\b/', $code, $matches, PREG_SET_ORDER);
            foreach ($matches as $match) {
                $globals[$match[2]] ??= $match[1];
            }
        }

        return $globals;
    }

    /**
     * The calls written with a database call's name, once each.
     *
     * @return list<Observation>
     */
    public function sites(Deriver $deriver, SinkModels $sinks): array
    {
        $sites = [];
        foreach ($sinks->names() as $name) {
            foreach ($deriver->calls($name) as $site) {
                $sites[$site->source->path . ':' . $site->source->start . ':' . $site->instruction] ??= $site;
            }
        }
        usort($sites, static fn (Observation $left, Observation $right): int => [$left->source->path, $left->source->start] <=> [$right->source->path, $right->source->start]);

        return $sites;
    }
}
