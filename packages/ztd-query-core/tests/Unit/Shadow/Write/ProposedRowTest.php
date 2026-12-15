<?php

declare(strict_types=1);

namespace Tests\Unit\Shadow\Write;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use ZtdQuery\Shadow\Write\ProposedRow;
use ZtdQuery\Shadow\Write\ValueSource;

#[CoversClass(ProposedRow::class)]
final class ProposedRowTest extends TestCase
{
    public function testOmittingMarksTheListedColumnsAsTakingTheirDefault(): void
    {
        $row = ProposedRow::omitting(['id' => 1, 'name' => null], ['name']);

        self::assertSame(['id' => 1, 'name' => null], $row->values);
        self::assertSame(['name' => ValueSource::Omitted], $row->sources);
    }

    public function testValuesOfReturnsTheValuesOfEachRowInOrder(): void
    {
        self::assertSame([['id' => 1], ['id' => 2]], ProposedRow::valuesOf([new ProposedRow(['id' => 1]), new ProposedRow(['id' => 2])]));
    }

    public function testSourceIsGivenForAColumnTheRowSaysNothingAbout(): void
    {
        self::assertSame(ValueSource::Given, (new ProposedRow(['id' => 1]))->source('id'));
    }

    public function testSourceIsWhatTheRowTells(): void
    {
        self::assertSame(ValueSource::Omitted, (new ProposedRow(['id' => null], ['id' => ValueSource::Omitted]))->source('id'));
    }

    public function testOmittedColumnsListsOnlyTheColumnsThatTakeTheirDefault(): void
    {
        $row = new ProposedRow(['a' => null, 'b' => null], ['a' => ValueSource::Given, 'b' => ValueSource::Omitted]);

        self::assertSame(['b'], $row->omittedColumns());
    }
}
