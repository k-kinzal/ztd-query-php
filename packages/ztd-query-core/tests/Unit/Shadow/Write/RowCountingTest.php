<?php

declare(strict_types=1);

namespace Tests\Unit\Shadow\Write;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use Tests\Fake\FakeWritePolicy;
use ZtdQuery\Shadow\Mutation\Row\InsertMutation;
use ZtdQuery\Shadow\Mutation\UpsertExpression;
use ZtdQuery\Shadow\Mutation\UpsertMutation;
use ZtdQuery\Shadow\ShadowStore;

#[CoversNothing]
final class RowCountingTest extends TestCase
{
    public function testInsertedIsAskedForEachRowAnInsertWrites(): void
    {
        $mutation = new InsertMutation('t', policy: new FakeWritePolicy());

        $mutation->apply(new ShadowStore(), [['id' => 1], ['id' => 2]]);

        self::assertSame(20, $mutation->affectedRows());
    }


    public function testUpdatedIsAskedForEachRowAnUpsertUpdates(): void
    {
        $store = new ShadowStore();
        $store->set('t', [['id' => 1, 'a' => 1]]);
        $mutation = new UpsertMutation('t', ['id'], ['a'], ['a' => UpsertExpression::literal(2)], policy: new FakeWritePolicy());

        $mutation->apply($store, [['id' => 1, 'a' => 1]]);

        self::assertSame(1000, $mutation->affectedRows());
    }
}
