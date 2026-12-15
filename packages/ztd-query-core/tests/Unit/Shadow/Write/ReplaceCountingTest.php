<?php

declare(strict_types=1);

namespace Tests\Unit\Shadow\Write;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use Tests\Fake\FakeUpsertCounting;
use Tests\Fake\FakeWritePolicy;
use ZtdQuery\Shadow\Mutation\Row\ReplaceMutation;
use ZtdQuery\Shadow\ShadowStore;

#[CoversNothing]
final class ReplaceCountingTest extends TestCase
{
    public function testReplacedIsAskedWithTheRowsTheTableHoldsWhenEachRowIsWritten(): void
    {
        $store = new ShadowStore();
        $store->set('t', [['id' => 1]]);
        $mutation = new ReplaceMutation('t', ['id'], policy: new FakeWritePolicy());

        $mutation->apply($store, [['id' => 1], ['id' => 2]]);

        self::assertSame(101 + 101, $mutation->affectedRows());
    }

    public function testReplacedIsNotAskedOfACountingThatHasNoReplace(): void
    {
        $mutation = new ReplaceMutation('t', ['id'], policy: new FakeWritePolicy([], new FakeUpsertCounting()));

        $mutation->apply(new ShadowStore(), [['id' => 1]]);

        self::assertNull($mutation->affectedRows());
    }
}
