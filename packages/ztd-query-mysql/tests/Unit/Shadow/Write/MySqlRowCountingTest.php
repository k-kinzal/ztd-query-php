<?php

declare(strict_types=1);

namespace Tests\Unit\Shadow\Write;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use ZtdQuery\Platform\MySql\Shadow\Write\MySqlRowCounting;
use ZtdQuery\Schema\Key\CandidateKeyConflict;
use ZtdQuery\Schema\Key\CandidateKeyMatch;
use ZtdQuery\Schema\Key\CandidateKeySet;
use ZtdQuery\Schema\TableDefinition;
use ZtdQuery\Shadow\Row\RowMatch;

#[CoversClass(MySqlRowCounting::class)]
#[UsesClass(TableDefinition::class)]
#[UsesClass(CandidateKeySet::class)]
#[UsesClass(CandidateKeyMatch::class)]
#[UsesClass(CandidateKeyConflict::class)]
#[UsesClass(RowMatch::class)]
final class MySqlRowCountingTest extends TestCase
{
    public function testKeyOrderPutsThePrimaryKeyFirstThenUniqueKeysOfNotNullColumnsThenTheOthers(): void
    {
        $definition = new TableDefinition(['id', 'e', 'f', 'g'], [], ['id'], ['id', 'f', 'g'], ['e' => ['e'], 'f' => ['f'], 'eg' => ['e', 'g'], 'g' => ['g']]);

        self::assertSame(['PRIMARY', 'f', 'g', 'e', 'eg'], array_keys(MySqlRowCounting::keyOrder($definition)));
    }

    public function testInsertedCountsOne(): void
    {
        self::assertSame(1, (new MySqlRowCounting(new TableDefinition(['id'], [], ['id'], ['id'], [])))->inserted(['id' => 1]));
    }

    public function testReplacedCountsARowThatCollidesWithNothingOnce(): void
    {
        $counting = new MySqlRowCounting(new TableDefinition(['id', 'v'], [], ['id'], ['id'], []));

        self::assertSame(1, $counting->replaced(['id' => 2, 'v' => 'a'], [['id' => 1, 'v' => 'a']]));
    }

    public function testReplacedUpdatesInPlaceOnTheLastKeyCountingOneForTheSameRowAndTwoForAChangedOne(): void
    {
        $counting = new MySqlRowCounting(new TableDefinition(['id', 'v'], [], ['id'], ['id'], []));

        self::assertSame(
            [1, 2],
            [$counting->replaced(['id' => 1, 'v' => 'a'], [['id' => 1, 'v' => 'a']]), $counting->replaced(['id' => 1, 'v' => 'b'], [['id' => 1, 'v' => 'a']])],
        );
    }

    public function testReplacedDeletesARowItCollidesWithOnAKeyBeforeTheLast(): void
    {
        $counting = new MySqlRowCounting(new TableDefinition(['id', 'u'], [], ['id'], ['id', 'u'], ['u' => ['u']]));

        self::assertSame(
            [2, 3, 2],
            [
                $counting->replaced(['id' => 1, 'u' => 10], [['id' => 1, 'u' => 10]]),
                $counting->replaced(['id' => 1, 'u' => 20], [['id' => 1, 'u' => 10], ['id' => 2, 'u' => 20]]),
                $counting->replaced(['id' => 3, 'u' => 10], [['id' => 1, 'u' => 10]]),
            ],
        );
    }

    public function testReplacedTakesAUniqueKeyOfNullableColumnsAsTheLast(): void
    {
        $counting = new MySqlRowCounting(new TableDefinition(['id', 'e', 'f'], [], ['id'], ['id', 'f'], ['e' => ['e'], 'f' => ['f']]));

        self::assertSame(
            [2, 2],
            [
                $counting->replaced(['id' => 1, 'e' => 10, 'f' => 100], [['id' => 1, 'e' => 10, 'f' => 100]]),
                $counting->replaced(['id' => 2, 'e' => 10, 'f' => 200], [['id' => 1, 'e' => 10, 'f' => 100]]),
            ],
        );
    }

    public function testReplacedNeverUpdatesInPlaceInATableAForeignKeyReferences(): void
    {
        $counting = new MySqlRowCounting(new TableDefinition(['id', 'v'], [], ['id'], ['id'], []), true);

        self::assertSame(2, $counting->replaced(['id' => 1, 'v' => 'a'], [['id' => 1, 'v' => 'a']]));
    }

    public function testUpdatedCountsTwoForAChangedRowAndNothingForTheSameRow(): void
    {
        $counting = new MySqlRowCounting(new TableDefinition(['id', 'v'], [], ['id'], ['id'], []));

        self::assertSame([2, 0], [$counting->updated(['id' => 1, 'v' => 'a'], ['id' => 1, 'v' => 'b']), $counting->updated(['id' => 1, 'v' => 'a'], ['id' => 1, 'v' => 'a'])]);
    }
}
