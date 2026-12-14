<?php

declare(strict_types=1);

namespace Tests\Unit\Reporter\Html\Value;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SqlCatalog\Core\Catalog\CallSite;
use SqlCatalog\Core\Catalog\CatalogEntry;
use SqlCatalog\Core\Catalog\ParameterSet;
use SqlCatalog\Core\Catalog\Placeholder;
use SqlCatalog\Core\Catalog\ValueDomain;
use SqlCatalog\Core\Sql\StatementKind;
use SqlCatalog\Core\Text\LiteralText;
use SqlCatalog\Core\Text\TextPattern;
use SqlCatalog\Reporter\Html\HtmlText;
use SqlCatalog\Reporter\Html\Value\ValueCandidates;

#[CoversClass(ValueCandidates::class)]
#[UsesClass(CallSite::class)]
#[UsesClass(CatalogEntry::class)]
#[UsesClass(HtmlText::class)]
#[UsesClass(LiteralText::class)]
#[UsesClass(ParameterSet::class)]
#[UsesClass(Placeholder::class)]
#[UsesClass(TextPattern::class)]
#[UsesClass(ValueDomain::class)]
final class ValueCandidatesTest extends TestCase
{
    public function testRenderListsEachSetOfValuesAsARowUnderItsPlaceholders(): void
    {
        $id = new ValueDomain('int', [], false, ['parameter'], ['$id']);
        $entry = new CatalogEntry('a1', StatementKind::Select, TextPattern::fromText('SELECT id FROM users WHERE id = :id AND status = :status'), ['users'], [
            new Placeholder(':id', 0, 'id', $id),
            new Placeholder(':status', 1, 'status', new ValueDomain('string', ['active', 'banned'], true, [])),
        ], new CallSite('a.php', 3, 'f', 'pdo.prepare'), [], parameterSets: [
            new ParameterSet([$id, new ValueDomain('string', ['active'], true, [])]),
            new ParameterSet([$id, new ValueDomain('string', ['banned'], true, [])]),
        ]);

        self::assertSame(
            '<section><h2 id="value-candidates">Value candidates<span class="count">2</span></h2>'
                . '<p class="muted">The values sent together with this statement, one row per way of executing it that was found. '
                . 'The statement text above is the same in every row; only the values differ.</p>'
                . '<div class="table-wrap"><table><thead><tr><th scope="col" class="tight">#</th><th scope="col"><code>:id</code></th><th scope="col"><code>:status</code></th></tr></thead>'
                . '<tbody><tr><td class="tight">1</td><td><code>int</code> from <code>$id</code> <span class="muted">parameter</span></td><td><code>&#039;active&#039;</code></td></tr>'
                . '<tr><td class="tight">2</td><td><code>int</code> from <code>$id</code> <span class="muted">parameter</span></td><td><code>&#039;banned&#039;</code></td></tr></tbody></table></div></section>',
            (new ValueCandidates())->render($entry),
        );
    }

    public function testRenderWritesNothingWhenNoValuesWereFound(): void
    {
        $entry = new CatalogEntry('a1', StatementKind::Select, TextPattern::fromText('SELECT 1'), [], [], new CallSite('a.php', 3, 'f', 'pdo.query'), []);

        self::assertSame('', (new ValueCandidates())->render($entry));
    }

    public function testRenderAddsANotesColumnWhenASetIsPartlyKnown(): void
    {
        $entry = new CatalogEntry('a1', StatementKind::Select, TextPattern::fromText('SELECT 1 WHERE a = ?'), [], [
            new Placeholder('?', 0, null, null),
        ], new CallSite('a.php', 3, 'f', 'pdo.prepare'), [], parameterSets: [new ParameterSet([null], false)]);

        self::assertStringContainsString(
            '<th scope="col"><code>?</code></th><th scope="col">Notes</th></tr></thead><tbody><tr><td class="tight">1</td><td><span class="none">nothing bound</span></td>'
                . '<td><span class="chip chip-sm tone-warn" title="The array of values was only partly known, so more values may be sent than are listed">partly known</span></td></tr>',
            (new ValueCandidates())->render($entry),
        );
    }

    public function testColumnsCoverEveryPlaceholderAndEveryValueSent(): void
    {
        $value = new ValueDomain('int', [1], true, []);
        $site = new CallSite('a.php', 3, 'f', 'pdo.prepare');
        $placeholders = [new Placeholder('?', 0, null, $value), new Placeholder('?', 1, null, $value)];

        self::assertSame(2, (new ValueCandidates())->columns(new CatalogEntry('a', StatementKind::Select, TextPattern::fromText('SELECT ?, ?'), [], $placeholders, $site, [], parameterSets: [new ParameterSet([$value])])));
        self::assertSame(3, (new ValueCandidates())->columns(new CatalogEntry('b', StatementKind::Select, TextPattern::fromText('SELECT ?, ?'), [], $placeholders, $site, [], parameterSets: [new ParameterSet([$value, $value, $value])])));
    }

    /**
     * @return iterable<string, array{list<ParameterSet>, bool}>
     */
    public static function providerHasNotes(): iterable
    {
        yield 'every set complete' => [[new ParameterSet([]), new ParameterSet([null])], false];
        yield 'one set partly known' => [[new ParameterSet([]), new ParameterSet([], false)], true];
        yield 'one set sends more' => [[new ParameterSet([], true, 1)], true];
        yield 'no sets' => [[], false];
    }

    /**
     * @param list<ParameterSet> $sets
     */
    #[DataProvider('providerHasNotes')]
    public function testHasNotesSaysWhetherAnySetNeedsOne(array $sets, bool $expected): void
    {
        self::assertSame($expected, (new ValueCandidates())->hasNotes($sets));
    }

    public function testHeaderNamesAColumnNoPlaceholderStandsFor(): void
    {
        $entry = new CatalogEntry('a1', StatementKind::Select, TextPattern::fromText('SELECT :a'), [], [
            new Placeholder(':a', 0, 'a', null),
        ], new CallSite('a.php', 3, 'f', 'pdo.prepare'), []);

        self::assertSame(
            '<th scope="col" class="tight">#</th><th scope="col"><code>:a</code></th><th scope="col"><span class="none">value 2</span></th><th scope="col">Notes</th>',
            (new ValueCandidates())->header($entry, 2, true),
        );
    }

    public function testLabelNumbersATokenWrittenMoreThanOnce(): void
    {
        $placeholders = [new Placeholder('%s', 0, null, null), new Placeholder('%d', 1, null, null), new Placeholder('%s', 2, null, null)];

        self::assertSame('<code>%s</code> <span class="muted">3</span>', (new ValueCandidates())->label($placeholders[2], $placeholders));
        self::assertSame('<code>%d</code>', (new ValueCandidates())->label($placeholders[1], $placeholders));
    }

    public function testRowLeavesACellEmptyWhereTheSetSendsNoValue(): void
    {
        $set = new ParameterSet([new ValueDomain('int', [1], true, [])], true, 1);

        self::assertSame(
            '<tr><td class="tight">4</td><td><code>1</code></td><td></td><td><span class="chip chip-sm tone-warn" title="More values are sent than the statement has placeholders">+1 beyond the placeholders</span></td></tr>',
            (new ValueCandidates())->row(4, $set, 2, true),
        );
    }

    /**
     * @return iterable<string, array{ValueDomain|null, string}>
     */
    public static function providerCell(): iterable
    {
        yield 'nothing bound' => [null, '<span class="none">nothing bound</span>'];
        yield 'literals' => [new ValueDomain('int|string|null', ["it's", 2, null], true, []), '<code>&#039;it&#039;s&#039;</code> <span class="muted">|</span> <code>2</code> <span class="muted">|</span> <code>NULL</code>'];
        yield 'literal or open' => [
            new ValueDomain('string', ['a'], false, ['external'], ["\$_GET['q']"]),
            '<code>&#039;a&#039;</code> <span class="muted">|</span> <code>string</code> from <code>$_GET[&#039;q&#039;]</code> <span class="muted">external</span>',
        ];
        yield 'open with nothing known' => [new ValueDomain('mixed', [], false, []), '<code>mixed</code>'];
    }

    #[DataProvider('providerCell')]
    public function testCellWritesTheLiteralsThenWhatIsLeftOpen(?ValueDomain $value, string $expected): void
    {
        self::assertSame($expected, (new ValueCandidates())->cell($value));
    }

    public function testOpenNamesTheTypeTheExpressionsAndWhereTheyComeFrom(): void
    {
        self::assertSame(
            '<code>int</code> from <code>$id</code>, <code>$_POST[&quot;id&quot;]</code> <span class="muted">parameter, external</span>',
            (new ValueCandidates())->open(new ValueDomain('int', [], false, ['parameter', 'external'], ['$id', '$_POST["id"]'])),
        );
    }

    /**
     * @return iterable<string, array{ParameterSet, string}>
     */
    public static function providerNotes(): iterable
    {
        yield 'complete' => [new ParameterSet([]), ''];
        yield 'partly known and more' => [
            new ParameterSet([], false, 2),
            '<span class="chip chip-sm tone-warn" title="The array of values was only partly known, so more values may be sent than are listed">partly known</span>'
                . '<span class="chip chip-sm tone-warn" title="More values are sent than the statement has placeholders">+2 beyond the placeholders</span>',
        ];
    }

    #[DataProvider('providerNotes')]
    public function testNotesMarkASetThatIsNotAllTheValuesSent(ParameterSet $set, string $expected): void
    {
        self::assertSame($expected, (new ValueCandidates())->notes($set));
    }
}
