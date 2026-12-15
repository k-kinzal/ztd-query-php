<?php

declare(strict_types=1);

namespace Tests\Unit\Shadow\Write;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use Tests\Fake\FakeRowCounting;
use ZtdQuery\Shadow\Mutation\Row\InsertMutation;
use ZtdQuery\Shadow\Mutation\Row\ReplaceMutation;
use ZtdQuery\Shadow\Mutation\UpsertExpression;
use ZtdQuery\Shadow\Mutation\UpsertMutation;
use ZtdQuery\Shadow\ShadowStore;
use ZtdQuery\Shadow\Write\WritePolicy;

#[CoversNothing]
final class RowCountingTest extends TestCase
{
    public function testInsertedIsAskedForEachRowAnInsertWrites(): void
    {
        $mutation = new InsertMutation('t', policy: new WritePolicy([], new FakeRowCounting()));

        $mutation->apply(new ShadowStore(), [['id' => 1], ['id' => 2]]);

        self::assertSame(20, $mutation->affectedRows());
    }

    public function testReplacedIsAskedWithTheRowsTheTableHoldsWhenEachRowIsWritten(): void
    {
        $store = new ShadowStore();
        $store->set('t', [['id' => 1]]);
        $mutation = new ReplaceMutation('t', ['id'], policy: new WritePolicy([], new FakeRowCounting()));

        $mutation->apply($store, [['id' => 1], ['id' => 2]]);

        self::assertSame(101 + 101, $mutation->affectedRows());
    }

    public function testUpdatedIsAskedForEachRowAnUpsertUpdates(): void
    {
        $store = new ShadowStore();
        $store->set('t', [['id' => 1, 'a' => 1]]);
        $mutation = new UpsertMutation('t', ['id'], ['a'], ['a' => UpsertExpression::literal(2)], policy: new WritePolicy([], new FakeRowCounting()));

        $mutation->apply($store, [['id' => 1, 'a' => 1]]);

        self::assertSame(1000, $mutation->affectedRows());
    }
}
