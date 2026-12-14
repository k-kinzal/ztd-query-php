<?php

declare(strict_types=1);

namespace Tests\Unit\Shadow\Mutation\Table;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use ZtdQuery\Exception\SchemaNotFoundException;
use ZtdQuery\Schema\TableDefinition;
use ZtdQuery\Schema\TableDefinitionRegistry;
use ZtdQuery\Shadow\Mutation\Table\DropTableMutation;
use ZtdQuery\Shadow\ShadowStore;

#[UsesClass(SchemaNotFoundException::class)]
#[UsesClass(TableDefinition::class)]
#[UsesClass(TableDefinitionRegistry::class)]
#[UsesClass(ShadowStore::class)]
#[CoversClass(DropTableMutation::class)]
#[UsesClass(\ZtdQuery\Schema\RowSet::class)]
final class DropTableMutationTest extends TestCase
{
    public function testApplyUnregistersTableFromSchema(): void
    {
        $registry = new TableDefinitionRegistry();
        $definition = new TableDefinition(
            ['id'],
            ['id' => 'INT'],
            ['id'],
            ['id'],
            [],
        );
        $registry->register('users', $definition);
        $store = new ShadowStore();
        $store->set('users', [['id' => 1]]);

        $mutation = new DropTableMutation('users', $registry, 'fixture statement');
        $mutation->apply($store, []);

        self::assertNull($registry->get('users'));
        self::assertTrue($registry->isRemoved('users'));
        self::assertSame(['users' => $definition], $registry->getAllRemoved());
    }

    public function testApplyClearsDataFromShadowStore(): void
    {
        $registry = new TableDefinitionRegistry();
        $definition = new TableDefinition(
            ['id'],
            ['id' => 'INT'],
            ['id'],
            ['id'],
            [],
        );
        $registry->register('users', $definition);
        $store = new ShadowStore();
        $store->set('users', [['id' => 1], ['id' => 2]]);

        $mutation = new DropTableMutation('users', $registry, 'fixture statement');
        $mutation->apply($store, []);

        self::assertSame([], $store->get('users'));
    }

    public function testTableNameReturnsTableName(): void
    {
        $registry = new TableDefinitionRegistry();
        $mutation = new DropTableMutation('users', $registry, 'fixture statement');

        self::assertSame('users', $mutation->tableName());
    }

    public function testApplyThrowsExceptionWhenTableDoesNotExist(): void
    {
        $registry = new TableDefinitionRegistry();
        $store = new ShadowStore();

        $mutation = new DropTableMutation('users', $registry, 'fixture statement');

        try {
            $mutation->apply($store, []);
            self::fail('Expected an unknown virtual table to fail.');
        } catch (SchemaNotFoundException $exception) {
            self::assertSame("Table 'users' does not exist.", $exception->getMessage());
            self::assertSame('fixture statement', $exception->getSql());
        }
    }

    public function testApplyWithIfExistsSkipsWhenTableDoesNotExist(): void
    {
        $registry = new TableDefinitionRegistry();
        $store = new ShadowStore();

        $mutation = new DropTableMutation('users', $registry, 'fixture statement', true);

        $mutation->apply($store, []);

        self::assertNull($registry->get('users'));
    }

    public function testApplyWithIfExistsDropsExistingTable(): void
    {
        $registry = new TableDefinitionRegistry();
        $definition = new TableDefinition(
            ['id'],
            ['id' => 'INT'],
            ['id'],
            ['id'],
            [],
        );
        $registry->register('users', $definition);
        $store = new ShadowStore();
        $store->set('users', [['id' => 1]]);

        $mutation = new DropTableMutation('users', $registry, 'fixture statement', true);
        $mutation->apply($store, []);

        self::assertNull($registry->get('users'));
        self::assertSame([], $store->get('users'));
    }

    public function testApplyOfATemporaryDropRefusesATableThatIsNotTemporaryAndKeepsIt(): void
    {
        $registry = new TableDefinitionRegistry();
        $definition = new TableDefinition(['id'], ['id' => 'INT'], ['id'], ['id'], []);
        $registry->register('users', $definition);
        $store = new ShadowStore();
        $store->set('users', [['id' => 1]]);

        $this->expectExceptionObject(new SchemaNotFoundException('fixture statement', 'users'));

        try {
            (new DropTableMutation('users', $registry, 'fixture statement', false, true))->apply($store, []);
        } finally {
            self::assertSame([$definition, [['id' => 1]]], [$registry->get('users'), $store->get('users')]);
        }
    }

    public function testApplyOfATemporaryDropWithIfExistsKeepsATableThatIsNotTemporary(): void
    {
        $registry = new TableDefinitionRegistry();
        $definition = new TableDefinition(['id'], ['id' => 'INT'], ['id'], ['id'], []);
        $registry->register('users', $definition);
        $store = new ShadowStore();
        $store->set('users', [['id' => 1]]);

        (new DropTableMutation('users', $registry, 'fixture statement', true, true))->apply($store, []);

        self::assertSame([$definition, [['id' => 1]]], [$registry->get('users'), $store->get('users')]);
    }

    public function testApplyOfATemporaryDropDropsATemporaryTable(): void
    {
        $registry = new TableDefinitionRegistry();
        $registry->register('scratch', new TableDefinition(['id'], ['id' => 'INT'], ['id'], ['id'], []), true);
        $store = new ShadowStore();
        $store->set('scratch', [['id' => 1]]);

        (new DropTableMutation('scratch', $registry, 'fixture statement', false, true))->apply($store, []);

        self::assertSame([false, []], [$registry->has('scratch'), $store->get('scratch')]);
    }

    public function testApplyOfADropDropsATemporaryTable(): void
    {
        $registry = new TableDefinitionRegistry();
        $registry->register('scratch', new TableDefinition(['id'], ['id' => 'INT'], ['id'], ['id'], []), true);

        (new DropTableMutation('scratch', $registry, 'fixture statement'))->apply(new ShadowStore(), []);

        self::assertFalse($registry->has('scratch'));
    }

    public function testApplyOfADropDropsATemporaryTableAndPutsBackTheTableItHid(): void
    {
        $registry = new TableDefinitionRegistry();
        $users = new TableDefinition(['id'], ['id' => 'INT'], ['id'], ['id'], []);
        $registry->register('users', $users);
        $store = new ShadowStore();
        $store->set('users', [['id' => 1]]);
        $registry->register('users', new TableDefinition(['v'], ['v' => 'INT'], [], [], []), true);
        $store->hide('users');
        $store->set('users', [['v' => 9]]);

        (new DropTableMutation('users', $registry, 'fixture statement'))->apply($store, []);

        self::assertSame([$users, false, [['id' => 1]]], [$registry->get('users'), $registry->isTemporary('users'), $store->get('users')]);
    }

    public function testApplyOfATemporaryDropPutsBackTheTableTheTemporaryTableHid(): void
    {
        $registry = new TableDefinitionRegistry();
        $users = new TableDefinition(['id'], ['id' => 'INT'], ['id'], ['id'], []);
        $registry->register('users', $users);
        $registry->register('users', new TableDefinition(['v'], ['v' => 'INT'], [], [], []), true);
        $store = new ShadowStore();

        (new DropTableMutation('users', $registry, 'fixture statement', false, true))->apply($store, []);

        self::assertSame([$users, false], [$registry->get('users'), $registry->isRemoved('users')]);
    }
}
