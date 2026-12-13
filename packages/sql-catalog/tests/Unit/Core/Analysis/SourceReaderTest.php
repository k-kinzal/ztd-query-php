<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Analysis;

use Deriver\Deriver;
use Deriver\Deriver\Evaluator\Request\Observation\Observation;
use Deriver\Deriver\Evaluator\Term;
use Deriver\Deriver\Evaluator\TermKind;
use Deriver\Deriver\MicroEvaluator;
use Deriver\Deriver\Sources\Source;
use Deriver\Deriver\Sources\Sources;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SqlCatalog\Core\Analysis\BindingSet;
use SqlCatalog\Core\Analysis\EvaluationBudget;
use SqlCatalog\Core\Analysis\FunctionModel\BuiltinCallModel;
use SqlCatalog\Core\Analysis\FunctionModel\ModelEvaluators;
use SqlCatalog\Core\Analysis\FunctionModel\Registry;
use SqlCatalog\Core\Analysis\Implementations;
use SqlCatalog\Core\Analysis\Reading;
use SqlCatalog\Core\Analysis\Record;
use SqlCatalog\Core\Analysis\RecordReader;
use SqlCatalog\Core\Analysis\Sink\SinkCall;
use SqlCatalog\Core\Analysis\Sink\SinkModels;
use SqlCatalog\Core\Analysis\SiteReader;
use SqlCatalog\Core\Analysis\SourceReader;
use SqlCatalog\Core\Analysis\StatementRecord;
use SqlCatalog\Core\Analysis\Term\Alternatives;
use SqlCatalog\Core\Analysis\Term\Domains;
use SqlCatalog\Core\Analysis\Term\Origins;
use SqlCatalog\Core\Catalog\CallSite;
use SqlCatalog\Core\Catalog\ValueDomain;
use SqlCatalog\Core\Evaluation\ArrayEntry;
use SqlCatalog\Core\Evaluation\ArrayTerm;
use SqlCatalog\Core\Evaluation\Domain;
use SqlCatalog\Core\Evaluation\LiteralTerm;
use SqlCatalog\Core\Evaluation\ObjectTerm;
use SqlCatalog\Core\Evaluation\OpaqueTerm;
use SqlCatalog\Core\Evaluation\PatternTerm;
use SqlCatalog\Core\Extension\Model\ModelContext;
use SqlCatalog\Core\Extension\Model\ModelProviderInterface;
use SqlCatalog\Core\Extension\Model\ModelSet;
use SqlCatalog\Core\Extension\Model\QueryOutput;
use SqlCatalog\Core\Extension\Model\RecordCompilerInterface;
use SqlCatalog\Core\Extension\SinkCallKind;
use SqlCatalog\Core\Extension\SinkRole;
use SqlCatalog\Core\Extension\SinkSpec;
use SqlCatalog\Core\Php\ClassShape;
use SqlCatalog\Core\Php\FunctionShape;
use SqlCatalog\Core\Php\MethodShape;
use SqlCatalog\Core\Php\ParameterShape;
use SqlCatalog\Core\Php\ParsedFile;
use SqlCatalog\Core\Php\ProgramIndex;
use SqlCatalog\Core\Php\ProgramIndexBuilder;
use SqlCatalog\Core\Php\SourceParser;
use SqlCatalog\Core\Php\TypeReader;
use SqlCatalog\Core\Sql\StatementKind;
use SqlCatalog\Core\Text\LiteralText;
use SqlCatalog\Core\Text\TextGeneralization;
use SqlCatalog\Core\Text\TextHole;
use SqlCatalog\Core\Text\TextPattern;
use SqlCatalog\Core\Type\TypeShape;

#[CoversClass(SourceReader::class)]
#[UsesClass(BindingSet::class)]
#[UsesClass(EvaluationBudget::class)]
#[UsesClass(BuiltinCallModel::class)]
#[UsesClass(ModelEvaluators::class)]
#[UsesClass(Registry::class)]
#[UsesClass(Implementations::class)]
#[UsesClass(Reading::class)]
#[UsesClass(Record::class)]
#[UsesClass(RecordReader::class)]
#[UsesClass(SinkCall::class)]
#[UsesClass(SinkModels::class)]
#[UsesClass(SiteReader::class)]
#[UsesClass(StatementRecord::class)]
#[UsesClass(Alternatives::class)]
#[UsesClass(Domains::class)]
#[UsesClass(Origins::class)]
#[UsesClass(CallSite::class)]
#[UsesClass(ValueDomain::class)]
#[UsesClass(ArrayEntry::class)]
#[UsesClass(ArrayTerm::class)]
#[UsesClass(Domain::class)]
#[UsesClass(LiteralTerm::class)]
#[UsesClass(ObjectTerm::class)]
#[UsesClass(OpaqueTerm::class)]
#[UsesClass(PatternTerm::class)]
#[UsesClass(ModelContext::class)]
#[UsesClass(ModelSet::class)]
#[UsesClass(QueryOutput::class)]
#[UsesClass(SinkSpec::class)]
#[UsesClass(ClassShape::class)]
#[UsesClass(FunctionShape::class)]
#[UsesClass(MethodShape::class)]
#[UsesClass(ParameterShape::class)]
#[UsesClass(ParsedFile::class)]
#[UsesClass(ProgramIndex::class)]
#[UsesClass(ProgramIndexBuilder::class)]
#[UsesClass(SourceParser::class)]
#[UsesClass(TypeReader::class)]
#[UsesClass(LiteralText::class)]
#[UsesClass(TextGeneralization::class)]
#[UsesClass(TextHole::class)]
#[UsesClass(TextPattern::class)]
#[UsesClass(TypeShape::class)]
final class SourceReaderTest extends TestCase
{
    public function testAnalyzeReadsAPreparedStatementAndTheValuesItRunsWith(): void
    {
        $reader = new SourceReader(new SinkModels([
            new SinkSpec('pdo.prepare', SinkCallKind::Method, 'PDO', 'prepare', SinkRole::Prepare, sqlParameter: 0, handleType: 'PDOStatement'),
            new SinkSpec('pdo.statement.execute', SinkCallKind::Method, 'PDOStatement', 'execute', SinkRole::Execute, valuesParameter: 0),
        ]));
        $code = '<?php function f(PDO $pdo, int $id) { $s = $pdo->prepare("SELECT * FROM t WHERE id = ?"); $s->execute([$id]); }';

        $records = $reader->analyze(['a.php' => $code]);

        self::assertSame(
            [['SELECT * FROM t WHERE id = ?', []], ['SELECT * FROM t WHERE id = ?', ['int $id']]],
            array_map(static fn (StatementRecord $record): array => [$record->pattern->display(), array_map(static fn (BindingSet $set): string => implode(', ', array_map(static fn (Domain $value): string => ValueDomain::fromDomain($value)->display(), $set->positional)), $record->bindings)], $records),
        );
        self::assertSame(['a.php:' . strpos($code, '$pdo->prepare') . ':pdo.prepare'], array_values(array_unique(array_map(static fn (StatementRecord $record): string => $record->siteKey, $records))));
        self::assertSame('f', $records[1]->site->function);
    }

    public function testAnalyzePairsEachTextWithTheValueOfTheSameBranch(): void
    {
        $reader = new SourceReader(new SinkModels([
            new SinkSpec('pdo.prepare', SinkCallKind::Method, 'PDO', 'prepare', SinkRole::Prepare, sqlParameter: 0, handleType: 'PDOStatement'),
            new SinkSpec('pdo.statement.execute', SinkCallKind::Method, 'PDOStatement', 'execute', SinkRole::Execute, valuesParameter: 0),
        ]));
        $code = '<?php function g(PDO $pdo, bool $flag) {
            if ($flag) { $sql = "SELECT * FROM a WHERE x = ?"; $value = 1; } else { $sql = "SELECT * FROM b WHERE y = ?"; $value = "two"; }
            $pdo->prepare($sql)->execute([$value]);
        }';

        $runs = array_values(array_filter($reader->analyze(['b.php' => $code]), static fn (StatementRecord $record): bool => $record->bindings !== []));

        self::assertSame(
            [['SELECT * FROM a WHERE x = ?', 1], ['SELECT * FROM b WHERE y = ?', 'two']],
            array_map(static fn (StatementRecord $record): array => [$record->pattern->display(), $record->bindings[0]->positional[0]->soleLiteral()?->value], $runs),
        );
    }

    public function testAnalyzeListsTheValuesMergedBeforeAnArrayThatIsNotKnown(): void
    {
        $reader = new SourceReader(new SinkModels([
            new SinkSpec('pdo.prepare', SinkCallKind::Method, 'PDO', 'prepare', SinkRole::Prepare, sqlParameter: 0, handleType: 'PDOStatement'),
            new SinkSpec('pdo.statement.execute', SinkCallKind::Method, 'PDOStatement', 'execute', SinkRole::Execute, valuesParameter: 0),
        ]));
        $code = '<?php function m(PDO $pdo, int $id, array $ids) { $pdo->prepare("SELECT * FROM t WHERE a = ? AND b IN (?, ?)")->execute(array_merge([$id], $ids)); }';

        $set = $reader->analyze(['m.php' => $code])[1]->bindings[0];

        self::assertSame(['int $id'], array_map(static fn (Domain $value): string => ValueDomain::fromDomain($value)->display(), $set->positional));
        self::assertFalse($set->complete);
        self::assertSame('mixed $ids[…]', ValueDomain::fromDomain($set->value(null, 2) ?? Domain::literal(null))->display());
    }

    public function testAnalyzeReadsAValueBoundByName(): void
    {
        $reader = new SourceReader(new SinkModels([
            new SinkSpec('pdo.prepare', SinkCallKind::Method, 'PDO', 'prepare', SinkRole::Prepare, sqlParameter: 0, handleType: 'PDOStatement'),
            new SinkSpec('pdo.statement.execute', SinkCallKind::Method, 'PDOStatement', 'execute', SinkRole::Execute, valuesParameter: 0),
            new SinkSpec('pdo.statement.bindValue', SinkCallKind::Method, 'PDOStatement', 'bindValue', SinkRole::Bind, nameParameter: 0, valueParameter: 1),
        ]));
        $code = '<?php function h(PDO $pdo, string $name) { $s = $pdo->prepare("SELECT * FROM t WHERE n = :n"); $s->setFetchMode(PDO::FETCH_ASSOC); $s->bindValue(":n", $name); $s->execute(); }';

        $records = $reader->analyze(['c.php' => $code]);

        self::assertSame('string $name', ValueDomain::fromDomain($records[1]->bindings[0]->named['n'] ?? Domain::literal(null))->display());
    }

    public function testAnalyzeReadsValuesALibraryFormatsIntoTheText(): void
    {
        $reader = new SourceReader(new SinkModels([
            new SinkSpec('wordpress.query', SinkCallKind::Method, 'wpdb', 'query', SinkRole::Query, sqlParameter: 0),
            new SinkSpec('wordpress.prepare', SinkCallKind::Method, 'wpdb', 'prepare', SinkRole::Compose, sqlParameter: 0, valuesFrom: 1),
        ]), globals: ['wpdb' => 'wpdb']);
        $code = '<?php function w(int $id) { global $wpdb; $wpdb->query($wpdb->prepare("SELECT * FROM p WHERE id = %d", $id)); }';

        $records = $reader->analyze(['d.php' => $code]);

        self::assertCount(1, $records);
        self::assertSame('SELECT * FROM p WHERE id = %d', $records[0]->pattern->display());
        self::assertSame(StatementRecord::STYLE_FORMAT, $records[0]->style);
        self::assertSame('wordpress.query', $records[0]->site->sink);
        self::assertSame('int $id', ValueDomain::fromDomain($records[0]->bindings[0]->positional[0])->display());
    }

    public function testAnalyzeCompilesTheCallsAnExtensionModels(): void
    {
        $provider = new class () implements ModelProviderInterface {
            public function name(): string
            {
                return 'app';
            }

            public function description(): string
            {
                return 'Application repositories';
            }

            public function sinks(): array
            {
                return [];
            }

            public function globals(): array
            {
                return [];
            }

            public function models(ModelContext $context): ModelSet
            {
                return new ModelSet(compilers: ['app.repo' => new class () implements RecordCompilerInterface {
                    public function statements(Domain $payload): array
                    {
                        return [new QueryOutput(Domain::literal('SELECT * FROM users WHERE id = ?'), $payload)];
                    }
                }]);
            }
        };
        $reader = new SourceReader(new SinkModels([new SinkSpec('app.find', SinkCallKind::Method, 'App\\Repo', 'find', SinkRole::Modelled, model: 'app.repo')]), [$provider]);

        $records = $reader->analyze(['e.php' => '<?php function find(App\\Repo $repo, int $id) { return $repo->find($id); }']);

        self::assertSame(['SELECT * FROM users WHERE id = ?'], array_map(static fn (StatementRecord $record): string => $record->pattern->display(), $records));
        self::assertSame('int $id', ValueDomain::fromDomain($records[0]->bindings[0]->positional[0])->display());
    }

    public function testAnalyzeReadsCallsWithTheFunctionModels(): void
    {
        $functions = Registry::withBuiltins();
        $functions->register('table_name', static fn (array $arguments): Domain => Domain::literal('users'));
        $reader = new SourceReader(new SinkModels([new SinkSpec('pdo.query', SinkCallKind::Method, 'PDO', 'query', SinkRole::Query, sqlParameter: 0)]), functions: $functions);
        $code = '<?php function table_name() { return "wrong"; } function t(PDO $db) { $db->query("SELECT * FROM " . table_name()); $db->query(sprintf("SELECT * FROM %s", strtoupper("orders"))); }';

        $records = $reader->analyze(['f.php' => $code]);

        self::assertSame(['SELECT * FROM users', 'SELECT * FROM ORDERS'], array_map(static fn (StatementRecord $record): string => $record->pattern->display(), $records));
    }

    public function testAnalyzeNamesTheFunctionEachCallIsWrittenIn(): void
    {
        $reader = new SourceReader(new SinkModels([new SinkSpec('pdo.query', SinkCallKind::Method, 'PDO', 'query', SinkRole::Query, sqlParameter: 0)]));

        $records = $reader->analyze([
            'b.php' => '<?php $f = function (PDO $d) { $d->query("SELECT 3"); };',
            'a.php' => '<?php $db = new PDO("sqlite::memory:"); $db->query("SELECT 2");',
        ]);

        self::assertSame(
            [['a.php', '{main}', 'SELECT 2'], ['b.php', '{closure}', 'SELECT 3']],
            array_map(static fn (StatementRecord $record): array => [$record->site->file, $record->site->function, $record->pattern->display()], $records),
        );
    }

    public function testAnalyzeReportsAFunctionSinkWithTheKindItImplies(): void
    {
        $reader = new SourceReader(new SinkModels([new SinkSpec('mysqli.query', SinkCallKind::FunctionCall, null, 'mysqli_query', SinkRole::Query, sqlParameter: 1, kind: StatementKind::Select)]));

        $records = $reader->analyze(['g.php' => "<?php\nfunction q(\$link, \$sql) {\n    mysqli_query(\$link, 'SELECT 1');\n    mysqli_query(\$link, \$sql);\n}\n"]);

        self::assertSame([['SELECT 1', 3], ['{$}', 4]], array_map(static fn (StatementRecord $record): array => [$record->pattern->display(), $record->site->line], $records));
        self::assertSame([StatementKind::Select, StatementKind::Select], array_map(static fn (StatementRecord $record): ?StatementKind => $record->kind, $records));
    }

    public function testAnalyzeOfNothingIsEmpty(): void
    {
        self::assertSame([], (new SourceReader(new SinkModels([])))->analyze([]));
    }

    public function testSinkModelsAddTheClassesTheIndexDeclares(): void
    {
        $code = '<?php class MyPdo extends PDO {} function m(MyPdo $db) { $db->query("DELETE FROM t"); }';
        $index = (new ProgramIndexBuilder())->build([(new SourceParser())->parse('a.php', $code)]);
        $sinks = new SinkModels([new SinkSpec('pdo.query', SinkCallKind::Method, 'PDO', 'query', SinkRole::Query, sqlParameter: 0)]);
        $declarations = Deriver::prepare(new Sources([new Source('a.php', $code)]))->declarations();

        $withIndex = (new SourceReader($sinks, index: $index))->sinkModels(new ModelSet());
        $withoutIndex = (new SourceReader($sinks))->sinkModels(new ModelSet());

        self::assertSame($sinks->sinks, $withIndex->sinks);
        self::assertSame(['PDO::query', 'MyPdo::query'], $withIndex->symbols($sinks->sinks[0], $declarations));
        self::assertSame(['PDO::query'], $withoutIndex->symbols($sinks->sinks[0], $declarations));
        self::assertSame(['DELETE FROM t'], array_map(static fn (StatementRecord $record): string => $record->pattern->display(), (new SourceReader($sinks, index: $index))->analyze(['a.php' => $code])));
    }

    public function testSinkModelsAddTheAncestorsTheExtensionsKnow(): void
    {
        $sinks = new SinkModels([new SinkSpec('pdo.query', SinkCallKind::Method, 'PDO', 'query', SinkRole::Query, sqlParameter: 0)]);
        $declarations = Deriver::prepare(new Sources([new Source('a.php', '<?php class Db extends Vendor\\Connection { public function log(): void {} }')]))->declarations();

        $models = (new SourceReader($sinks))->sinkModels(new ModelSet(ancestors: ['Db' => ['PDO']]));

        self::assertSame(['PDO::query', 'Db::query'], $models->symbols($sinks->sinks[0], $declarations));
    }

    public function testKindsListTheKindEachSinkImplies(): void
    {
        $reader = new SourceReader(new SinkModels([
            new SinkSpec('pdo.query', SinkCallKind::Method, 'PDO', 'query', SinkRole::Query, sqlParameter: 0),
            new SinkSpec('db.select', SinkCallKind::Method, 'Db', 'select', SinkRole::Query, sqlParameter: 0, kind: StatementKind::Select),
            new SinkSpec('db.delete', SinkCallKind::Method, 'Db', 'delete', SinkRole::Query, sqlParameter: 0, kind: StatementKind::Delete),
        ]));

        self::assertSame(['db.select' => StatementKind::Select, 'db.delete' => StatementKind::Delete], $reader->kinds());
    }

    public function testModelsMergeWhatEveryProviderBuilds(): void
    {
        $provider = static fn (string $key, ?string $dialect): ModelProviderInterface => new class ($key) implements ModelProviderInterface {
            public function __construct(private readonly string $key)
            {
            }

            public function name(): string
            {
                return $this->key;
            }

            public function description(): string
            {
                return 'Compiles ' . $this->key;
            }

            public function sinks(): array
            {
                return [];
            }

            public function globals(): array
            {
                return [];
            }

            public function models(ModelContext $context): ModelSet
            {
                return new ModelSet(ancestors: [$this->key => [(string) $context->dialect]]);
            }
        };
        $deriver = Deriver::prepare(new Sources([new Source('a.php', '<?php')]));

        $models = (new SourceReader(new SinkModels([]), [$provider('one', null), $provider('two', null)], dialect: 'sqlite'))->models($deriver);

        self::assertSame(['one' => ['sqlite'], 'two' => ['sqlite']], $models->ancestors);
        self::assertSame([], (new SourceReader(new SinkModels([])))->models($deriver)->compilers);
    }

    public function testConfigurationInstallsEveryModel(): void
    {
        $functions = new Registry();
        $functions->register('table_name', static fn (array $arguments): Domain => Domain::literal('users'));
        $sinks = new SinkModels([
            new SinkSpec('pdo.query', SinkCallKind::Method, 'PDO', 'query', SinkRole::Query, sqlParameter: 0),
            new SinkSpec('pdo.prepare', SinkCallKind::Method, 'PDO', 'prepare', SinkRole::Prepare, sqlParameter: 0),
        ]);
        $deriver = Deriver::prepare(new Sources([new Source('a.php', '<?php')]));
        $extension = new MicroEvaluator('app.helper', '1', Deriver\EvaluationOperation::Function, 'helper', static fn (): Term => Term::constant(1));

        $configuration = (new SourceReader($sinks, functions: $functions))->configuration($deriver, new ModelSet(evaluators: [$extension]));

        self::assertSame(
            ['deriver.branch.truth', 'sql-catalog.function.table_name', 'sql-catalog.pdo.prepare.pdo::prepare', 'app.helper'],
            array_map(static fn (MicroEvaluator $evaluator): string => $evaluator->id, $configuration->evaluators),
        );
        self::assertTrue($configuration->correlatePredicates);
        self::assertCount(1, $configuration->extensions->evaluators ?? []);
        self::assertSame([Record::BOUND], array_map(static fn ($slot): string => $slot->id, $configuration->extensions->stateSlots ?? []));
        self::assertSame([Implementations::ID], array_map(static fn ($provider): string => $provider->id(), $configuration->extensions->providers ?? []));
    }

    public function testConfigurationGivesEveryKnownGlobalItsClass(): void
    {
        $code = '<?php
            /** @global \\App\\Db $db */
            function a() { global $db; }
            function b() { /** @var Cache $cache */ global $cache; }';
        $deriver = Deriver::prepare(new Sources([new Source('a.php', $code)]));

        $environment = (new SourceReader(new SinkModels([]), globals: ['$wpdb' => 'wpdb', 'db' => 'PDO']))->configuration($deriver, new ModelSet(), ['a.php' => $code])->extensions->environment ?? [];

        self::assertSame(['$wpdb' => 'wpdb', '$db' => 'PDO', '$cache' => 'Cache'], array_map(static fn (Term $object): mixed => $object->attributes['class'] ?? null, $environment));
        self::assertSame(TermKind::Object, $environment['$wpdb']->kind);
        self::assertSame('sql-catalog:global:$wpdb', $environment['$wpdb']->literal);
    }

    public function testDocumentedGlobalsReadTheGlobalTagsOfTheDeclarations(): void
    {
        $code = '<?php
            /**
             * @global \\App\\Db $db
             * @global wpdb $wpdb
             */
            function a() {}
            class Repo {
                /** @global \\Cache\\Store $cache */
                public function find() {}
            }';
        $deriver = Deriver::prepare(new Sources([new Source('a.php', $code)]));

        $globals = (new SourceReader(new SinkModels([])))->documentedGlobals($deriver->declarations());

        self::assertEqualsCanonicalizing(['db' => 'App\\Db', 'wpdb' => 'wpdb', 'cache' => 'Cache\\Store'], $globals);
        self::assertSame([], (new SourceReader(new SinkModels([])))->documentedGlobals(Deriver::prepare(new Sources([new Source('b.php', '<?php /** @var PDO $db */ function b() {}')]))->declarations()));
    }

    public function testAnnotatedGlobalsReadTheTagJustBeforeTheGlobalStatement(): void
    {
        $sources = [
            'a.php' => '<?php function a() { /** @var \\App\\Db $db */ global $db; /** @global wpdb $wpdb */ global $wpdb, $other; }',
            'b.php' => '<?php function b() { /** @var Cache $cache */ $cache = null; /* @var Other $db */ global $db; }',
        ];

        $globals = (new SourceReader(new SinkModels([])))->annotatedGlobals($sources);

        self::assertSame(['db' => 'App\\Db', 'wpdb' => 'wpdb'], $globals);
    }

    public function testSitesListEachCallWithASinkNameOnceInSourceOrder(): void
    {
        $sinks = new SinkModels([
            new SinkSpec('pdo.query', SinkCallKind::Method, 'PDO', 'query', SinkRole::Query, sqlParameter: 0),
            new SinkSpec('db.query', SinkCallKind::Method, 'Db', 'QUERY', SinkRole::Query, sqlParameter: 0),
            new SinkSpec('pdo.exec', SinkCallKind::Method, 'PDO', 'exec', SinkRole::Query, sqlParameter: 0),
            new SinkSpec('pdo.bind', SinkCallKind::Method, 'PDOStatement', 'bindValue', SinkRole::Bind, nameParameter: 0, valueParameter: 1),
        ]);
        $deriver = Deriver::prepare(new Sources([
            new Source('b.php', '<?php function b($db) { $db->query("SELECT 2"); }'),
            new Source('a.php', '<?php function a($db, $s) { $db->exec("DELETE FROM t"); $db->query("SELECT 1"); $s->bindValue(1, 2); }'),
        ]));

        $sites = (new SourceReader($sinks))->sites($deriver, $sinks);

        self::assertSame(['a.php:exec', 'a.php:query', 'b.php:query'], array_map(static fn (Observation $site): string => $site->source->path . ':' . $site->target, $sites));
    }
}
