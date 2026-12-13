<?php

declare(strict_types=1);

namespace Tests\Unit\Sqlite\Generation\Rewrite;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SqlFaker\Generation\Token\ProductionOccurrence;
use SqlFaker\Generation\Token\TerminalOccurrence;
use SqlFaker\Generation\Token\TerminalSequence;
use SqlFaker\Sqlite\Generation\Rewrite\IndexedColumnRule;

#[CoversClass(IndexedColumnRule::class)]
#[UsesClass(ProductionOccurrence::class)]
#[UsesClass(TerminalOccurrence::class)]
#[UsesClass(TerminalSequence::class)]
final class IndexedColumnRuleTest extends TestCase
{
    /**
     * @param list<string> $expected
     */
    #[DataProvider('providerOwners')]
    public function testRewriteDropsNullsOnlyFromIndexedColumns(string $owner, array $expected): void
    {
        $tokens = [
            new TerminalOccurrence('ID', 0, [0, 1], [$owner, 'sortlist']),
            new TerminalOccurrence('ASC', 1, [0, 1], [$owner, 'sortlist']),
            new TerminalOccurrence('NULLS', 2, [0, 1, 2], [$owner, 'sortlist', 'nulls']),
            new TerminalOccurrence('FIRST', 3, [0, 1, 2], [$owner, 'sortlist', 'nulls']),
        ];
        $input = new TerminalSequence($tokens, $tokens, productions: [
            new ProductionOccurrence(0, null, $owner, 0),
            new ProductionOccurrence(1, 0, 'sortlist', 1),
            new ProductionOccurrence(2, 1, 'nulls', 0),
        ]);
        $result = (new IndexedColumnRule())->rewrite($input);

        self::assertSame($expected, $result->names());
        self::assertSame($result, (new IndexedColumnRule())->rewrite($result));
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function providerOwners(): iterable
    {
        yield 'CREATE INDEX' => ['cmd', ['ID', 'ASC']];
        yield 'PRIMARY KEY or UNIQUE' => ['tcons', ['ID', 'ASC']];
        yield 'ON CONFLICT target' => ['upsert', ['ID', 'ASC']];
        yield 'ORDER BY' => ['orderby_opt', ['ID', 'ASC', 'NULLS', 'FIRST']];
        yield 'window ORDER BY' => ['window', ['ID', 'ASC', 'NULLS', 'FIRST']];
    }

    /**
     * @param list<string> $rules
     */
    #[DataProvider('providerRules')]
    public function testIsIndexedFindsTheOwnerOfTheInnermostSortList(array $rules, bool $expected): void
    {
        self::assertSame($expected, (new IndexedColumnRule())->isIndexed($rules));
    }

    /**
     * @return iterable<string, array{list<string>, bool}>
     */
    public static function providerRules(): iterable
    {
        yield 'index column' => [['cmd', 'sortlist', 'sortlist', 'nulls'], true];
        yield 'ORDER BY in an index expression' => [['cmd', 'sortlist', 'expr', 'select', 'orderby_opt', 'sortlist', 'nulls'], false];
        yield 'no owner' => [['sortlist', 'nulls'], false];
    }
}
