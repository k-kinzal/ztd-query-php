<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Analysis;

use Deriver\Deriver;
use Deriver\Deriver\Candidate\Alternative;
use Deriver\Deriver\Candidate\CandidateCollection;
use Deriver\Deriver\Candidate\ExplorationReport;
use Deriver\Deriver\Candidate\ResultRef;
use Deriver\Deriver\Evaluator\Request\Observation\Observation;
use Deriver\Deriver\Evaluator\Request\ValueQuery;
use Deriver\Deriver\Evaluator\Term;
use Deriver\Deriver\Evaluator\TermKind;
use Deriver\Deriver\Sources\Source;
use Deriver\Deriver\Sources\SourceRef;
use Deriver\Deriver\Sources\Sources;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SqlCatalog\Core\Analysis\BindingSet;
use SqlCatalog\Core\Analysis\EvaluationBudget;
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
use SqlCatalog\Core\Evaluation\ArrayEntry;
use SqlCatalog\Core\Evaluation\ArrayTerm;
use SqlCatalog\Core\Evaluation\Domain;
use SqlCatalog\Core\Evaluation\LiteralTerm;
use SqlCatalog\Core\Evaluation\ObjectTerm;
use SqlCatalog\Core\Evaluation\OpaqueTerm;
use SqlCatalog\Core\Evaluation\PatternTerm;
use SqlCatalog\Core\Extension\Model\ModelContext;
use SqlCatalog\Core\Extension\Model\ModelSet;
use SqlCatalog\Core\Extension\SinkCallKind;
use SqlCatalog\Core\Extension\SinkRole;
use SqlCatalog\Core\Extension\SinkSpec;
use SqlCatalog\Core\Php\ProgramIndex;
use SqlCatalog\Core\Sql\StatementKind;
use SqlCatalog\Core\Text\LiteralText;
use SqlCatalog\Core\Text\Origin;
use SqlCatalog\Core\Text\TextGeneralization;
use SqlCatalog\Core\Text\TextHole;
use SqlCatalog\Core\Text\TextPattern;
use SqlCatalog\Core\Type\TypeShape;

#[CoversClass(SiteReader::class)]
#[UsesClass(BindingSet::class)]
#[UsesClass(EvaluationBudget::class)]
#[UsesClass(ModelEvaluators::class)]
#[UsesClass(Registry::class)]
#[UsesClass(Implementations::class)]
#[UsesClass(Reading::class)]
#[UsesClass(Record::class)]
#[UsesClass(RecordReader::class)]
#[UsesClass(SinkCall::class)]
#[UsesClass(SinkModels::class)]
#[UsesClass(SourceReader::class)]
#[UsesClass(StatementRecord::class)]
#[UsesClass(Alternatives::class)]
#[UsesClass(Domains::class)]
#[UsesClass(Origins::class)]
#[UsesClass(CallSite::class)]
#[UsesClass(ArrayEntry::class)]
#[UsesClass(ArrayTerm::class)]
#[UsesClass(Domain::class)]
#[UsesClass(LiteralTerm::class)]
#[UsesClass(ObjectTerm::class)]
#[UsesClass(OpaqueTerm::class)]
#[UsesClass(PatternTerm::class)]
#[UsesClass(ModelContext::class)]
#[UsesClass(ModelSet::class)]
#[UsesClass(SinkSpec::class)]
#[UsesClass(ProgramIndex::class)]
#[UsesClass(LiteralText::class)]
#[UsesClass(TextGeneralization::class)]
#[UsesClass(TextHole::class)]
#[UsesClass(TextPattern::class)]
#[UsesClass(TypeShape::class)]
final class SiteReaderTest extends TestCase
{
    public function testReadKeepsEachTextAChoiceCanSend(): void
    {
        $code = '<?php function f(PDO $db, bool $flag) { $db->query($flag ? "SELECT 1" : "SELECT 2"); }';
        $deriver = Deriver::prepare(new Sources([new Source('a.php', $code)]));
        $sinks = new SinkModels([new SinkSpec('pdo.query', SinkCallKind::Method, 'PDO', 'query', SinkRole::Query, sqlParameter: 0)]);
        $deriver = $deriver->withConfig((new SourceReader($sinks))->configuration($deriver, new ModelSet()));

        $records = (new SiteReader())->read($deriver, $deriver->calls('query')[0], $code, true);

        self::assertSame(['SELECT 1', 'SELECT 2'], array_map(static fn (StatementRecord $record): string => $record->pattern->display(), $records));
        self::assertSame('a.php:' . strpos($code, '$db->query') . ':pdo.query', $records[0]->siteKey);
        self::assertSame('f', $records[0]->site->function);
        self::assertSame('pdo.query', $records[0]->site->sink);
        self::assertSame(1, $records[0]->site->line);
        self::assertFalse($records[0]->combined);
        self::assertFalse($records[0]->truncated);
        self::assertSame([], $records[0]->bindings);
    }

    public function testReadReportsAMethodCallOnSomethingUnidentifiedAsUnmatched(): void
    {
        $code = '<?php function g($db) { $db->query("SELECT 3"); }';
        $deriver = Deriver::prepare(new Sources([new Source('a.php', $code)]));
        $sinks = new SinkModels([new SinkSpec('pdo.query', SinkCallKind::Method, 'PDO', 'query', SinkRole::Query, sqlParameter: 0)]);
        $deriver = $deriver->withConfig((new SourceReader($sinks))->configuration($deriver, new ModelSet()));
        $site = $deriver->calls('query')[0];

        $records = (new SiteReader())->read($deriver, $site, $code, true);

        self::assertCount(1, $records);
        self::assertSame(CallSite::UNMATCHED, $records[0]->site->sink);
        self::assertSame('$db->query("SELECT 3")', $records[0]->pattern->holes()[0]->expression);
        self::assertSame(Origin::Unreached, $records[0]->pattern->holes()[0]->origin);
        self::assertSame([], (new SiteReader())->read($deriver, $site, $code, false));
    }

    public function testReadReportsAMethodCallStoppedByTheBudgetAsUnmatched(): void
    {
        $code = '<?php function f(PDO $db, bool $flag) { $db->query($flag ? "SELECT 1" : "SELECT 2"); }';
        $deriver = Deriver::prepare(new Sources([new Source('a.php', $code)]));
        $sinks = new SinkModels([new SinkSpec('pdo.query', SinkCallKind::Method, 'PDO', 'query', SinkRole::Query, sqlParameter: 0)]);
        $deriver = $deriver->withConfig((new SourceReader($sinks))->configuration($deriver, new ModelSet()));

        $records = (new SiteReader(budget: new EvaluationBudget(maxSteps: 5, maxCandidates: 1)))->read($deriver, $deriver->calls('query')[0], $code, true);

        self::assertSame([CallSite::UNMATCHED], array_map(static fn (StatementRecord $record): string => $record->site->sink, $records));
    }

    public function testReadIgnoresAMethodCallThatReturnsAKnownValue(): void
    {
        $code = '<?php class Log { public function query(string $sql): int { return 1; } } function g(Log $log) { $log->query("SELECT 3"); }';
        $deriver = Deriver::prepare(new Sources([new Source('a.php', $code)]));
        $sinks = new SinkModels([new SinkSpec('pdo.query', SinkCallKind::Method, 'PDO', 'query', SinkRole::Query, sqlParameter: 0)]);
        $deriver = $deriver->withConfig((new SourceReader($sinks))->configuration($deriver, new ModelSet()));

        self::assertSame([], (new SiteReader())->read($deriver, $deriver->calls('query')[0], $code, true));
    }

    public function testReadReportsAFunctionSinkNothingWasReadFromUnderItsSink(): void
    {
        $code = "<?php\nfunction q(\$link) {\n    mysqli_query(\$link, 'SELECT 1');\n}\n";
        $deriver = Deriver::prepare(new Sources([new Source('a.php', $code)]));
        $reader = new SiteReader(kinds: ['mysqli.query' => StatementKind::Select]);

        $records = $reader->read($deriver, $deriver->calls('mysqli_query')[0], $code, false, 'mysqli.query');

        self::assertCount(1, $records);
        self::assertSame('mysqli.query', $records[0]->site->sink);
        self::assertSame(3, $records[0]->site->line);
        self::assertSame(StatementKind::Select, $records[0]->kind);
        self::assertSame("mysqli_query(\$link, 'SELECT 1')", $records[0]->pattern->holes()[0]->expression);
    }

    public function testReadOfACallWithoutAReturnedValueIsEmpty(): void
    {
        $deriver = Deriver::prepare(new Sources([new Source('a.php', '<?php')]));
        $site = new Observation(new SourceRef('s', 'a.php', 0, 5), 'f', 'i0', 'query', []);

        self::assertSame([], (new SiteReader())->read($deriver, $site, '<?php', true, 'pdo.query'));
    }

    public function testDeriveReadsTheStatementsAndWhetherTheCallMayBeUnidentified(): void
    {
        $code = '<?php function f(PDO $db) { $db->query("SELECT 1"); } function g($db) { $db->query("SELECT 2"); }';
        $deriver = Deriver::prepare(new Sources([new Source('a.php', $code)]));
        $sinks = new SinkModels([new SinkSpec('pdo.query', SinkCallKind::Method, 'PDO', 'query', SinkRole::Query, sqlParameter: 0)]);
        $deriver = $deriver->withConfig((new SourceReader($sinks))->configuration($deriver, new ModelSet()));
        [$known, $unknown] = $deriver->calls('query');
        $reader = new SiteReader();

        self::assertNotNull($known->returned);
        self::assertNotNull($unknown->returned);

        [$records, $open] = $reader->derive($deriver, new ValueQuery($known->returned), $known);
        self::assertSame(['SELECT 1'], array_map(static fn (StatementRecord $record): string => $record->pattern->display(), $records));
        self::assertFalse($open);

        [$records, $open] = $reader->derive($deriver, new ValueQuery($unknown->returned), $unknown);
        self::assertSame([], $records);
        self::assertTrue($open);
    }

    public function testRecordsReadsARecordMadeAtTheSite(): void
    {
        $site = new Observation(new SourceRef('s', 'a.php', 10, 30, 2), 'App\\Users::find', 'i0', 'query', []);
        $record = Record::term(Record::STATEMENT, ['sink' => Term::constant('pdo.query'), 'at' => Record::at('a.php', 10, 2), 'sql' => Term::constant('SELECT 1')]);

        $records = (new SiteReader())->records($record, [], $site, true);

        self::assertSame(['SELECT 1'], array_map(static fn (StatementRecord $record): string => $record->pattern->display(), $records));
        self::assertSame('App\\Users::find', $records[0]->site->function);
        self::assertTrue($records[0]->truncated);
    }

    public function testRecordsReadsTheStatementAHandleHolds(): void
    {
        $site = new Observation(new SourceRef('s', 'a.php', 10, 30, 2), 'f', 'i0', 'prepare', []);
        $statement = Record::term(Record::STATEMENT, ['sink' => Term::constant('pdo.prepare'), 'at' => Record::at('a.php', 10, 2), 'sql' => Term::constant('SELECT ?')]);

        $records = (new SiteReader())->records(Record::handle('PDOStatement', $statement, 'a.php', 10), [], $site, false);

        self::assertSame(['SELECT ?'], array_map(static fn (StatementRecord $record): string => $record->pattern->display(), $records));
        self::assertSame('pdo.prepare', $records[0]->site->sink);
    }

    public function testRecordsSkipsARecordAnInnerCallMade(): void
    {
        $site = new Observation(new SourceRef('s', 'a.php', 10, 30, 2), 'f', 'i0', 'run', []);
        $inner = Record::term(Record::STATEMENT, ['sink' => Term::constant('pdo.query'), 'at' => Record::at('a.php', 50, 4), 'sql' => Term::constant('SELECT 1')]);

        self::assertSame([], (new SiteReader())->records($inner, [], $site, false));
    }

    public function testRecordsSkipsAnAlternativeThatThrows(): void
    {
        $site = new Observation(new SourceRef('s', 'a.php', 10, 30, 2), 'f', 'i0', 'query', []);
        $choice = new Term(TermKind::Choice, operands: [
            new Term(TermKind::Alternative, operands: [Term::constant('SELECT 1')], attributes: ['guard:flag' => true]),
            new Term(TermKind::Alternative, operands: [new Term(TermKind::Throwable, 'Exception')], attributes: ['guard:flag' => false]),
        ]);
        $record = Record::term(Record::STATEMENT, ['sink' => Term::constant('pdo.query'), 'at' => Record::at('a.php', 10, 2), 'sql' => $choice]);

        $records = (new SiteReader())->records($record, [], $site, false);

        self::assertSame(['SELECT 1'], array_map(static fn (StatementRecord $record): string => $record->pattern->display(), $records));
    }

    public function testRecordsPairsEachTextWithTheValuesOfTheSameBranch(): void
    {
        $site = new Observation(new SourceRef('s', 'a.php', 10, 30, 2), 'f', 'i0', 'execute', []);
        $choice = static fn (Term $yes, Term $no): Term => new Term(TermKind::Choice, operands: [
            new Term(TermKind::Alternative, operands: [$yes], attributes: ['guard:flag' => true]),
            new Term(TermKind::Alternative, operands: [$no], attributes: ['guard:flag' => false]),
        ]);
        $prepared = Record::term(Record::STATEMENT, ['sink' => Term::constant('pdo.prepare'), 'at' => Record::at('a.php', 10, 2), 'sql' => $choice(Term::constant('SELECT * FROM a WHERE x = ?'), Term::constant('SELECT * FROM b WHERE y = ?'))]);
        $record = Record::term(Record::EXECUTE, ['sink' => Term::constant('pdo.statement.execute'), 'at' => Record::at('a.php', 10, 2), 'prepared' => $prepared, 'values' => $choice(Term::fromNative([1]), Term::fromNative(['two']))]);

        $records = (new SiteReader())->records($record, [], $site, false);

        self::assertSame(
            [['SELECT * FROM a WHERE x = ?', 1], ['SELECT * FROM b WHERE y = ?', 'two']],
            array_map(static fn (StatementRecord $record): array => [$record->pattern->display(), $record->bindings[0]->positional[0]->soleLiteral()?->value], $records),
        );
        self::assertSame([false, false], array_map(static fn (StatementRecord $record): bool => $record->combined, $records));
    }

    public function testRecordsCombinesAlternativesBeyondTheLimit(): void
    {
        $site = new Observation(new SourceRef('s', 'a.php', 10, 30, 2), 'f', 'i0', 'query', []);
        $choice = new Term(TermKind::Choice, operands: [
            new Term(TermKind::Alternative, operands: [Term::constant('SELECT 1')], attributes: ['guard:a' => true]),
            new Term(TermKind::Alternative, operands: [Term::constant('SELECT 2')], attributes: ['guard:a' => false]),
        ]);
        $record = Record::term(Record::STATEMENT, ['sink' => Term::constant('pdo.query'), 'at' => Record::at('a.php', 10, 2), 'sql' => $choice]);

        $records = (new SiteReader(budget: new EvaluationBudget(maxAlternatives: 1)))->records($record, [], $site, false);

        self::assertSame(['SELECT 1', 'SELECT 2'], array_map(static fn (StatementRecord $record): string => $record->pattern->display(), $records));
        self::assertSame([true, true], array_map(static fn (StatementRecord $record): bool => $record->combined, $records));
    }

    public function testStatementsMakesOneRecordPerText(): void
    {
        $site = new Observation(new SourceRef('s', 'a.php', 10, 30, 2), 'closure:a.php:5', 'i0', 'query', []);
        $reading = new Reading('pdo.query', Domain::literal('SELECT 1')->union(Domain::literal('SELECT 2')), new BindingSet([Domain::literal(1)], []), StatementRecord::STYLE_SQL, null, true, true);

        $records = (new SiteReader(kinds: ['pdo.query' => StatementKind::Select]))->statements($reading, $site, false, false);

        self::assertSame(['SELECT 1', 'SELECT 2'], array_map(static fn (StatementRecord $record): string => $record->pattern->display(), $records));
        self::assertSame('a.php:10:pdo.query', $records[0]->siteKey);
        self::assertSame('{closure}', $records[0]->site->function);
        self::assertSame(2, $records[0]->site->line);
        self::assertSame(StatementKind::Select, $records[0]->kind);
        self::assertTrue($records[0]->combined);
        self::assertTrue($records[0]->truncated);
        self::assertCount(1, $records[0]->bindings);
    }

    public function testStatementsAreReportedWhereTheStatementWasPrepared(): void
    {
        $site = new Observation(new SourceRef('s', 'a.php', 80, 95, 9), 'f', 'i0', 'execute', []);
        $reading = new Reading('pdo.prepare', Domain::literal('SELECT ?'), null, StatementRecord::STYLE_FORMAT, ['a.php', 10, 2]);

        $records = (new SiteReader(functions: ['a.php:10' => 'App\\Users::find']))->statements($reading, $site, false, false);

        self::assertSame('a.php:10:pdo.prepare', $records[0]->siteKey);
        self::assertSame(2, $records[0]->site->line);
        self::assertSame('App\\Users::find', $records[0]->site->function);
        self::assertSame(StatementRecord::STYLE_FORMAT, $records[0]->style);
        self::assertSame([], $records[0]->bindings);
        self::assertNull($records[0]->kind);
    }

    #[DataProvider('providerContains')]
    public function testContainsFindsATermOfTheKindAnywhereInTheValue(Term $value, TermKind $kind, bool $expected): void
    {
        self::assertSame($expected, (new SiteReader())->contains($value, $kind));
    }

    /**
     * @return array<string, array{Term, TermKind, bool}>
     */
    public static function providerContains(): array
    {
        $throw = new Term(TermKind::Throwable, 'Exception');

        return [
            'a throw' => [$throw, TermKind::Throwable, true],
            'a throw inside an array' => [Term::array(['sql' => Term::array(['x' => $throw])]), TermKind::Throwable, true],
            'a recurrence inside a concatenation' => [new Term(TermKind::Concat, operands: [Term::constant('SELECT '), new Term(TermKind::Recurrence)]), TermKind::Recurrence, true],
            'a throw looked for as a recurrence' => [$throw, TermKind::Recurrence, false],
            'a constant' => [Term::constant('SELECT 1'), TermKind::Throwable, false],
            'an array of constants' => [Term::fromNative(['a', 'b']), TermKind::Throwable, false],
        ];
    }

    public function testRecordsMarksATextBuiltInALoopAsCutShort(): void
    {
        $site = new Observation(new SourceRef('s', 'a.php', 10, 30, 2), 'f', 'i0', 'query', []);
        $sql = new Term(TermKind::Concat, operands: [Term::constant('SELECT 0 UNION SELECT '), new Term(TermKind::Recurrence, '$i')]);
        $record = Record::term(Record::STATEMENT, ['sink' => Term::constant('pdo.query'), 'at' => Record::at('a.php', 10, 2), 'sql' => $sql]);

        $records = (new SiteReader())->records($record, [], $site, false);

        self::assertSame([true], array_map(static fn (StatementRecord $record): bool => $record->truncated, $records));
    }

    #[DataProvider('providerMadeHere')]
    public function testMadeHereAcceptsOnlyARecordStampedWithTheSite(Term $value, bool $expected): void
    {
        $site = new Observation(new SourceRef('s', 'a.php', 10, 30, 2), 'f', 'i0', 'query', []);

        self::assertSame($expected, (new SiteReader())->madeHere($value, $site));
    }

    /**
     * @return array<string, array{Term, bool}>
     */
    public static function providerMadeHere(): array
    {
        return [
            'a record of the site' => [Record::term(Record::STATEMENT, ['at' => Record::at('a.php', 10, 2)]), true],
            'a record of another offset' => [Record::term(Record::STATEMENT, ['at' => Record::at('a.php', 11, 2)]), false],
            'a record of another file' => [Record::term(Record::STATEMENT, ['at' => Record::at('b.php', 10, 2)]), false],
            'a record without a site' => [Record::term(Record::COMPOSE, []), false],
            'an array that is not a record' => [Term::array(['at' => Record::at('a.php', 10, 2)]), false],
        ];
    }

    #[DataProvider('providerUnidentified')]
    public function testUnidentifiedFindsACallTheDeriverCouldNotDispatch(Term $result, bool $expected): void
    {
        self::assertSame($expected, (new SiteReader())->unidentified($result));
    }

    /**
     * @return array<string, array{Term, bool}>
     */
    public static function providerUnidentified(): array
    {
        $unresolved = new Term(TermKind::Call, 'query', attributes: ['reason' => 'UNRESOLVED_DISPATCH']);

        return [
            'a call without a target' => [new Term(TermKind::Call, ''), true],
            'an unresolved dispatch' => [$unresolved, true],
            'a call kept for another reason' => [new Term(TermKind::Call, 'sprintf', attributes: ['reason' => 'FUNCTION_MODEL']), false],
            'a choice with an unresolved dispatch' => [new Term(TermKind::Choice, operands: [Term::constant(1), $unresolved]), true],
            'an alternative of an unresolved dispatch' => [new Term(TermKind::Alternative, operands: [$unresolved]), true],
            'an array holding an unresolved dispatch' => [Term::array(['x' => $unresolved]), false],
            'a constant' => [Term::constant(1), false],
        ];
    }

    public function testUnreadQuotesTheCall(): void
    {
        $code = '<?php $db->query($sql);';
        $site = new Observation(new SourceRef('s', 'a.php', 6, 22, 1), 'script:a.php', 'i0', 'query', []);

        $record = (new SiteReader(kinds: ['pdo.query' => StatementKind::Select]))->unread($site, $code, 'pdo.query');

        self::assertSame('$db->query($sql)', $record->pattern->holes()[0]->expression);
        self::assertSame(Origin::Unreached, $record->pattern->holes()[0]->origin);
        self::assertSame('a.php:6:pdo.query', $record->siteKey);
        self::assertSame('{main}', $record->site->function);
        self::assertSame('pdo.query', $record->site->sink);
        self::assertSame(StatementKind::Select, $record->kind);
        self::assertSame([], $record->bindings);
    }

    public function testUnreadOfACallOutsideTheCodeQuotesNothing(): void
    {
        $site = new Observation(new SourceRef('s', 'a.php', 6, 22, 1), 'f', 'i0', 'query', []);

        self::assertNull((new SiteReader())->unread($site, '', CallSite::UNMATCHED)->pattern->holes()[0]->expression);
    }

    #[DataProvider('providerTruncated')]
    public function testTruncatedTellsWhetherTheDeriverStoppedShort(CandidateCollection $candidates, bool $expected): void
    {
        self::assertSame($expected, (new SiteReader())->truncated($candidates));
    }

    /**
     * @return array<string, array{CandidateCollection, bool}>
     */
    public static function providerTruncated(): array
    {
        return [
            'complete' => [new CandidateCollection([], new ResultRef('r')), false],
            'interrupted' => [new CandidateCollection([], new ResultRef('r'), interrupted: true), true],
            'an interruption reported' => [new CandidateCollection([], new ResultRef('r'), exploration: new ExplorationReport(interruption: 'BUDGET_EXCEEDED')), true],
            'a limit reached' => [new CandidateCollection([], new ResultRef('r'), exploration: new ExplorationReport(reasons: ['EXTERNAL_INPUT', 'DEPTH_LIMIT'])), true],
            'a cycle' => [new CandidateCollection([], new ResultRef('r'), exploration: new ExplorationReport(reasons: ['CYCLE'])), true],
            'only open inputs' => [new CandidateCollection([], new ResultRef('r'), exploration: new ExplorationReport(reasons: ['EXTERNAL_INPUT', 'MISSING_SOURCE'])), false],
        ];
    }

    public function testKindOfReadsTheKindTheSinkImplies(): void
    {
        $reader = new SiteReader(kinds: ['laravel.db.select' => StatementKind::Select]);

        self::assertSame(StatementKind::Select, $reader->kindOf('laravel.db.select'));
        self::assertNull($reader->kindOf('pdo.query'));
    }

    #[DataProvider('providerFunction')]
    public function testFunctionNamesWhereTheCallIsWritten(string $callable, string $expected): void
    {
        self::assertSame($expected, SiteReader::function($callable));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function providerFunction(): array
    {
        return [
            'the top of a file' => ['script:app.php', '{main}'],
            'a closure' => ['closure:app.php:12', '{closure}'],
            'a method' => ['App\\Users::find', 'App\\Users::find'],
            'a function' => ['find_user', 'find_user'],
        ];
    }

    public function testGuardsReadTheSelectionsOfASoleAlternative(): void
    {
        $code = '<?php function f(PDO $db, bool $flag) { $db->query($flag ? "SELECT 1" : "SELECT 2"); }';
        $deriver = Deriver::prepare(new Sources([new Source('a.php', $code)]));
        $sinks = new SinkModels([new SinkSpec('pdo.query', SinkCallKind::Method, 'PDO', 'query', SinkRole::Query, sqlParameter: 0)]);
        $deriver = $deriver->withConfig((new SourceReader($sinks))->configuration($deriver, new ModelSet()));
        $returned = $deriver->calls('query')[0]->returned;
        self::assertNotNull($returned);
        $candidates = $deriver->derive(new ValueQuery($returned));

        self::assertSame([[true], [false]], [array_values(SiteReader::guards($candidates[0]->evidence)), array_values(SiteReader::guards($candidates[1]->evidence))]);
        self::assertSame([], SiteReader::guards([]));
        self::assertSame([], SiteReader::guards([...$candidates[0]->evidence, ...$candidates[1]->evidence]));
    }

    public function testGuardsKeepTheSelectionsEveryProofShares(): void
    {
        $proof = Deriver::prepare(new Sources([new Source('a.php', '<?php function f() { return 1; }')]))->derive('f#return')[0]->evidence[0];
        $first = new Alternative($proof->root, $proof->contextRoot, $proof->snapshot, ['g' => true, 'h' => 'a', 'k' => false]);
        $second = new Alternative($proof->root, $proof->contextRoot, $proof->snapshot, ['g' => true, 'h' => 'b']);
        $third = new Alternative($proof->root, $proof->contextRoot, $proof->snapshot, ['h' => 'a', 'g' => true, 'k' => true]);

        self::assertSame(['g' => true], SiteReader::guards([$first, $second]));
        self::assertSame(['g' => true, 'h' => 'a'], SiteReader::guards([$first, $third]));
        self::assertSame([], SiteReader::guards([$second, new Alternative($proof->root, $proof->contextRoot, $proof->snapshot, ['g' => false])]));
        self::assertSame(['g' => true, 'h' => 'b'], SiteReader::guards([$second, $second]));
    }
}
