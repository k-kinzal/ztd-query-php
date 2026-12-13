<?php

declare(strict_types=1);

namespace Tests\Unit\Shadow\Mutation\Row;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Tests\Fake\FakeRowChecks;
use ZtdQuery\Exception\Constraint\CheckViolationException;
use ZtdQuery\Schema\Key\CandidateKeyConflict;
use ZtdQuery\Schema\Key\CandidateKeySet;
use ZtdQuery\Schema\TableDefinition;
use ZtdQuery\Shadow\Mutation\Row\ReplaceMutation;
use ZtdQuery\Shadow\ShadowStore;

#[UsesClass(ShadowStore::class)]
#[UsesClass(CandidateKeyConflict::class)]
#[UsesClass(CandidateKeySet::class)]
#[UsesClass(TableDefinition::class)]
#[CoversClass(ReplaceMutation::class)]
#[UsesClass(\ZtdQuery\Schema\Key\CandidateKeyMatch::class)]
#[UsesClass(\ZtdQuery\Schema\RowSet::class)]
#[UsesClass(CheckViolationException::class)]
final class ReplaceMutationTest extends TestCase
{
    public function testApplyReplacesExistingRowByPrimaryKey(): void
    {
        $store = new ShadowStore();
        $store->set('users', [
            ['id' => 1, 'name' => 'Alice'],
            ['id' => 2, 'name' => 'Bob'],
        ]);

        $mutation = new ReplaceMutation('users', ['id']);
        $mutation->apply($store, [['id' => 1, 'name' => 'Alice Updated']]);

        $rows = $store->get('users');
        self::assertCount(2, $rows);
        self::assertSame('Bob', $rows[0]['name']);
        self::assertSame('Alice Updated', $rows[1]['name']);
    }

    public function testApplyInsertsNewRowWhenNoDuplicate(): void
    {
        $store = new ShadowStore();
        $store->set('users', [
            ['id' => 1, 'name' => 'Alice'],
        ]);

        $mutation = new ReplaceMutation('users', ['id']);
        $mutation->apply($store, [['id' => 2, 'name' => 'Bob']]);

        $rows = $store->get('users');
        self::assertCount(2, $rows);
        self::assertSame('Alice', $rows[0]['name']);
        self::assertSame('Bob', $rows[1]['name']);
    }

    public function testTableNameReturnsTableName(): void
    {
        $mutation = new ReplaceMutation('users', ['id']);

        self::assertSame('users', $mutation->tableName());
    }

    public function testApplyWithoutCandidateKeysDoesNotReplaceEqualRows(): void
    {
        $store = new ShadowStore();
        $store->set('users', [
            ['id' => 1, 'name' => 'Alice'],
            ['id' => 2, 'name' => 'Bob'],
        ]);

        $mutation = new ReplaceMutation('users');
        $mutation->apply($store, [['id' => 1, 'name' => 'Alice']]);

        $rows = $store->get('users');
        self::assertCount(3, $rows);
    }

    public function testApplyRemovesEveryRowConflictingWithAnyCandidateKey(): void
    {
        $definition = new TableDefinition(
            ['id', 'email', 'name'],
            ['id' => 'INT', 'email' => 'TEXT', 'name' => 'TEXT'],
            ['id'],
            ['id'],
            ['users_email' => ['email']],
        );
        $store = new ShadowStore();
        $store->set('users', [
            ['id' => 1, 'email' => 'alice@example.com', 'name' => 'Alice'],
            ['id' => 2, 'email' => 'bob@example.com', 'name' => 'Bob'],
        ]);

        $mutation = new ReplaceMutation('users', ['id'], $definition->candidateKeys());
        $mutation->apply($store, [['id' => 1, 'email' => 'bob@example.com', 'name' => 'Replacement']]);

        self::assertSame([
            ['id' => 1, 'email' => 'bob@example.com', 'name' => 'Replacement'],
        ], $store->get('users'));
    }

    public function testApplyReplacesMultipleRows(): void
    {
        $store = new ShadowStore();
        $store->set('users', [
            ['id' => 1, 'name' => 'Alice'],
            ['id' => 2, 'name' => 'Bob'],
            ['id' => 3, 'name' => 'Carol'],
        ]);

        $mutation = new ReplaceMutation('users', ['id']);
        $mutation->apply($store, [
            ['id' => 1, 'name' => 'Alice Replaced'],
            ['id' => 3, 'name' => 'Carol Replaced'],
        ]);

        $rows = $store->get('users');
        self::assertCount(3, $rows);
        self::assertSame('Bob', $rows[0]['name']);
        self::assertSame('Alice Replaced', $rows[1]['name']);
        self::assertSame('Carol Replaced', $rows[2]['name']);
    }

    public function testApplyWithCompositePrimaryKey(): void
    {
        $store = new ShadowStore();
        $store->set('order_items', [
            ['order_id' => 1, 'product_id' => 100, 'quantity' => 1],
            ['order_id' => 1, 'product_id' => 200, 'quantity' => 2],
        ]);

        $mutation = new ReplaceMutation('order_items', ['order_id', 'product_id']);
        $mutation->apply($store, [['order_id' => 1, 'product_id' => 100, 'quantity' => 5]]);

        $rows = $store->get('order_items');
        self::assertCount(2, $rows);
        self::assertSame(2, $rows[0]['quantity']);
        self::assertSame(5, $rows[1]['quantity']);
    }

    public function testApplyWithMissingPrimaryKeyDoesNotMatch(): void
    {
        $store = new ShadowStore();
        $store->set('users', [
            ['id' => 1, 'name' => 'Alice'],
        ]);

        $mutation = new ReplaceMutation('users', ['id']);
        $mutation->apply($store, [['name' => 'Bob']]);

        $rows = $store->get('users');
        self::assertCount(2, $rows);
    }

    public function testCheckRowsWithRefusesARowThatBreaksACheckBeforeItReplacesAnything(): void
    {
        $store = new ShadowStore();
        $store->set('t', [['id' => 1, 'a' => 1]]);
        $mutation = new ReplaceMutation('t', ['id']);
        $mutation->checkRowsWith(new FakeRowChecks([['id' => 1, 'a' => -1]]));

        try {
            $mutation->apply($store, [['id' => 2, 'a' => 2], ['id' => 1, 'a' => -1]]);
            self::fail('The row breaking the check was written.');
        } catch (CheckViolationException $refusal) {
            self::assertSame('broken c', $refusal->getMessage());
        }

        self::assertSame([['id' => 1, 'a' => 1]], $store->get('t'));
    }
}
