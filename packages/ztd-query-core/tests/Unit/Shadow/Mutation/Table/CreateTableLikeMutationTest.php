<?php

declare(strict_types=1);

namespace Tests\Unit\Shadow\Mutation\Table;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use ZtdQuery\Schema\TableDefinition;
use ZtdQuery\Schema\TableDefinitionRegistry;
use ZtdQuery\Shadow\Mutation\Table\CreateTableLikeMutation;
use ZtdQuery\Shadow\ShadowStore;

#[UsesClass(TableDefinition::class)]
#[UsesClass(TableDefinitionRegistry::class)]
#[UsesClass(ShadowStore::class)]
#[UsesClass(\ZtdQuery\Schema\CheckConstraint::class)]
#[CoversClass(CreateTableLikeMutation::class)]
#[UsesClass(\ZtdQuery\Schema\RowSet::class)]
final class CreateTableLikeMutationTest extends TestCase
{
    public function testApplyCopiesSchemaFromSourceTable(): void
    {
        $registry = new TableDefinitionRegistry();
        $sourceDefinition = new TableDefinition(
            ['id', 'name'],
            ['id' => 'INT', 'name' => 'VARCHAR(255)'],
            ['id'],
            ['id'],
            [],
        );
        $registry->register('users', $sourceDefinition);
        $store = new ShadowStore();

        $mutation = new CreateTableLikeMutation('users_backup', 'users', $registry);
        $mutation->apply($store, []);

        $newDefinition = $registry->get('users_backup');
        self::assertNotNull($newDefinition);
        self::assertSame(['id', 'name'], $newDefinition->columns);
    }

    public function testApplyLetsTheDialectDecideWhatTheCopyKeeps(): void
    {
        $registry = new TableDefinitionRegistry();
        $registry->register('users', new TableDefinition(['id'], ['id' => 'INT'], ['id'], ['id'], [], checkConstraints: [new \ZtdQuery\Schema\CheckConstraint('positive', 'id > 0')]));

        (new CreateTableLikeMutation('users_backup', 'users', $registry, false, static fn (TableDefinition $source): TableDefinition => $source->withCheckConstraints([])))->apply(new ShadowStore(), []);

        self::assertSame([], $registry->get('users_backup')?->checkConstraints);
        self::assertCount(1, $registry->get('users')->checkConstraints ?? []);
    }

    public function testApplyEnsuresNewTableInShadowStore(): void
    {
        $registry = new TableDefinitionRegistry();
        $sourceDefinition = new TableDefinition(
            ['id'],
            ['id' => 'INT'],
            ['id'],
            ['id'],
            [],
        );
        $registry->register('users', $sourceDefinition);
        $store = new ShadowStore();

        $mutation = new CreateTableLikeMutation('users_backup', 'users', $registry);
        $mutation->apply($store, []);

        self::assertSame([], $store->get('users_backup'));
    }

    public function testTableNameReturnsNewTableName(): void
    {
        $registry = new TableDefinitionRegistry();
        $mutation = new CreateTableLikeMutation('users_backup', 'users', $registry);

        self::assertSame('users_backup', $mutation->tableName());
    }

    public function testApplyThrowsExceptionWhenTargetTableExists(): void
    {
        $registry = new TableDefinitionRegistry();
        $sourceDefinition = new TableDefinition(
            ['id'],
            ['id' => 'INT'],
            ['id'],
            ['id'],
            [],
        );
        $registry->register('users', $sourceDefinition);

        $backupDefinition = new TableDefinition(
            ['id'],
            ['id' => 'INT'],
            ['id'],
            ['id'],
            [],
        );
        $registry->register('users_backup', $backupDefinition);
        $store = new ShadowStore();

        $mutation = new CreateTableLikeMutation('users_backup', 'users', $registry);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage("Table 'users_backup' already exists.");

        $mutation->apply($store, []);
    }

    public function testApplyWithIfNotExistsSkipsWhenTableExists(): void
    {
        $registry = new TableDefinitionRegistry();
        $sourceDefinition = new TableDefinition(
            ['id', 'name'],
            ['id' => 'INT', 'name' => 'VARCHAR(255)'],
            ['id'],
            ['id'],
            [],
        );
        $registry->register('users', $sourceDefinition);

        $originalDefinition = new TableDefinition(
            ['id'],
            ['id' => 'INT'],
            ['id'],
            ['id'],
            [],
        );
        $registry->register('users_backup', $originalDefinition);
        $store = new ShadowStore();

        $mutation = new CreateTableLikeMutation('users_backup', 'users', $registry, true);
        $mutation->apply($store, []);

        $def = $registry->get('users_backup');
        self::assertNotNull($def);
        self::assertSame(['id'], $def->columns);
    }

    public function testApplyThrowsExceptionWhenSourceTableDoesNotExist(): void
    {
        $registry = new TableDefinitionRegistry();
        $store = new ShadowStore();

        $mutation = new CreateTableLikeMutation('users_backup', 'users', $registry);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage("Source table 'users' does not exist.");

        $mutation->apply($store, []);
    }

    public function testApplyRegistersATemporaryCopyAsTemporary(): void
    {
        $registry = new TableDefinitionRegistry();
        $registry->register('users', new TableDefinition(['id'], ['id' => 'INT'], [], [], []));

        (new CreateTableLikeMutation('scratch', 'users', $registry, false, null, true))->apply(new ShadowStore(), []);

        self::assertTrue($registry->isTemporary('scratch'));
    }

    public function testApplyRegistersACopyOfATemporaryTableAsNotTemporary(): void
    {
        $registry = new TableDefinitionRegistry();
        $registry->register('scratch', new TableDefinition(['id'], ['id' => 'INT'], [], [], []), true);

        (new CreateTableLikeMutation('users_backup', 'scratch', $registry))->apply(new ShadowStore(), []);

        self::assertFalse($registry->isTemporary('users_backup'));
    }

    public function testApplyOfATemporaryCopyHidesTheTableOfItsName(): void
    {
        $registry = new TableDefinitionRegistry();
        $users = new TableDefinition(['id'], ['id' => 'INT'], [], [], []);
        $source = new TableDefinition(['v'], ['v' => 'INT'], [], [], []);
        $registry->register('users', $users);
        $registry->register('source', $source);
        $store = new ShadowStore();
        $store->set('users', [['id' => 1]]);

        (new CreateTableLikeMutation('users', 'source', $registry, false, null, true))->apply($store, []);
        $whileHidden = [$registry->get('users'), $store->get('users')];
        $registry->markRemoved('users');
        $store->reveal('users');

        self::assertSame([$source, []], $whileHidden);
        self::assertSame([$users, [['id' => 1]]], [$registry->get('users'), $store->get('users')]);
    }

    public function testApplyCreatesACopyUnderTheTemporaryTableOfItsName(): void
    {
        $registry = new TableDefinitionRegistry();
        $source = new TableDefinition(['v'], ['v' => 'INT'], [], [], []);
        $registry->register('source', $source);
        $registry->register('t', new TableDefinition(['id'], ['id' => 'INT'], [], [], []), true);
        $store = new ShadowStore();
        $mutation = new CreateTableLikeMutation('t', 'source', $registry);

        $mutation->apply($store, []);
        $registry->markRemoved('t');
        $store->reveal('t');

        self::assertSame([$source, [], true], [$registry->get('t'), $store->get('t'), $store->has('t')]);
    }

    public function testApplyRefusesACopyOfTheNameOfAHiddenTable(): void
    {
        $registry = new TableDefinitionRegistry();
        $registry->register('source', new TableDefinition(['v'], ['v' => 'INT'], [], [], []));
        $registry->register('t', new TableDefinition(['id'], ['id' => 'INT'], [], [], []));
        $registry->register('t', new TableDefinition(['id'], ['id' => 'INT'], [], [], []), true);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage("Table 't' already exists.");

        (new CreateTableLikeMutation('t', 'source', $registry))->apply(new ShadowStore(), []);
    }
}
