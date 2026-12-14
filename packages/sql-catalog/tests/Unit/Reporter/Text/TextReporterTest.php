<?php

declare(strict_types=1);

namespace Tests\Unit\Reporter\Text;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SqlCatalog\Core\Catalog\AnalysisProblem;
use SqlCatalog\Core\Catalog\CallSite;
use SqlCatalog\Core\Catalog\Catalog;
use SqlCatalog\Core\Catalog\CatalogEntry;
use SqlCatalog\Core\Catalog\ParameterSet;
use SqlCatalog\Core\Catalog\ValueDomain;
use SqlCatalog\Core\Reporter\CatalogArtifacts;
use SqlCatalog\Core\Sql\StatementKind;
use SqlCatalog\Core\Text\Origin;
use SqlCatalog\Core\Text\TextHole;
use SqlCatalog\Core\Text\TextPattern;
use SqlCatalog\Core\Type\TypeShape;
use SqlCatalog\Facade\AnalysisOptions;
use SqlCatalog\Facade\Analyzer;
use SqlCatalog\Reporter\Text\TextReporter;

#[CoversClass(TextReporter::class)]
#[UsesClass(AnalysisOptions::class)]
#[UsesClass(Analyzer::class)]
#[UsesClass(AnalysisProblem::class)]
#[UsesClass(Catalog::class)]
#[UsesClass(CallSite::class)]
#[UsesClass(CatalogEntry::class)]
#[UsesClass(ParameterSet::class)]
#[UsesClass(\SqlCatalog\Core\Catalog\Resolution::class)]
#[UsesClass(TextHole::class)]
#[UsesClass(TextPattern::class)]
#[UsesClass(TypeShape::class)]
#[UsesClass(CatalogArtifacts::class)]
#[UsesClass(\SqlCatalog\Core\Analysis\EntryFactory::class)]
#[UsesClass(\SqlCatalog\Core\Analysis\EvaluationBudget::class)]
#[UsesClass(CallSite::class)]
#[UsesClass(CatalogEntry::class)]
#[UsesClass(\SqlCatalog\Core\Catalog\EntryIdentity::class)]
#[UsesClass(\SqlCatalog\Core\Catalog\Placeholder::class)]
#[UsesClass(ValueDomain::class)]
#[UsesClass(\SqlCatalog\Core\Evaluation\ArrayEntry::class)]
#[UsesClass(\SqlCatalog\Core\Evaluation\ArrayTerm::class)]
#[UsesClass(\SqlCatalog\Core\Evaluation\Domain::class)]
#[UsesClass(\SqlCatalog\Core\Evaluation\LiteralTerm::class)]
#[UsesClass(\SqlCatalog\Core\Evaluation\ObjectTerm::class)]
#[UsesClass(\SqlCatalog\Core\Evaluation\OpaqueTerm::class)]
#[UsesClass(\SqlCatalog\Extension\Doctrine\DoctrineExtension::class)]
#[UsesClass(\SqlCatalog\Core\Extension\ExtensionRegistry::class)]
#[UsesClass(\SqlCatalog\Extension\Laravel\LaravelExtension::class)]
#[UsesClass(\SqlCatalog\Extension\Mysqli\MysqliExtension::class)]
#[UsesClass(\SqlCatalog\Extension\Pdo\PdoExtension::class)]
#[UsesClass(\SqlCatalog\Core\Extension\SinkSpec::class)]
#[UsesClass(\SqlCatalog\Core\Php\FunctionShape::class)]
#[UsesClass(\SqlCatalog\Core\Php\ParameterShape::class)]
#[UsesClass(\SqlCatalog\Core\Php\ParsedFile::class)]
#[UsesClass(\SqlCatalog\Core\Php\ProgramIndex::class)]
#[UsesClass(\SqlCatalog\Core\Php\ProgramIndexBuilder::class)]
#[UsesClass(\SqlCatalog\Core\Php\SourceParser::class)]
#[UsesClass(\SqlCatalog\Core\Php\TypeReader::class)]
#[UsesClass(\SqlCatalog\Core\Source\SourceFile::class)]
#[UsesClass(\SqlCatalog\Core\Sql\PlaceholderRef::class)]
#[UsesClass(\SqlCatalog\Core\Sql\PlaceholderScanner::class)]
#[UsesClass(\SqlCatalog\Core\Sql\SqlLexer::class)]
#[UsesClass(\SqlCatalog\Core\Sql\SqlToken::class)]
#[UsesClass(\SqlCatalog\Core\Sql\StatementKindReader::class)]
#[UsesClass(\SqlCatalog\Core\Sql\TableReader::class)]
#[UsesClass(\SqlCatalog\Core\Text\LiteralText::class)]
#[UsesClass(TextPattern::class)]
#[UsesClass(TypeShape::class)]
#[UsesClass(\SqlCatalog\Core\Catalog\Finding::class)]
#[UsesClass(\SqlCatalog\Core\Catalog\FindingRule::class)]
#[UsesClass(\SqlCatalog\Core\Evaluation\PatternTerm::class)]
#[UsesClass(Origin::class)]
#[UsesClass(TextHole::class)]
#[UsesClass(\SqlCatalog\Extension\WordPress\WordPressExtension::class)]
#[UsesClass(\SqlCatalog\Core\Analysis\FunctionModel\Registry::class)]
final class TextReporterTest extends TestCase
{
    public function testNameIsHowTheCommandLineSelectsIt(): void
    {
        self::assertSame('text', (new TextReporter())->name());
    }

    public function testDescriptionMentionsWhatItProduces(): void
    {
        self::assertStringContainsString('terminal', (new TextReporter())->description());
    }

    public function testRenderWritesOneTextFile(): void
    {
        $artifacts = (new TextReporter())->render(new Catalog());
        self::assertSame([TextReporter::FILE], $artifacts->names());
        self::assertStringContainsString('0 statement(s)', (string) $artifacts->sole());
    }

    public function testRenderReportsTheFilesThatCouldNotBeRead(): void
    {
        $rendered = (string) (new TextReporter())->render(new Catalog([], [new AnalysisProblem('a.php', 'broken')]))->sole();
        self::assertStringContainsString('! a.php: broken', $rendered);
    }

    public function testEntryLinesShowTheStatementAndItsParameters(): void
    {
        $catalog = (new Analyzer())->analyzeSource([
            'a.php' => '<?php function f(PDO $d) { $s = $d->prepare("SELECT id FROM users WHERE id = ?"); $s->execute([7]); }',
        ]);
        $lines = (new TextReporter())->entryLines($catalog->entries()[0]);
        self::assertStringContainsString('a.php:1', $lines[0]);
        self::assertStringContainsString('SELECT', $lines[2]);
        self::assertStringContainsString('? = 7', $lines[4]);
    }

    public function testEntryLinesShowTheFindings(): void
    {
        $catalog = (new Analyzer())->analyzeSource([
            'a.php' => '<?php function f(PDO $d) { $d->query("SELECT " . $_GET["x"]); }',
        ]);
        $lines = (new TextReporter())->entryLines($catalog->entries()[0]);
        self::assertStringContainsString('[HIGH]', implode("\n", $lines));
    }

    public function testRenderWritesTheWholeReportExactly(): void
    {
        $catalog = (new Analyzer())->analyzeSource([
            'a.php' => '<?php function f(PDO $d) { $s = $d->prepare("SELECT id FROM users WHERE id = ?"); $s->execute([7]); }',
        ]);

        self::assertSame(
            'a.php:1  SELECT  ' . $catalog->entries()[0]->id . "\n"
            . '  in f via pdo.prepare' . "\n"
            . '  SELECT id FROM users WHERE id = ?' . "\n"
            . '  resolved' . "\n"
            . '  ? = 7' . "\n"
            . '  values: (7)' . "\n"
            . "\n"
            . 'Runtime reachability is not assessed.' . "\n"
            . '1 statement(s), 1 fully resolved, 0 finding(s), 0 unreadable file(s).' . "\n",
            (string) (new TextReporter())->render($catalog)->sole(),
        );
    }

    public function testEntryLinesAreWrittenExactly(): void
    {
        $catalog = (new Analyzer())->analyzeSource([
            'a.php' => '<?php function f(PDO $d) { $d->query("SELECT " . $_GET["x"]); }',
        ]);
        $entry = $catalog->entries()[0];

        self::assertSame(
            [
                'a.php:1  SELECT  ' . $entry->id,
                '  in f via pdo.query',
                '  SELECT {$}',
                '  external-input',
                '  [MEDIUM] dynamic-sql 1 value(s) are spliced into the statement text rather than bound.',
                '  [HIGH] external-input A value from external input reaches the statement text.',
            ],
            (new TextReporter())->entryLines($entry),
        );
    }

    public function testEntryLinesListTheValueCandidatesApartFromTheStatement(): void
    {
        $catalog = (new Analyzer())->analyzeSource([
            'a.php' => '<?php function f(PDO $d, int $id, bool $active) {'
                . ' $sql = "SELECT id FROM users WHERE id = ?"; $params = [$id];'
                . ' if ($active) { $sql .= " AND status = ?"; $params[] = "active"; }'
                . ' $s = $d->prepare($sql); $s->execute($params); }',
        ]);
        $reporter = new TextReporter();
        $values = array_map(
            static fn (CatalogEntry $entry): array => array_values(array_filter($reporter->entryLines($entry), static fn (string $line): bool => str_starts_with($line, '  values: '))),
            $catalog->entries(),
        );
        $statements = array_map(static fn (CatalogEntry $entry): string => $entry->sql(), $catalog->entries());

        self::assertSame(
            [
                'SELECT id FROM users WHERE id = ? AND status = ?' => ["  values: (int \$id, 'active')"],
                'SELECT id FROM users WHERE id = ?' => ['  values: (int $id)'],
            ],
            array_combine($statements, $values),
        );
    }

    /**
     * @return iterable<string, array{ParameterSet, string}>
     */
    public static function providerValuesLine(): iterable
    {
        yield 'complete' => [new ParameterSet([new ValueDomain('int', [], false, ['parameter'], ['$id']), new ValueDomain('string', ['active'], true, [])]), "values: (int \$id, 'active')"];
        yield 'nothing bound to a placeholder' => [new ParameterSet([null]), 'values: (∅)'];
        yield 'partly known' => [new ParameterSet([new ValueDomain('int', [1], true, [])], false), 'values: (1, …)  [partly known]'];
        yield 'more values than placeholders' => [new ParameterSet([new ValueDomain('int', [1], true, [])], true, 2), 'values: (1)  [2 more beyond the placeholders]'];
        yield 'partly known and more' => [new ParameterSet([], false, 1), 'values: (…)  [partly known; 1 more beyond the placeholders]'];
    }

    #[DataProvider('providerValuesLine')]
    public function testValuesLineWritesTheValuesSentTogether(ParameterSet $set, string $expected): void
    {
        self::assertSame($expected, (new TextReporter())->valuesLine($set));
    }

    public function testStatusLineSaysHowFarTheAnalyzerGot(): void
    {
        $catalog = (new Analyzer())->analyzeSource([
            'a.php' => '<?php function f(PDO $d, string $s): void { $d->query("SELECT " . $s); }',
        ]);

        self::assertSame('incomplete-model; search did not close', (new TextReporter())->statusLine($catalog->entries()[0]));
    }

    public function testStatusLineWarnsWhenTheSearchDidNotClose(): void
    {
        $entry = new CatalogEntry(
            'id',
            StatementKind::Select,
            TextPattern::fromHole(new TextHole(Origin::Budget, TypeShape::unknown())),
            [],
            [],
            new CallSite('a.php', 1, 'f', 'unreached'),
            [],
            false,
            ['App\\R::find', 'App\\R::run'],
        );

        self::assertSame(
            'incomplete; search did not close; alternatives may be unreachable; via App\\R::find -> App\\R::run',
            (new TextReporter())->statusLine($entry),
        );
    }

    public function testSummaryLineCountsWhatWasFound(): void
    {
        $catalog = (new Analyzer())->analyzeSource([
            'a.php' => '<?php function f(PDO $d) { $d->query("SELECT 1"); }',
        ]);
        self::assertSame(
            '1 statement(s), 1 fully resolved, 0 finding(s), 0 unreadable file(s).',
            (new TextReporter())->summaryLine($catalog),
        );
    }
}
