<?php

declare(strict_types=1);

namespace Tests\Unit\Shadow\Write;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use ZtdQuery\Connection\ResultColumn;
use ZtdQuery\Connection\ResultSet;
use ZtdQuery\Schema\ColumnDeclaration;
use ZtdQuery\Schema\ColumnTypeFamily;
use ZtdQuery\Shadow\Write\ProposalColumns;
use ZtdQuery\Shadow\Write\ProposedRow;
use ZtdQuery\Shadow\Write\ValueSource;

#[CoversClass(ProposalColumns::class)]
#[UsesClass(ProposedRow::class)]
#[UsesClass(ResultSet::class)]
#[UsesClass(ResultColumn::class)]
#[UsesClass(ColumnDeclaration::class)]
final class ProposalColumnsTest extends TestCase
{
    public function testOmittedNamesTheCarriedColumnOfAColumn(): void
    {
        self::assertSame('__ztd_omitted_name', (new ProposalColumns())->omitted('name'));
    }

    public function testCarriedListsTheCarriedColumnOfEachColumnInOrder(): void
    {
        self::assertSame(['__ztd_omitted_a', '__ztd_omitted_b'], (new ProposalColumns(['a', 'b']))->carried());
    }

    public function testReadTakesTheCarriedColumnsOffTheRowsAndTheColumns(): void
    {
        $type = new ColumnDeclaration(ColumnTypeFamily::INTEGER, 'INT');
        $result = new ResultSet(
            [3 => ['id' => 1, 'n' => null, '__ztd_omitted_n' => 1], 4 => ['id' => 2, 'n' => null, '__ztd_omitted_n' => 0]],
            [new ResultColumn('id', $type), new ResultColumn('n', $type), new ResultColumn('__ztd_omitted_n', $type)],
        );

        [$read, $proposals] = (new ProposalColumns(['n']))->read($result);

        self::assertSame([3 => ['id' => 1, 'n' => null], 4 => ['id' => 2, 'n' => null]], $read->rows);
        self::assertSame(['id', 'n'], array_map(static fn (ResultColumn $column): string => $column->name, $read->columns));
        self::assertSame([ValueSource::Omitted, ValueSource::Given], array_map(static fn (ProposedRow $row): ValueSource => $row->source('n'), $proposals ?? []));
    }

    public function testReadTellsNothingWhenNoColumnIsNamed(): void
    {
        $result = new ResultSet([['id' => 1]], []);

        self::assertSame([$result, null], (new ProposalColumns())->read($result));
    }

    public function testSourcesReadsTheFlagWhetherAnIntegerOrAString(): void
    {
        $columns = new ProposalColumns(['a', 'b', 'c']);

        self::assertSame(
            ['a' => ValueSource::Omitted, 'b' => ValueSource::Given, 'c' => ValueSource::Given],
            $columns->sources(['__ztd_omitted_a' => '1', '__ztd_omitted_b' => '0']),
        );
    }
}
