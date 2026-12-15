<?php

declare(strict_types=1);

namespace Tests\Unit\Shadow\Write;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use ZtdQuery\Shadow\Mutation\Row\InsertMutation;
use ZtdQuery\Shadow\Mutation\Row\ReplaceMutation;
use ZtdQuery\Shadow\Mutation\UpsertMutation;
use ZtdQuery\Shadow\ShadowStore;
use ZtdQuery\Shadow\Write\ProposalMutation;
use ZtdQuery\Shadow\Write\ProposedRow;

#[CoversNothing]
final class ProposalMutationTest extends TestCase
{
    public function testApplyProposalsWritesTheValuesOfTheRowsEachMutationAdmits(): void
    {
        $mutations = [new InsertMutation('a'), new ReplaceMutation('b', ['id']), new UpsertMutation('c', ['id'])];
        $store = new ShadowStore();

        array_map(static fn (ProposalMutation $mutation) => $mutation->applyProposals($store, [new ProposedRow(['id' => 1])]), $mutations);

        self::assertSame([[['id' => 1]], [['id' => 1]], [['id' => 1]]], [$store->get('a'), $store->get('b'), $store->get('c')]);
    }

    public function testAffectedRowsIsNullWithoutAPolicyThatCounts(): void
    {
        $mutations = [new InsertMutation('a'), new ReplaceMutation('b', ['id']), new UpsertMutation('c', ['id'])];
        $store = new ShadowStore();

        $counts = array_map(static function (ProposalMutation $mutation) use ($store): ?int {
            $mutation->applyProposals($store, [new ProposedRow(['id' => 1])]);

            return $mutation->affectedRows();
        }, $mutations);

        self::assertSame([null, null, null], $counts);
    }
}
