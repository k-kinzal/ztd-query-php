<?php

declare(strict_types=1);

namespace Tests\Unit\Shadow\Write;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use Tests\Fake\FakeNullRefusal;
use Tests\Fake\FakeWritePolicy;
use ZtdQuery\Schema\TableDefinition;
use ZtdQuery\Shadow\Mutation\Row\InsertMutation;
use ZtdQuery\Shadow\ShadowStore;

#[CoversNothing]
final class WritePolicyTest extends TestCase
{
    public function testRefusalOfThePolicyLeavesOutTheRowWhereTheStatementLeavesOutBrokenRows(): void
    {
        $store = new ShadowStore();
        $policy = new FakeWritePolicy([new FakeNullRefusal(new TableDefinition(['a'], [], [], ['a'], []))]);

        (new InsertMutation('t', policy: $policy, leavesOutBrokenRows: true))->apply($store, [['a' => null], ['a' => 1]]);

        self::assertSame([['a' => 1]], $store->get('t'));
    }

    public function testCountingOfThePolicyIsTheCountTheMutationReports(): void
    {
        $mutation = new InsertMutation('t', policy: new FakeWritePolicy());

        $mutation->apply(new ShadowStore(), [['a' => 1]]);

        self::assertSame(10, $mutation->affectedRows());
    }
}
