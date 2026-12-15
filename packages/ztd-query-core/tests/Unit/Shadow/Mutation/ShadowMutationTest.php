<?php

declare(strict_types=1);

namespace Tests\Unit\Shadow\Mutation;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use Tests\Contract\MutationContractTest;
use ZtdQuery\Schema\Key\CandidateKeySet;
use ZtdQuery\Shadow\Mutation\MutationRowIdentity;
use ZtdQuery\Shadow\Mutation\Row\DeleteMutation;
use ZtdQuery\Shadow\Mutation\Row\InsertMutation;
use ZtdQuery\Shadow\Mutation\Row\UpdateMutation;
use ZtdQuery\Shadow\Mutation\Table\TruncateMutation;
use ZtdQuery\Shadow\ShadowStore;

#[CoversClass(InsertMutation::class)]
#[CoversClass(DeleteMutation::class)]
#[CoversClass(UpdateMutation::class)]
#[CoversClass(TruncateMutation::class)]
#[UsesClass(ShadowStore::class)]
#[UsesClass(MutationRowIdentity::class)]
#[UsesClass(CandidateKeySet::class)]
#[UsesClass(\ZtdQuery\Shadow\Mutation\ConflictSearch::class)]
#[UsesClass(\ZtdQuery\Shadow\Mutation\RowConstraints::class)]
#[UsesClass(\ZtdQuery\Shadow\Row\RowMatch::class)]
#[UsesClass(\ZtdQuery\Schema\RowSet::class)]
#[UsesClass(\ZtdQuery\Shadow\Write\ProposedRow::class)]
#[UsesClass(\ZtdQuery\Shadow\Write\WritePolicy::class)]
final class ShadowMutationTest extends MutationContractTest
{
    public function initialRows(): array
    {
        return [
            ['id' => 1, 'name' => 'Alice', 'email' => 'alice@example.com'],
            ['id' => 2, 'name' => 'Bob', 'email' => 'bob@example.com'],
            ['id' => 3, 'name' => 'Charlie', 'email' => 'charlie@example.com'],
        ];
    }

    public function insertRows(): array
    {
        return [
            ['id' => 4, 'name' => 'Diana', 'email' => 'diana@example.com'],
            ['id' => 5, 'name' => 'Eve', 'email' => 'eve@example.com'],
        ];
    }

    public function deleteRows(): array
    {
        return [
            ['id' => 1, 'name' => 'Alice', 'email' => 'alice@example.com'],
        ];
    }

    public function updateRows(): array
    {
        return [
            ['id' => 2, 'name' => 'Bobby', 'email' => 'bobby@example.com'],
        ];
    }

    public function primaryKeys(): array
    {
        return ['id'];
    }
    public function testApplyWritesWhatTheStatementDidIntoTheShadow(): void
    {
        $store = new ShadowStore();
        $store->set('users', $this->initialRows());

        (new InsertMutation('users'))->apply($store, $this->insertRows());

        self::assertCount(count($this->initialRows()) + count($this->insertRows()), $store->get('users'));
    }

    public function testTableNameAnswersTheTableTheStatementWrites(): void
    {
        self::assertSame('users', (new InsertMutation('users'))->tableName());
    }

}
