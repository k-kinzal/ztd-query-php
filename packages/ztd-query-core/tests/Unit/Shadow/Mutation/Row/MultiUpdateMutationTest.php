<?php

declare(strict_types=1);

namespace Tests\Unit\Shadow\Mutation\Row;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Tests\Fake\FakeRowChecks;
use ZtdQuery\Exception\DuplicateKeyException;
use ZtdQuery\Schema\TableDefinition;
use ZtdQuery\Shadow\Mutation\Row\MultiTableMutationRow;
use ZtdQuery\Shadow\Mutation\Row\MultiTableMutationTarget;
use ZtdQuery\Shadow\Mutation\Row\MultiUpdateMutation;
use ZtdQuery\Shadow\Mutation\Row\UpdateConflictAction;
use ZtdQuery\Shadow\ShadowStore;

#[UsesClass(ShadowStore::class)]
#[UsesClass(MultiTableMutationRow::class)]
#[UsesClass(MultiTableMutationTarget::class)]
#[CoversClass(MultiUpdateMutation::class)]
#[UsesClass(\ZtdQuery\Shadow\Row\RowMatch::class)]
#[UsesClass(\ZtdQuery\Schema\RowSet::class)]
#[UsesClass(\ZtdQuery\Shadow\Mutation\Row\RowUpdates::class)]
#[UsesClass(UpdateConflictAction::class)]
#[UsesClass(TableDefinition::class)]
#[UsesClass(DuplicateKeyException::class)]
#[UsesClass(\ZtdQuery\Shadow\Mutation\RowConstraints::class)]
#[UsesClass(\ZtdQuery\Schema\Key\CandidateKeySet::class)]
#[UsesClass(\ZtdQuery\Schema\Key\CandidateKeyMatch::class)]
#[UsesClass(\ZtdQuery\Schema\Key\CandidateKeyConflict::class)]
#[UsesClass(\ZtdQuery\Exception\Constraint\CheckViolationException::class)]
final class MultiUpdateMutationTest extends TestCase
{
    public function testApplyUpdatesMultipleTables(): void
    {
        $store = new ShadowStore();
        $store->set('users', [
            ['id' => 1, 'name' => 'Alice', 'status' => 'active'],
            ['id' => 2, 'name' => 'Bob', 'status' => 'active'],
        ]);
        $store->set('profiles', [
            ['user_id' => 1, 'verified' => false],
            ['user_id' => 2, 'verified' => false],
        ]);

        $mutation = new MultiUpdateMutation([
            new MultiTableMutationTarget('users', ['id', 'name', 'status'], ['id']),
            new MultiTableMutationTarget('profiles', ['user_id', 'verified'], ['user_id']),
        ]);

        $mutation->apply($store, [
            [
                '__ztd_multi_0_value_0' => 1,
                '__ztd_multi_0_value_1' => 'Alice Updated',
                '__ztd_multi_0_value_2' => 'inactive',
                '__ztd_multi_0_identity_0' => 1,
                '__ztd_multi_1_value_0' => 1,
                '__ztd_multi_1_value_1' => true,
                '__ztd_multi_1_identity_0' => 1,
            ],
        ]);

        self::assertSame('Alice Updated', $store->get('users')[0]['name']);
        self::assertSame('inactive', $store->get('users')[0]['status']);
        self::assertTrue($store->get('profiles')[0]['verified']);
    }

    public function testTableNameReturnsPrimaryTable(): void
    {
        $mutation = new MultiUpdateMutation([
            new MultiTableMutationTarget('users', ['id'], ['id']),
            new MultiTableMutationTarget('profiles', ['user_id'], ['user_id']),
        ]);

        self::assertSame('users', $mutation->tableName());
    }

    public function testTableNamesReturnsAllTableNames(): void
    {
        $mutation = new MultiUpdateMutation([
            new MultiTableMutationTarget('users', ['id'], ['id']),
            new MultiTableMutationTarget('profiles', ['user_id'], ['user_id']),
            new MultiTableMutationTarget('settings', ['user_id'], ['user_id']),
        ]);

        self::assertSame(['users', 'profiles', 'settings'], $mutation->tableNames());
    }

    public function testApplyWithEmptyTablesReturnsEmptyPrimaryTable(): void
    {
        $mutation = new MultiUpdateMutation([]);

        self::assertSame('', $mutation->tableName());
    }

    public function testApplyUpdatesMultipleRows(): void
    {
        $store = new ShadowStore();
        $store->set('users', [
            ['id' => 1, 'name' => 'Alice'],
            ['id' => 2, 'name' => 'Bob'],
            ['id' => 3, 'name' => 'Carol'],
        ]);

        $mutation = new MultiUpdateMutation([
            new MultiTableMutationTarget('users', ['id', 'name'], ['id']),
        ]);

        $mutation->apply($store, [
            [
                '__ztd_multi_0_value_0' => 1,
                '__ztd_multi_0_value_1' => 'Alice Updated',
                '__ztd_multi_0_identity_0' => 1,
            ],
            [
                '__ztd_multi_0_value_0' => 3,
                '__ztd_multi_0_value_1' => 'Carol Updated',
                '__ztd_multi_0_identity_0' => 3,
            ],
        ]);

        self::assertSame('Alice Updated', $store->get('users')[0]['name']);
        self::assertSame('Bob', $store->get('users')[1]['name']);
        self::assertSame('Carol Updated', $store->get('users')[2]['name']);
    }

    public function testApplySkipsRowsWithIncompleteValuesOrIdentity(): void
    {
        $store = new ShadowStore();
        $store->set('users', [['id' => 1, 'name' => 'Alice']]);
        $mutation = new MultiUpdateMutation([
            new MultiTableMutationTarget('users', ['id', 'name'], ['id']),
        ]);

        $mutation->apply($store, [
            [
                '__ztd_multi_0_identity_0' => 1,
            ],
            [
                '__ztd_multi_0_value_0' => 1,
                '__ztd_multi_0_value_1' => 'Incomplete',
            ],
        ]);

        self::assertSame([['id' => 1, 'name' => 'Alice']], $store->get('users'));
    }

    public function testApplyChecksEachTableAgainstWhatItDeclares(): void
    {
        $store = new ShadowStore();
        $store->set('users', [['id' => 1, 'email' => 'a'], ['id' => 2, 'email' => 'b']]);
        $mutation = new MultiUpdateMutation([
            new MultiTableMutationTarget('users', ['id', 'email'], ['id'], new TableDefinition(['id', 'email'], [], ['id'], ['id'], ['email_UNIQUE' => ['email']])),
        ], 'UPDATE users u JOIN orders o SET u.email = \'a\'');

        $this->expectException(DuplicateKeyException::class);
        $this->expectExceptionMessage("Duplicate entry ''a'' for key 'email_UNIQUE' in table 'users'.");

        $mutation->apply($store, [['__ztd_multi_0_value_0' => 2, '__ztd_multi_0_value_1' => 'a', '__ztd_multi_0_identity_0' => 2]]);
    }

    public function testApplyWithIgnoreDuplicatesLeavesARowThatRepeatsAKeyAsItWas(): void
    {
        $store = new ShadowStore();
        $store->set('users', [['id' => 1, 'email' => 'a'], ['id' => 2, 'email' => 'b']]);
        $mutation = new MultiUpdateMutation([
            new MultiTableMutationTarget('users', ['id', 'email'], ['id'], new TableDefinition(['id', 'email'], [], ['id'], ['id'], ['email_UNIQUE' => ['email']])),
        ], 'UPDATE IGNORE users u JOIN orders o SET u.email = \'a\'', UpdateConflictAction::IgnoreDuplicates);

        $mutation->apply($store, [['__ztd_multi_0_value_0' => 2, '__ztd_multi_0_value_1' => 'a', '__ztd_multi_0_identity_0' => 2]]);

        self::assertSame([['id' => 1, 'email' => 'a'], ['id' => 2, 'email' => 'b']], $store->get('users'));
    }

    public function testCheckRowsWithAsksAboutTheRowsOfEveryTable(): void
    {
        $store = new ShadowStore();
        $store->set('users', [['id' => 1, 'name' => 'Alice']]);
        $store->set('profiles', [['user_id' => 1, 'verified' => false]]);
        $mutation = new MultiUpdateMutation([
            new MultiTableMutationTarget('users', ['id', 'name'], ['id'], new TableDefinition(['id', 'name'], [], ['id'], [], [])),
            new MultiTableMutationTarget('profiles', ['user_id', 'verified'], ['user_id'], new TableDefinition(['user_id', 'verified'], [], ['user_id'], [], [])),
        ], 'SQL');
        $mutation->checkRowsWith(new FakeRowChecks([['user_id' => 1, 'verified' => true]]));

        $this->expectExceptionMessage('broken c');

        $mutation->apply($store, [[
            '__ztd_multi_0_value_0' => 1,
            '__ztd_multi_0_value_1' => 'Bob',
            '__ztd_multi_0_identity_0' => 1,
            '__ztd_multi_1_value_0' => 1,
            '__ztd_multi_1_value_1' => true,
            '__ztd_multi_1_identity_0' => 1,
        ]]);
    }
}
