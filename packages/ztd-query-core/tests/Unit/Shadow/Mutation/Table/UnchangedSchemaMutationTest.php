<?php

declare(strict_types=1);

namespace Tests\Unit\Shadow\Mutation\Table;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use ZtdQuery\Schema\RowSet;
use ZtdQuery\Shadow\Mutation\Table\UnchangedSchemaMutation;
use ZtdQuery\Shadow\ShadowStore;

#[CoversClass(UnchangedSchemaMutation::class)]
#[UsesClass(RowSet::class)]
#[UsesClass(ShadowStore::class)]
final class UnchangedSchemaMutationTest extends TestCase
{
    public function testApplyChangesNothing(): void
    {
        $store = new ShadowStore();
        $store->set('t', [['id' => 1]]);

        (new UnchangedSchemaMutation('t'))->apply($store, [['id' => 2]]);

        self::assertSame(['t' => [['id' => 1]]], $store->getAll());
    }

    public function testTableNameIsTheNameTheStatementNames(): void
    {
        self::assertSame('i', (new UnchangedSchemaMutation('i'))->tableName());
    }
}
