<?php

declare(strict_types=1);

namespace Tests\Unit\Shadow\Mutation;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Fake\FakeRowChecks;
use ZtdQuery\Shadow\Mutation\Row\InsertMutation;
use ZtdQuery\Shadow\Mutation\Row\MultiUpdateMutation;
use ZtdQuery\Shadow\Mutation\Row\ReplaceMutation;
use ZtdQuery\Shadow\Mutation\Row\UpdateMutation;
use ZtdQuery\Shadow\Mutation\RowCheckedMutation;
use ZtdQuery\Shadow\Mutation\UpsertMutation;
use ZtdQuery\Shadow\ShadowStore;

#[CoversNothing]
final class RowCheckedMutationTest extends TestCase
{
    #[DataProvider('providerMutation')]
    public function testCheckRowsWithHasAMutationAskAboutTheRowsItWritesBeforeWritingThem(RowCheckedMutation $mutation): void
    {
        $store = new ShadowStore();
        $store->set('t', []);
        $checks = new FakeRowChecks();
        $mutation->checkRowsWith($checks);

        $mutation->apply($store, [['id' => 1]]);

        self::assertSame([['t', [['id' => 1]]]], $checks->prepared);
    }

    /**
     * @return iterable<string, array{RowCheckedMutation}>
     */
    public static function providerMutation(): iterable
    {
        yield 'insert' => [new InsertMutation('t')];
        yield 'replace' => [new ReplaceMutation('t')];
        yield 'upsert' => [new UpsertMutation('t', ['id'])];
        yield 'update' => [new UpdateMutation('t', ['id'])];
    }

    public function testCheckRowsWithHasAMultiTableUpdateAskAboutNoTableItDoesNotUpdate(): void
    {
        $checks = new FakeRowChecks();
        $mutation = new MultiUpdateMutation([]);
        $mutation->checkRowsWith($checks);

        $mutation->apply(new ShadowStore(), [['id' => 1]]);

        self::assertSame([], $checks->prepared);
    }
}
