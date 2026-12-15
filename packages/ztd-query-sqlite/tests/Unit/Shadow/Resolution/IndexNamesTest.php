<?php

declare(strict_types=1);

namespace Tests\Unit\Shadow\Resolution;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use ZtdQuery\Platform\Sqlite\Shadow\Resolution\IndexNames;
use ZtdQuery\Schema\Key\TableIndex;
use ZtdQuery\Schema\TableDefinition;
use ZtdQuery\Schema\TableDefinitionRegistry;

#[CoversClass(IndexNames::class)]
#[UsesClass(TableIndex::class)]
final class IndexNamesTest extends TestCase
{
    public function testOwnerIsTheTableThatHoldsAnIndexOfTheNameInAnyCase(): void
    {
        $registry = new TableDefinitionRegistry();
        $registry->register('users', new TableDefinition(['id'], [], ['id'], [], []));
        $registry->register('orders', (new TableDefinition(['id', 'code'], [], ['id'], [], []))->withIndexes(['Orders_Code' => new TableIndex('Orders_Code', ['code'], true)]));

        self::assertSame('orders', (new IndexNames($registry))->owner('orders_code'));
    }

    public function testOwnerIsNothingWhereNoTableHoldsTheIndex(): void
    {
        $registry = new TableDefinitionRegistry();
        $registry->register('users', new TableDefinition(['id'], [], ['id'], [], []));

        self::assertNull((new IndexNames($registry))->owner('users'));
    }
}
