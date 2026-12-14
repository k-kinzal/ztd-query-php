<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Analysis;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SqlCatalog\Core\Analysis\BindingSet;
use SqlCatalog\Core\Analysis\StatementRecord;
use SqlCatalog\Core\Catalog\CallSite;
use SqlCatalog\Core\Evaluation\Domain;
use SqlCatalog\Core\Evaluation\LiteralTerm;
use SqlCatalog\Core\Sql\StatementKind;
use SqlCatalog\Core\Text\LiteralText;
use SqlCatalog\Core\Text\TextPattern;

#[CoversClass(StatementRecord::class)]
#[UsesClass(BindingSet::class)]
#[UsesClass(CallSite::class)]
#[UsesClass(Domain::class)]
#[UsesClass(LiteralTerm::class)]
#[UsesClass(LiteralText::class)]
#[UsesClass(TextPattern::class)]
final class StatementRecordTest extends TestCase
{
    public function testKeyIsTheSameForTheSameTextAtTheSameSite(): void
    {
        $site = new CallSite('a.php', 3, 'f', 'pdo.query');
        $one = new StatementRecord($site, 'a.php:10:pdo.query', TextPattern::fromText('SELECT 1'));
        $two = new StatementRecord($site, 'a.php:10:pdo.query', TextPattern::fromText('SELECT 1'), StatementKind::Select, true);

        self::assertSame($one->key(), $two->key());
    }

    public function testKeyTellsAnotherTextOrSiteApart(): void
    {
        $site = new CallSite('a.php', 3, 'f', 'pdo.query');
        $record = new StatementRecord($site, 'a.php:10:pdo.query', TextPattern::fromText('SELECT 1'));

        self::assertNotSame($record->key(), (new StatementRecord($site, 'a.php:10:pdo.query', TextPattern::fromText('SELECT 2')))->key());
        self::assertNotSame($record->key(), (new StatementRecord($site, 'a.php:20:pdo.query', TextPattern::fromText('SELECT 1')))->key());
    }

    public function testAbsorbKeepsEveryDistinctSetOfValuesOnce(): void
    {
        $site = new CallSite('a.php', 3, 'f', 'pdo.prepare');
        $pattern = TextPattern::fromText('SELECT * FROM t WHERE id = ?');
        $one = new StatementRecord($site, 'k', $pattern, bindings: [new BindingSet([Domain::literal(1)], [])]);
        $two = new StatementRecord($site, 'k', $pattern, bindings: [new BindingSet([Domain::literal(2)], []), new BindingSet([Domain::literal(1)], [])]);

        $merged = $one->absorb($two);

        self::assertSame([1, 2], array_map(static fn (BindingSet $set): mixed => $set->positional[0]->soleLiteral()?->value, $merged->bindings));
        self::assertCount(1, $one->bindings);
    }

    public function testAbsorbCombinesTheFlags(): void
    {
        $site = new CallSite('a.php', 3, 'f', 'wordpress.query');
        $pattern = TextPattern::fromText('SELECT * FROM t WHERE id = %d');
        $plain = new StatementRecord($site, 'k', $pattern);
        $other = new StatementRecord($site, 'k', $pattern, StatementKind::Select, true, ['App\\Repo::find'], true, [], StatementRecord::STYLE_FORMAT);

        $merged = $plain->absorb($other);

        self::assertSame(StatementKind::Select, $merged->kind);
        self::assertTrue($merged->combined);
        self::assertSame(['App\\Repo::find'], $merged->through);
        self::assertTrue($merged->truncated);
        self::assertSame(StatementRecord::STYLE_FORMAT, $merged->style);
    }

    public function testAbsorbKeepsWhatThisRecordAlreadySays(): void
    {
        $site = new CallSite('a.php', 3, 'f', 'pdo.query');
        $pattern = TextPattern::fromText('SELECT 1');
        $first = new StatementRecord($site, 'k', $pattern, StatementKind::Select, through: ['first']);
        $second = new StatementRecord($site, 'k', $pattern, StatementKind::Delete, through: ['second']);

        $merged = $first->absorb($second);

        self::assertSame(StatementKind::Select, $merged->kind);
        self::assertSame(['first'], $merged->through);
        self::assertFalse($merged->combined);
        self::assertFalse($merged->truncated);
        self::assertSame(StatementRecord::STYLE_SQL, $merged->style);
        self::assertSame($site, $merged->site);
        self::assertSame('k', $merged->siteKey);
        self::assertSame($pattern, $merged->pattern);
    }
}
