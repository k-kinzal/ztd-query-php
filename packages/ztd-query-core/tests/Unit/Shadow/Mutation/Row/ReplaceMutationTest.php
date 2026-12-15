<?php

declare(strict_types=1);

namespace Tests\Unit\Shadow\Mutation\Row;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Tests\Fake\FakeRowChecks;
use Tests\Fake\FakeRowCounting;
use ZtdQuery\Exception\Constraint\CheckViolationException;
use ZtdQuery\Exception\NotNullViolationException;
use ZtdQuery\Schema\Key\CandidateKeyConflict;
use ZtdQuery\Schema\Key\CandidateKeySet;
use ZtdQuery\Schema\TableDefinition;
use ZtdQuery\Shadow\Mutation\Row\ReplaceMutation;
use ZtdQuery\Shadow\ShadowStore;
use ZtdQuery\Shadow\Write\NotNullRequirement;
use ZtdQuery\Shadow\Write\ProposedRow;
use ZtdQuery\Shadow\Write\ValueSource;
use ZtdQuery\Shadow\Write\WritePolicy;

#[UsesClass(ShadowStore::class)]
#[UsesClass(CandidateKeyConflict::class)]
#[UsesClass(CandidateKeySet::class)]
#[UsesClass(TableDefinition::class)]
#[CoversClass(ReplaceMutation::class)]
#[UsesClass(NotNullRequirement::class)]
#[UsesClass(ProposedRow::class)]
#[UsesClass(WritePolicy::class)]
#[UsesClass(\ZtdQuery\Schema\Key\CandidateKeyMatch::class)]
#[UsesClass(\ZtdQuery\Schema\RowSet::class)]
#[UsesClass(CheckViolationException::class)]
#[UsesClass(NotNullViolationException::class)]
#[UsesClass(\ZtdQuery\Shadow\Mutation\RowConstraints::class)]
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

    public function testApplyRefusesANullTheStatementWritesBeforeItReplacesAnything(): void
    {
        $store = new ShadowStore();
        $store->set('users', [['id' => 1, 'name' => 'Alice', 'score' => 9]]);
        $definition = new TableDefinition(['id', 'name', 'score'], [], ['id'], ['id', 'name', 'score'], []);
        $mutation = new ReplaceMutation('users', ['id'], $definition->candidateKeys(), $definition, 'REPLACE INTO users (id, name) VALUES (1, NULL)', ['score']);

        try {
            $mutation->apply($store, [['id' => 1, 'name' => null, 'score' => null]]);
            self::fail('The row with a NULL in a NOT NULL column was written.');
        } catch (NotNullViolationException $refusal) {
            self::assertSame(['name', false], [$refusal->getColumnName(), $refusal->isOmitted()]);
        }

        self::assertSame([['id' => 1, 'name' => 'Alice', 'score' => 9]], $store->get('users'));
    }

    public function testApplyRefusesANullInAColumnTheStatementLeavesOutAsOmitted(): void
    {
        $store = new ShadowStore();
        $definition = new TableDefinition(['id', 'name', 'score'], [], ['id'], ['id', 'name', 'score'], []);
        $mutation = new ReplaceMutation('users', ['id'], $definition->candidateKeys(), $definition, 'REPLACE INTO users (id, score) VALUES (1, 5), (2, 6)', ['name']);

        try {
            $mutation->apply($store, [['id' => 1, 'name' => 'a', 'score' => 5], ['id' => 2, 'name' => null, 'score' => 6]]);
            self::fail('The row with a NULL in a NOT NULL column was written.');
        } catch (NotNullViolationException $refusal) {
            self::assertSame(['name', true], [$refusal->getColumnName(), $refusal->isOmitted()]);
        }

        self::assertSame([], $store->get('users'));
    }

    public function testApplyRefusesANullInANotNullColumnBeforeARowThatBreaksACheck(): void
    {
        $store = new ShadowStore();
        $definition = new TableDefinition(['id', 'a'], [], ['id'], ['id', 'a'], []);
        $mutation = new ReplaceMutation('t', ['id'], $definition->candidateKeys(), $definition, 'REPLACE INTO t VALUES (1, NULL)');
        $mutation->checkRowsWith(new FakeRowChecks([['id' => 1, 'a' => null]]));

        $this->expectException(NotNullViolationException::class);

        $mutation->apply($store, [['id' => 1, 'a' => null]]);
    }

    public function testApplyWithoutATableDefinitionTakesANull(): void
    {
        $store = new ShadowStore();
        $mutation = new ReplaceMutation('users', ['id']);

        $mutation->apply($store, [['id' => 1, 'name' => null]]);

        self::assertSame([['id' => 1, 'name' => null]], $store->get('users'));
    }

    public function testApplyLetsALaterRowReplaceAnEarlierRowOfTheSameStatement(): void
    {
        $store = new ShadowStore();
        $store->set('t', [['id' => 1, 'v' => 'a']]);

        (new ReplaceMutation('t', ['id']))->apply($store, [['id' => 1, 'v' => 'b'], ['id' => 1, 'v' => 'c']]);

        self::assertSame([['id' => 1, 'v' => 'c']], $store->get('t'));
    }

    public function testApplyProposalsRefusesARowThatLeavesANotNullColumnNullBeforeDeletingAnything(): void
    {
        $store = new ShadowStore();
        $store->set('t', [['id' => 1, 'name' => 'a']]);
        $mutation = new ReplaceMutation('t', ['id'], tableDefinition: new TableDefinition(['id', 'name'], [], ['id'], ['name'], []), sql: 'REPLACE');

        $this->expectException(NotNullViolationException::class);

        $mutation->applyProposals($store, [new ProposedRow(['id' => 1, 'name' => null], ['name' => ValueSource::Omitted])]);
    }

    public function testApplyProposalsWritesEachRowOverTheRowsItCollidesWith(): void
    {
        $store = new ShadowStore();
        $store->set('t', [['id' => 1, 'u' => 1], ['id' => 2, 'u' => 2]]);
        $mutation = new ReplaceMutation('t', ['id'], CandidateKeySet::fromSchema(['id'], ['u' => ['u']]));

        $mutation->applyProposals($store, [new ProposedRow(['id' => 1, 'u' => 2])]);

        self::assertSame([['id' => 1, 'u' => 2]], $store->get('t'));
    }

    public function testAffectedRowsIsWhatThePolicyCountsWithTheRowsHeldWhenEachRowIsWritten(): void
    {
        $store = new ShadowStore();
        $store->set('t', [['id' => 1]]);
        $mutation = new ReplaceMutation('t', ['id'], policy: new WritePolicy([], new FakeRowCounting()));

        $mutation->apply($store, [['id' => 2], ['id' => 3]]);

        self::assertSame(101 + 102, $mutation->affectedRows());
    }

    public function testAffectedRowsIsNullWhenThePolicyDoesNotCount(): void
    {
        $mutation = new ReplaceMutation('t', ['id']);

        $mutation->apply(new ShadowStore(), [['id' => 1]]);

        self::assertNull($mutation->affectedRows());
    }
}
