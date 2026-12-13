<?php

declare(strict_types=1);

namespace Tests\Unit\Shadow\Mutation\Row;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Tests\Fake\FakeRowChecks;
use ZtdQuery\Exception\Constraint\CheckViolationException;
use ZtdQuery\Exception\DuplicateKeyException;
use ZtdQuery\Exception\NotNullViolationException;
use ZtdQuery\Schema\TableDefinition;
use ZtdQuery\Shadow\Mutation\MutationRowIdentity;
use ZtdQuery\Shadow\Mutation\Row\UpdateConflictAction;
use ZtdQuery\Shadow\Mutation\Row\UpdateMutation;
use ZtdQuery\Shadow\ShadowStore;

#[UsesClass(DuplicateKeyException::class)]
#[UsesClass(NotNullViolationException::class)]
#[UsesClass(TableDefinition::class)]
#[UsesClass(ShadowStore::class)]
#[UsesClass(MutationRowIdentity::class)]
#[CoversClass(UpdateMutation::class)]
#[UsesClass(\ZtdQuery\Shadow\Mutation\RowConstraints::class)]
#[UsesClass(\ZtdQuery\Shadow\Row\RowMatch::class)]
#[UsesClass(\ZtdQuery\Schema\RowSet::class)]
#[UsesClass(\ZtdQuery\Shadow\Mutation\Row\RowUpdates::class)]
#[UsesClass(UpdateConflictAction::class)]
#[UsesClass(\ZtdQuery\Schema\Key\CandidateKeySet::class)]
#[UsesClass(\ZtdQuery\Schema\Key\CandidateKeyMatch::class)]
#[UsesClass(\ZtdQuery\Schema\Key\CandidateKeyConflict::class)]
#[UsesClass(CheckViolationException::class)]
final class UpdateMutationTest extends TestCase
{
    public function testTableNameApplyReplacesRowsByPrimaryKey(): void
    {
        $store = new ShadowStore();
        $store->set('users', [
            ['id' => 1, 'name' => 'Alice'],
            ['id' => 2, 'name' => 'Bob'],
        ]);

        $mutation = new UpdateMutation('users', ['id']);
        $mutation->apply($store, [
            ['id' => 2, 'name' => 'Bobby'],
        ]);

        self::assertSame([
            ['id' => 1, 'name' => 'Alice'],
            ['id' => 2, 'name' => 'Bobby'],
        ], $store->get('users'));
        self::assertSame('users', $mutation->tableName());
    }

    public function testValidateNotNullThrowsException(): void
    {
        $tableDefinition = new TableDefinition(
            ['id', 'name'],
            ['id' => 'INT', 'name' => 'VARCHAR(255)'],
            ['id'],
            ['id', 'name'],
            [],
        );

        $store = new ShadowStore();
        $store->set('users', [['id' => 1, 'name' => 'Alice']]);

        $mutation = new UpdateMutation(
            'users',
            ['id'],
            $tableDefinition,
            'UPDATE users SET name = NULL WHERE id = 1',
            true
        );

        $this->expectException(NotNullViolationException::class);
        $this->expectExceptionMessage("Column 'name' in table 'users' cannot be NULL");

        $mutation->apply($store, [['id' => 1, 'name' => null]]);
    }

    public function testValidateUniqueThrowsException(): void
    {
        $tableDefinition = new TableDefinition(
            ['id', 'email'],
            ['id' => 'INT', 'email' => 'VARCHAR(255)'],
            ['id'],
            ['id'],
            ['email_UNIQUE' => ['email']],
        );

        $store = new ShadowStore();
        $store->set('users', [
            ['id' => 1, 'email' => 'alice@example.com'],
            ['id' => 2, 'email' => 'bob@example.com'],
        ]);

        $mutation = new UpdateMutation(
            'users',
            ['id'],
            $tableDefinition,
            'UPDATE users SET email = "alice@example.com" WHERE id = 2',
            true
        );

        $this->expectException(DuplicateKeyException::class);
        $this->expectExceptionMessageMatches("/Duplicate entry.*alice@example.com.*for key 'email_UNIQUE'/");

        $mutation->apply($store, [['id' => 2, 'email' => 'alice@example.com']]);
    }

    public function testValidationDisabledByDefaultAllowsNullInNotNullColumn(): void
    {
        $tableDefinition = new TableDefinition(
            ['id', 'name'],
            ['id' => 'INT', 'name' => 'VARCHAR(255)'],
            ['id'],
            ['id', 'name'],
            [],
        );

        $store = new ShadowStore();
        $store->set('users', [['id' => 1, 'name' => 'Alice']]);

        $mutation = new UpdateMutation('users', ['id'], $tableDefinition);
        $mutation->apply($store, [['id' => 1, 'name' => null]]);

        self::assertNull($store->get('users')[0]['name']);
    }

    public function testUpdateSameRowUniqueDoesNotThrow(): void
    {
        $tableDefinition = new TableDefinition(
            ['id', 'email'],
            ['id' => 'INT', 'email' => 'VARCHAR(255)'],
            ['id'],
            ['id'],
            ['email_UNIQUE' => ['email']],
        );

        $store = new ShadowStore();
        $store->set('users', [
            ['id' => 1, 'email' => 'alice@example.com'],
        ]);

        $mutation = new UpdateMutation(
            'users',
            ['id'],
            $tableDefinition,
            'UPDATE users SET email = "alice@example.com" WHERE id = 1',
            true
        );

        $mutation->apply($store, [['id' => 1, 'email' => 'alice@example.com']]);

        self::assertSame('alice@example.com', $store->get('users')[0]['email']);
    }
    public function testApplyWritesTheNewRowOverTheRowTheOldKeyPointsAt(): void
    {
        $store = new ShadowStore();
        $store->set('users', [['id' => 1, 'name' => 'a'], ['id' => 2, 'name' => 'b']]);

        (new UpdateMutation('users', ['id']))->apply($store, [['id' => 3, '__ztd_original_id' => 1]]);

        self::assertSame([['id' => 3], ['id' => 2, 'name' => 'b']], $store->get('users'));
    }

    public function testApplyLeavesATableTheOldKeyPointsAtNothingInAlone(): void
    {
        $store = new ShadowStore();
        $store->set('users', [['id' => 1]]);

        (new UpdateMutation('users', ['id']))->apply($store, [['id' => 9, '__ztd_original_id' => 8]]);

        self::assertSame([['id' => 1]], $store->get('users'));
    }

    public function testValidateRefusesARowMovedOntoTheKeyOfAnotherRow(): void
    {
        $store = new ShadowStore();
        $store->set('users', [['id' => 1, 'name' => 'a'], ['id' => 2, 'name' => 'b']]);
        $mutation = new UpdateMutation('users', ['id'], new TableDefinition(['id', 'name'], [], ['id'], ['id'], []), 'UPDATE users SET id = 1 WHERE id = 2', true);

        $this->expectException(DuplicateKeyException::class);
        $this->expectExceptionMessage("Duplicate entry '1' for key 'PRIMARY' in table 'users'.");

        $mutation->apply($store, [['id' => 1, 'name' => 'b', '__ztd_original_id' => 2]]);
    }

    public function testWrittenRowsLeavesOutTheRowsTheStatementLeftAsTheyWere(): void
    {
        $store = new ShadowStore();
        $store->set('users', [['id' => 1, 'name' => 'a'], ['id' => 2, 'name' => 'b']]);
        $mutation = new UpdateMutation('users', ['id'], new TableDefinition(['id', 'name'], [], ['id'], ['id'], []), 'UPDATE IGNORE users SET id = 2', true, UpdateConflictAction::IgnoreDuplicates);
        $rows = [['id' => 2, 'name' => 'a', '__ztd_original_id' => 1], ['id' => 2, 'name' => 'b', '__ztd_original_id' => 2]];

        self::assertSame($rows, $mutation->writtenRows($rows));

        $mutation->apply($store, $rows);

        self::assertSame([1 => ['id' => 2, 'name' => 'b', '__ztd_original_id' => 2]], $mutation->writtenRows($rows));
        self::assertSame([['id' => 1, 'name' => 'a'], ['id' => 2, 'name' => 'b']], $store->get('users'));
    }

    public function testCheckRowsWithRefusesTheFirstUpdatedRowThatBreaksACheckBeforeALaterRowRepeatsAKey(): void
    {
        $store = new ShadowStore();
        $store->set('t', [['id' => 1, 'a' => 1], ['id' => 2, 'a' => 1]]);
        $mutation = new UpdateMutation('t', ['id'], new TableDefinition(['id', 'a'], [], ['id'], [], []), 'SQL', true);
        $checks = new FakeRowChecks([['id' => 1, 'a' => -1]]);
        $mutation->checkRowsWith($checks);

        try {
            $mutation->apply($store, [['id' => 1, 'a' => -1], ['id' => 1, 'a' => 1, '__ztd_identity_id' => 2]]);
            self::fail('The row breaking the check was written.');
        } catch (CheckViolationException $refusal) {
            self::assertSame('broken c', $refusal->getMessage());
        }

        self::assertSame([['id' => 1, 'a' => 1], ['id' => 2, 'a' => 1]], $store->get('t'));
    }

    public function testCheckRowsWithAsksAboutTheRowsOfATableWithoutAKey(): void
    {
        $store = new ShadowStore();
        $store->set('t', [['a' => 1]]);
        $mutation = new UpdateMutation('t', [], new TableDefinition(['a'], [], [], [], []), 'SQL', true);
        $mutation->checkRowsWith(new FakeRowChecks([['a' => -1]]));

        $this->expectExceptionMessage('broken c');

        $mutation->apply($store, [['a' => -1]]);
    }
}
