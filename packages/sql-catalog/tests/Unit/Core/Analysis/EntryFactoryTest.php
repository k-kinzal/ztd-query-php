<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Analysis;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SqlCatalog\Core\Analysis\BindingSet;
use SqlCatalog\Core\Analysis\EntryFactory;
use SqlCatalog\Core\Analysis\StatementRecord;
use SqlCatalog\Core\Catalog\CallSite;
use SqlCatalog\Core\Catalog\CatalogEntry;
use SqlCatalog\Core\Catalog\EntryIdentity;
use SqlCatalog\Core\Catalog\Finding;
use SqlCatalog\Core\Catalog\FindingRule;
use SqlCatalog\Core\Catalog\ParameterSet;
use SqlCatalog\Core\Catalog\Placeholder;
use SqlCatalog\Core\Catalog\Resolution;
use SqlCatalog\Core\Catalog\Severity;
use SqlCatalog\Core\Catalog\ValueDomain;
use SqlCatalog\Core\Evaluation\Domain;
use SqlCatalog\Core\Evaluation\LiteralTerm;
use SqlCatalog\Core\Evaluation\OpaqueTerm;
use SqlCatalog\Core\Evaluation\PatternTerm;
use SqlCatalog\Core\Sql\PlaceholderRef;
use SqlCatalog\Core\Sql\PlaceholderScanner;
use SqlCatalog\Core\Sql\SqlLexer;
use SqlCatalog\Core\Sql\SqlToken;
use SqlCatalog\Core\Sql\StatementKind;
use SqlCatalog\Core\Sql\StatementKindReader;
use SqlCatalog\Core\Sql\TableReader;
use SqlCatalog\Core\Text\LiteralText;
use SqlCatalog\Core\Text\Origin;
use SqlCatalog\Core\Text\TextGeneralization;
use SqlCatalog\Core\Text\TextHole;
use SqlCatalog\Core\Text\TextPattern;
use SqlCatalog\Core\Type\TypeShape;

#[CoversClass(EntryFactory::class)]
#[UsesClass(BindingSet::class)]
#[UsesClass(StatementRecord::class)]
#[UsesClass(CallSite::class)]
#[UsesClass(CatalogEntry::class)]
#[UsesClass(EntryIdentity::class)]
#[UsesClass(Finding::class)]
#[UsesClass(FindingRule::class)]
#[UsesClass(ParameterSet::class)]
#[UsesClass(Placeholder::class)]
#[UsesClass(Resolution::class)]
#[UsesClass(Severity::class)]
#[UsesClass(ValueDomain::class)]
#[UsesClass(Domain::class)]
#[UsesClass(LiteralTerm::class)]
#[UsesClass(OpaqueTerm::class)]
#[UsesClass(PatternTerm::class)]
#[UsesClass(PlaceholderRef::class)]
#[UsesClass(PlaceholderScanner::class)]
#[UsesClass(SqlLexer::class)]
#[UsesClass(SqlToken::class)]
#[UsesClass(StatementKindReader::class)]
#[UsesClass(TableReader::class)]
#[UsesClass(LiteralText::class)]
#[UsesClass(Origin::class)]
#[UsesClass(TextGeneralization::class)]
#[UsesClass(TextHole::class)]
#[UsesClass(TextPattern::class)]
#[UsesClass(TypeShape::class)]
final class EntryFactoryTest extends TestCase
{
    public function testBuildTurnsRecordsIntoEntries(): void
    {
        $record = new StatementRecord(new CallSite('a.php', 1, 'f', 'pdo.query'), 'k', TextPattern::fromText('SELECT id FROM users'));

        $entries = (new EntryFactory())->build([$record]);

        self::assertCount(1, $entries);
        self::assertSame(StatementKind::Select, $entries[0]->kind);
        self::assertSame(['users'], $entries[0]->tables);
        self::assertSame([], $entries[0]->parameterSets);
    }

    public function testBuildOfNothingIsEmpty(): void
    {
        self::assertSame([], (new EntryFactory())->build([]));
    }

    public function testBuildMergesTheRunsOfOneStatementIntoItsParameterSets(): void
    {
        $site = new CallSite('a.php', 1, 'f', 'pdo.prepare');
        $pattern = TextPattern::fromText('SELECT * FROM t WHERE id = ?');
        $entries = (new EntryFactory())->build([
            new StatementRecord($site, 'k', $pattern),
            new StatementRecord($site, 'k', $pattern, bindings: [new BindingSet([Domain::literal(1)], [])]),
            new StatementRecord($site, 'k', $pattern, bindings: [new BindingSet([Domain::literal(2)], [])]),
        ]);

        self::assertCount(1, $entries);
        self::assertSame(['(1)', '(2)'], array_map(static fn (ParameterSet $set): string => $set->display(), $entries[0]->parameterSets));
        self::assertSame([1, 2], $entries[0]->placeholders[0]->value?->values);
    }

    public function testBuildKeepsEachTextWithItsOwnValues(): void
    {
        $site = new CallSite('a.php', 1, 'g', 'pdo.prepare');
        $entries = (new EntryFactory())->build([
            new StatementRecord($site, 'k', TextPattern::fromText('SELECT * FROM a WHERE x = ?'), bindings: [new BindingSet([Domain::literal(1)], [])]),
            new StatementRecord($site, 'k', TextPattern::fromText('SELECT * FROM b WHERE y = ?'), bindings: [new BindingSet([Domain::literal('two')], [])]),
        ]);

        self::assertSame(
            [['SELECT * FROM a WHERE x = ?', '(1)'], ['SELECT * FROM b WHERE y = ?', "('two')"]],
            array_map(static fn (CatalogEntry $entry): array => [$entry->sql(), $entry->parameterSets[0]->display()], $entries),
        );
    }

    public function testBuildGivesTwoIndistinguishableStatementsDistinctIdentifiers(): void
    {
        $pattern = TextPattern::fromHole(new TextHole(Origin::Budget, TypeShape::unknown()));
        $entries = (new EntryFactory())->build([
            new StatementRecord(new CallSite('a.php', 5, 'f', 'unreached'), 'a.php:40:unreached', $pattern),
            new StatementRecord(new CallSite('a.php', 5, 'f', 'unreached'), 'a.php:80:unreached', $pattern),
        ]);

        self::assertCount(2, $entries);
        self::assertNotSame($entries[0]->id, $entries[1]->id);
    }

    public function testBuildNamesALoneStatementAsItsOwnReadingWould(): void
    {
        $record = new StatementRecord(new CallSite('a.php', 1, 'f', 'pdo.query'), 'k', TextPattern::fromText('SELECT 1'));
        $factory = new EntryFactory();

        self::assertSame($factory->buildOne($record)->id, $factory->build([$record])[0]->id);
    }

    public function testBuildNumbersEachFurtherTwinOnceMore(): void
    {
        $pattern = TextPattern::fromHole(new TextHole(Origin::Budget, TypeShape::unknown()));
        $site = new CallSite('a.php', 5, 'f', 'unreached');
        $records = [
            new StatementRecord($site, 'a.php:40:unreached', $pattern),
            new StatementRecord($site, 'a.php:80:unreached', $pattern),
            new StatementRecord($site, 'a.php:120:unreached', $pattern),
        ];
        $factory = new EntryFactory();

        self::assertSame(
            [
                $factory->buildOne($records[0])->id,
                $factory->renumber($factory->buildOne($records[1]), $records[1], 1)->id,
                $factory->renumber($factory->buildOne($records[2]), $records[2], 2)->id,
            ],
            array_map(static fn (CatalogEntry $entry): string => $entry->id, $factory->build($records)),
        );
    }

    public function testBuildKeepsAnUndeterminedReadingBesideAResolvedOne(): void
    {
        $site = new CallSite('a.php', 1, 'f', 'pdo.query');
        $entries = (new EntryFactory())->build([
            new StatementRecord($site, 'k', TextPattern::fromHole(new TextHole(Origin::Parameter, TypeShape::unknown()))),
            new StatementRecord($site, 'k', TextPattern::fromText('SELECT 1')),
        ]);

        self::assertSame(['{$}', 'SELECT 1'], array_map(static fn (CatalogEntry $entry): string => $entry->sql(), $entries));
    }

    #[DataProvider('providerSearchClosure')]
    public function testBuildSharesSearchCompletionAcrossEveryCandidate(bool $truncated, TextPattern $other, bool $closed): void
    {
        $site = new CallSite('a.php', 1, 'f', 'pdo.query');
        $entries = (new EntryFactory())->build([
            new StatementRecord($site, 'k', TextPattern::fromText('SELECT 1')),
            new StatementRecord($site, 'k', $other, truncated: $truncated),
        ]);

        self::assertSame([$closed, $closed], array_map(static fn (CatalogEntry $entry): bool => $entry->searchClosed(), $entries));
    }

    /**
     * @return list<array{bool, TextPattern, bool}>
     */
    public static function providerSearchClosure(): array
    {
        $known = TextPattern::fromText('SELECT 2');
        $unknown = TextPattern::fromHole(new TextHole(Origin::Unresolved, TypeShape::unknown()));

        return [[false, $known, true], [true, $known, false], [false, $unknown, false], [true, $unknown, false]];
    }

    public function testBuildReportsARunBindingTheWrongNumberOfValues(): void
    {
        $record = new StatementRecord(new CallSite('a.php', 1, 'f', 'pdo.prepare'), 'k', TextPattern::fromText('SELECT ?'), bindings: [new BindingSet([Domain::literal(1), Domain::literal(2)], [])]);

        $rules = array_map(static fn (Finding $finding): FindingRule => $finding->rule, (new EntryFactory())->build([$record])[0]->findings);

        self::assertSame([FindingRule::PlaceholderCountMismatch], $rules);
    }

    public function testRenumberKeepsEverythingButTheIdentifier(): void
    {
        $factory = new EntryFactory();
        $record = new StatementRecord(new CallSite('a.php', 5, 'f', 'pdo.prepare'), 'k', TextPattern::fromText('SELECT ?'), bindings: [new BindingSet([Domain::literal(1)], [])]);
        $entry = $factory->buildOne($record);

        $renumbered = $factory->renumber($entry, $record, 1);

        self::assertNotSame($entry->id, $renumbered->id);
        self::assertSame($entry->sql(), $renumbered->sql());
        self::assertSame($entry->kind, $renumbered->kind);
        self::assertSame($entry->site, $renumbered->site);
        self::assertSame($entry->placeholders, $renumbered->placeholders);
        self::assertSame($entry->parameterSets, $renumbered->parameterSets);
    }

    public function testMergeFoldsTwoReadingsOfTheSameStatement(): void
    {
        $site = new CallSite('a.php', 1, 'f', 'pdo.prepare');
        $first = new StatementRecord($site, 'k', TextPattern::fromText('SELECT ?'), bindings: [new BindingSet([Domain::literal(1)], [])]);
        $second = new StatementRecord($site, 'k', TextPattern::fromText('SELECT ?'), bindings: [new BindingSet([Domain::literal(2)], [])]);

        $merged = (new EntryFactory())->merge([$first, $second]);

        self::assertCount(1, $merged);
        self::assertCount(2, $merged[0]->bindings);
    }

    public function testMergeKeepsTwoStatementsApartWhenTheirKeyAndTextRunTogether(): void
    {
        $site = new CallSite('a.php', 1, 'f', 'pdo.query');

        self::assertCount(2, (new EntryFactory())->merge([
            new StatementRecord($site, 'k', TextPattern::fromText('text:X')),
            new StatementRecord($site, 'ktext:', TextPattern::fromText('X')),
        ]));
    }

    public function testGroupBySiteKeepsTheCallsApartInTheOrderMet(): void
    {
        $site = new CallSite('a.php', 1, 'f', 'pdo.query');
        $groups = (new EntryFactory())->groupBySite([
            new StatementRecord($site, 'two', TextPattern::fromText('SELECT 2')),
            new StatementRecord($site, 'one', TextPattern::fromText('SELECT 1')),
            new StatementRecord($site, 'two', TextPattern::fromText('SELECT 3')),
        ]);

        self::assertSame(['two', 'one'], array_keys($groups));
        self::assertCount(2, $groups['two']);
    }

    public function testBuildOneReadsTheStatementKindTheCallImplies(): void
    {
        $record = new StatementRecord(new CallSite('a.php', 1, 'f', 'laravel.db.select'), 'k', TextPattern::fromText('users WHERE 1'), StatementKind::Select);

        self::assertSame(StatementKind::Select, (new EntryFactory())->buildOne($record)->kind);
    }

    public function testBuildOneCarriesTheFlagsOfTheRecord(): void
    {
        $site = new CallSite('a.php', 1, 'f', 'pdo.query');
        $factory = new EntryFactory();

        $plain = $factory->buildOne(new StatementRecord($site, 'k', TextPattern::fromText('SELECT 1')));
        $flagged = $factory->buildOne(new StatementRecord($site, 'k', TextPattern::fromText('SELECT 1'), null, true, ['App\\R::find'], true), true, false);

        self::assertSame([true, [], false, true], [$plain->correlated, $plain->through, $plain->truncated, $plain->siteClosed]);
        self::assertSame([false, ['App\\R::find'], true, false], [$flagged->correlated, $flagged->through, $flagged->truncated, $flagged->siteClosed]);
    }

    public function testBuildOneReadsFormatPlaceholdersOfAFormattedStatement(): void
    {
        $id = Domain::opaque(TypeShape::of(['int']), Origin::Parameter, '$id');
        $record = new StatementRecord(new CallSite('a.php', 1, 'f', 'wordpress.query'), 'k', TextPattern::fromText('SELECT * FROM t WHERE a = %d OR b = %s'), bindings: [new BindingSet([$id, Domain::literal('x')], [])], style: StatementRecord::STYLE_FORMAT);

        $entry = (new EntryFactory())->buildOne($record);

        self::assertSame(['%d', '%s'], array_map(static fn (Placeholder $placeholder): string => $placeholder->token, $entry->placeholders));
        self::assertSame(["(int \$id, 'x')"], array_map(static fn (ParameterSet $set): string => $set->display(), $entry->parameterSets));
        self::assertSame([], $entry->findings);
    }

    public function testBuildOneOfAStatementWithoutFormatStyleIgnoresPercentSigns(): void
    {
        $record = new StatementRecord(new CallSite('a.php', 1, 'f', 'pdo.query'), 'k', TextPattern::fromText("SELECT * FROM t WHERE a LIKE '%d' AND b = ?"));

        self::assertSame(['?'], array_map(static fn (Placeholder $placeholder): string => $placeholder->token, (new EntryFactory())->buildOne($record)->placeholders));
    }

    public function testBindPlaceholdersLinesValuesUpByPosition(): void
    {
        $pattern = TextPattern::fromText('SELECT ?, ?');
        $record = new StatementRecord(new CallSite('a.php', 1, 'f', 'pdo.prepare'), 'k', $pattern, bindings: [new BindingSet([Domain::literal('a'), Domain::literal('b')], [])]);

        $bound = (new EntryFactory())->bindPlaceholders((new PlaceholderScanner())->scan($pattern), $record);

        self::assertSame([['a'], ['b']], array_map(static fn (Placeholder $placeholder): ?array => $placeholder->value?->values, $bound));
        self::assertSame([0, 1], array_map(static fn (Placeholder $placeholder): int => $placeholder->position, $bound));
    }

    public function testBindPlaceholdersUnitesTheValuesOfEveryRun(): void
    {
        $pattern = TextPattern::fromText('SELECT :id');
        $record = new StatementRecord(new CallSite('a.php', 1, 'f', 'pdo.prepare'), 'k', $pattern, bindings: [new BindingSet([], ['id' => Domain::literal(7)]), new BindingSet([], []), new BindingSet([], ['id' => Domain::literal(8)])]);

        $bound = (new EntryFactory())->bindPlaceholders((new PlaceholderScanner())->scan($pattern), $record);

        self::assertSame([7, 8], $bound[0]->value?->values);
        self::assertSame('id', $bound[0]->name);
    }

    public function testBindPlaceholdersLeavesAPlaceholderNothingWasBoundToEmpty(): void
    {
        $pattern = TextPattern::fromText('SELECT * FROM t WHERE a = ? AND b = ?');
        $record = new StatementRecord(new CallSite('a.php', 1, 'f', 'pdo.prepare'), 'k', $pattern, bindings: [new BindingSet([1 => Domain::literal('x')], [])]);

        $bound = (new EntryFactory())->bindPlaceholders((new PlaceholderScanner())->scan($pattern), $record);

        self::assertNull($bound[0]->value);
        self::assertSame(['x'], $bound[1]->value?->values);
    }

    public function testBindPlaceholdersReadsANumberedPlaceholderByItsNumber(): void
    {
        $pattern = TextPattern::fromText('SELECT $2, $1');
        $record = new StatementRecord(new CallSite('a.php', 1, 'f', 'pg.query'), 'k', $pattern, bindings: [new BindingSet([Domain::literal('a'), Domain::literal('b')], [])]);

        $bound = (new EntryFactory())->bindPlaceholders((new PlaceholderScanner())->scan($pattern), $record);

        self::assertSame([['b'], ['a']], array_map(static fn (Placeholder $placeholder): ?array => $placeholder->value?->values, $bound));
    }

    public function testParameterSetsListOneValuePerPlaceholderForEachRun(): void
    {
        $pattern = TextPattern::fromText('SELECT * FROM t WHERE a = ? AND b = :b AND c = ?');
        $record = new StatementRecord(new CallSite('a.php', 1, 'f', 'pdo.prepare'), 'k', $pattern, bindings: [
            new BindingSet([Domain::literal(1), Domain::literal(3)], ['b' => Domain::literal(2)]),
            new BindingSet([Domain::literal(4)], [], false),
        ]);

        $sets = (new EntryFactory())->parameterSets((new PlaceholderScanner())->scan($pattern), $record);

        self::assertSame(['(1, 2, 3)', '(4, ∅, ∅, …)'], array_map(static fn (ParameterSet $set): string => $set->display(), $sets));
        self::assertSame([true, false], array_map(static fn (ParameterSet $set): bool => $set->complete, $sets));
    }

    public function testParameterSetsCountTheValuesSentBeyondThePlaceholders(): void
    {
        $pattern = TextPattern::fromText('SELECT ?');
        $record = new StatementRecord(new CallSite('a.php', 1, 'f', 'pdo.prepare'), 'k', $pattern, bindings: [new BindingSet([Domain::literal(1), Domain::literal(2), Domain::literal(3)], [])]);

        $sets = (new EntryFactory())->parameterSets((new PlaceholderScanner())->scan($pattern), $record);

        self::assertSame('(1)', $sets[0]->display());
        self::assertSame(2, $sets[0]->extra);
    }

    public function testParameterSetsReadANumberedFormatPlaceholderByItsNumber(): void
    {
        $pattern = TextPattern::fromText('SELECT * FROM t WHERE a = %1$d OR b = %1$d');
        $record = new StatementRecord(new CallSite('a.php', 1, 'f', 'wordpress.query'), 'k', $pattern, bindings: [new BindingSet([Domain::literal(5)], [])], style: StatementRecord::STYLE_FORMAT);

        $sets = (new EntryFactory())->parameterSets((new PlaceholderScanner())->scanFormat($pattern), $record);

        self::assertSame('(5, 5)', $sets[0]->display());
    }

    public function testParameterSetsOfAStatementNothingIsBoundToAreEmpty(): void
    {
        $pattern = TextPattern::fromText('SELECT ?');
        $record = new StatementRecord(new CallSite('a.php', 1, 'f', 'pdo.query'), 'k', $pattern);

        self::assertSame([], (new EntryFactory())->parameterSets((new PlaceholderScanner())->scan($pattern), $record));
    }

    public function testFindingsReportADynamicStatement(): void
    {
        $pattern = TextPattern::fromText('SELECT * FROM users WHERE a = ')->concat(TextPattern::fromHole(new TextHole(Origin::Parameter, TypeShape::unknown())));
        $record = new StatementRecord(new CallSite('a.php', 1, 'f', 'pdo.query'), 'k', $pattern);

        $rules = array_map(static fn (Finding $finding): FindingRule => $finding->rule, (new EntryFactory())->findings($pattern, $record, 0));

        self::assertSame([FindingRule::DynamicSql], $rules);
    }

    public function testFindingsReportExternalInputOnceHoweverManyValuesCarryIt(): void
    {
        $pattern = TextPattern::fromText('SELECT * FROM users WHERE a = ')
            ->concat(TextPattern::fromHole(new TextHole(Origin::External, TypeShape::unknown())))
            ->concat(TextPattern::fromText(' AND b = '))
            ->concat(TextPattern::fromHole(new TextHole(Origin::External, TypeShape::unknown())));
        $record = new StatementRecord(new CallSite('a.php', 1, 'f', 'pdo.query'), 'k', $pattern);

        $rules = array_map(static fn (Finding $finding): FindingRule => $finding->rule, (new EntryFactory())->findings($pattern, $record, 0));

        self::assertSame([FindingRule::DynamicSql, FindingRule::ExternalInput], $rules);
    }

    public function testFindingsReportAStatementThatDidNotResolveAtAll(): void
    {
        $pattern = TextPattern::fromHole(new TextHole(Origin::Parameter, TypeShape::unknown()));
        $record = new StatementRecord(new CallSite('a.php', 1, 'f', 'pdo.query'), 'k', $pattern);

        $rules = array_map(static fn (Finding $finding): FindingRule => $finding->rule, (new EntryFactory())->findings($pattern, $record, 0));

        self::assertContains(FindingRule::UnresolvedSql, $rules);
    }

    public function testFindingsAreEmptyForAResolvedStatement(): void
    {
        $pattern = TextPattern::fromText('SELECT 1');

        self::assertSame([], (new EntryFactory())->findings($pattern, new StatementRecord(new CallSite('a.php', 1, 'f', 'pdo.query'), 'k', $pattern), 0));
    }

    public function testFindingsReportThatTheSearchDidNotClose(): void
    {
        $pattern = TextPattern::fromText('SELECT * FROM ')->concat(TextPattern::fromHole(new TextHole(Origin::Budget, TypeShape::unknown())));
        $record = new StatementRecord(new CallSite('a.php', 1, 'f', 'pdo.query'), 'k', $pattern, truncated: true);

        $rules = array_map(static fn (Finding $finding): FindingRule => $finding->rule, (new EntryFactory())->findings($pattern, $record, 0));

        self::assertSame([FindingRule::AnalysisIncomplete], $rules);
    }

    public function testFindingsReportAReadingALimitCutShortAlongsideAWrongCount(): void
    {
        $pattern = TextPattern::fromText('SELECT ?');
        $record = new StatementRecord(new CallSite('a.php', 1, 'f', 'pdo.prepare'), 'k', $pattern, truncated: true, bindings: [new BindingSet([Domain::literal(1), Domain::literal(2)], [])]);

        $rules = array_map(static fn (Finding $finding): FindingRule => $finding->rule, (new EntryFactory())->findings($pattern, $record, 1));

        self::assertSame([FindingRule::AnalysisIncomplete, FindingRule::PlaceholderCountMismatch], $rules);
    }

    public function testFindingsReportACallNotAnalyzedWithoutClaimingALimitCutItShort(): void
    {
        $pattern = TextPattern::fromHole(new TextHole(Origin::Unreached, TypeShape::unknown(), '$db->query($sql)'));
        $record = new StatementRecord(new CallSite('a.php', 1, 'f', 'pdo.query'), 'k', $pattern, truncated: true);

        $findings = (new EntryFactory())->findings($pattern, $record, 0);

        self::assertSame([FindingRule::CallNotAnalyzed], array_map(static fn (Finding $finding): FindingRule => $finding->rule, $findings));
    }

    public function testNotAnalyzedReasonSaysTheAnalysisStoppedBeforeReadingTheCall(): void
    {
        $record = new StatementRecord(new CallSite('a.php', 1, 'f', 'pdo.query'), 'a.php:10', TextPattern::fromHole(new TextHole(Origin::Unreached, TypeShape::unknown(), '$db->query($sql)')));

        self::assertSame('`$db->query($sql)` is a database call, but the analysis stopped before it read what the call is given.', (new EntryFactory())->notAnalyzedReason($record));
    }

    public function testNotAnalyzedReasonSaysTheReceiverCouldNotBeIdentified(): void
    {
        $record = new StatementRecord(new CallSite('a.php', 1, 'f', CallSite::UNMATCHED), 'a.php:10', TextPattern::fromHole(new TextHole(Origin::Unreached, TypeShape::unknown())));

        self::assertSame('The call is written the way a database call is written, but what it is called on could not be identified.', (new EntryFactory())->notAnalyzedReason($record));
    }

    public function testCountMismatchReportsARunBindingTheWrongNumberOfValues(): void
    {
        $record = new StatementRecord(new CallSite('a.php', 1, 'f', 'pdo.prepare'), 'k', TextPattern::fromText('SELECT ?'), bindings: [new BindingSet([Domain::literal(1)], []), new BindingSet([Domain::literal(1), Domain::literal(2)], [])]);

        self::assertSame('The statement has 1 placeholder(s) but 2 value(s) are bound.', (new EntryFactory())->countMismatch($record, 1)?->message);
    }

    public function testCountMismatchReportsValuesBoundToAStatementWithoutPlaceholders(): void
    {
        $record = new StatementRecord(new CallSite('a.php', 1, 'f', 'pdo.prepare'), 'k', TextPattern::fromText('SELECT 1'), bindings: [new BindingSet([Domain::literal(1)], [])]);

        self::assertSame(FindingRule::PlaceholderCountMismatch, (new EntryFactory())->countMismatch($record, 0)?->rule);
    }

    #[DataProvider('providerCountAgrees')]
    public function testCountMismatchStaysQuietWhenNoRunIsKnownToDisagree(StatementRecord $record, int $placeholders): void
    {
        self::assertNull((new EntryFactory())->countMismatch($record, $placeholders));
    }

    /**
     * @return array<string, array{StatementRecord, int}>
     */
    public static function providerCountAgrees(): array
    {
        $site = new CallSite('a.php', 1, 'f', 'pdo.prepare');
        $one = TextPattern::fromText('SELECT ?');

        return [
            'the counts agree' => [new StatementRecord($site, 'k', $one, bindings: [new BindingSet([Domain::literal(1)], [])]), 1],
            'by position and by name' => [new StatementRecord($site, 'k', TextPattern::fromText('SELECT ?, :id'), bindings: [new BindingSet([Domain::literal(1)], ['id' => Domain::literal(2)])]), 2],
            'nothing bound' => [new StatementRecord($site, 'k', $one), 1],
            'an empty run of a statement without placeholders' => [new StatementRecord($site, 'k', TextPattern::fromText('SELECT 1'), bindings: [new BindingSet([], [])]), 0],
            'values only partly known' => [new StatementRecord($site, 'k', $one, bindings: [new BindingSet([], [], false)]), 1],
            'a text not fully known' => [new StatementRecord($site, 'k', TextPattern::fromText('SELECT ? FROM ')->concat(TextPattern::fromHole(new TextHole(Origin::Parameter, TypeShape::unknown()))), bindings: [new BindingSet([], [])]), 1],
        ];
    }
}
