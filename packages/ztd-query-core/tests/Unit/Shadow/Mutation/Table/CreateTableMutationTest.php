<?php

declare(strict_types=1);

namespace Tests\Unit\Shadow\Mutation\Table;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use ZtdQuery\Exception\TableAlreadyExistsException;
use ZtdQuery\Schema\TableDefinition;
use ZtdQuery\Schema\TableDefinitionRegistry;
use ZtdQuery\Shadow\Mutation\Table\CreateTableMutation;
use ZtdQuery\Shadow\ShadowStore;

#[UsesClass(TableAlreadyExistsException::class)]
#[UsesClass(TableDefinition::class)]
#[UsesClass(TableDefinitionRegistry::class)]
#[UsesClass(ShadowStore::class)]
#[CoversClass(CreateTableMutation::class)]
#[UsesClass(\ZtdQuery\Schema\RowSet::class)]
final class CreateTableMutationTest extends TestCase
{
    public function testApplyRegistersTableInSchema(): void
    {
        $registry = new TableDefinitionRegistry();
        $store = new ShadowStore();

        $definition = new TableDefinition(
            ['id', 'name'],
            ['id' => 'INT', 'name' => 'VARCHAR(255)'],
            ['id'],
            ['id'],
            [],
        );
        $mutation = new CreateTableMutation('users', $definition, $registry, 'fixture statement');
        $mutation->apply($store, []);

        self::assertNotNull($registry->get('users'));
        self::assertSame(['id', 'name'], $registry->get('users')->columns);
    }

    public function testApplyEnsuresTableInShadowStore(): void
    {
        $registry = new TableDefinitionRegistry();
        $store = new ShadowStore();

        $definition = new TableDefinition(
            ['id'],
            ['id' => 'INT'],
            ['id'],
            ['id'],
            [],
        );
        $mutation = new CreateTableMutation('users', $definition, $registry, 'fixture statement');
        $mutation->apply($store, []);

        self::assertSame([], $store->get('users'));
    }

    public function testApplyClearsRowsWrittenBeforeTheTableWasDeclared(): void
    {
        $registry = new TableDefinitionRegistry();
        $store = new ShadowStore();
        $store->insert('users', [['id' => 3]]);

        $definition = new TableDefinition(['id'], ['id' => 'INT'], ['id'], ['id'], []);
        (new CreateTableMutation('users', $definition, $registry, 'fixture statement'))->apply($store, []);

        self::assertSame([], $store->get('users'));
    }

    public function testApplyKeepsFixtureRowsSetUpForTheTable(): void
    {
        $registry = new TableDefinitionRegistry();
        $store = new ShadowStore();
        $store->set('users', [['id' => 3]]);

        $definition = new TableDefinition(['id'], ['id' => 'INT'], ['id'], ['id'], []);
        (new CreateTableMutation('users', $definition, $registry, 'fixture statement'))->apply($store, []);

        self::assertSame([['id' => 3]], $store->get('users'));
    }

    public function testTableNameReturnsTableName(): void
    {
        $registry = new TableDefinitionRegistry();
        $definition = new TableDefinition(
            ['id'],
            ['id' => 'INT'],
            ['id'],
            ['id'],
            [],
        );
        $mutation = new CreateTableMutation('users', $definition, $registry, 'fixture statement');

        self::assertSame('users', $mutation->tableName());
    }

    public function testApplyThrowsExceptionWhenTableExists(): void
    {
        $registry = new TableDefinitionRegistry();
        $existingDefinition = new TableDefinition(
            ['id'],
            ['id' => 'INT'],
            ['id'],
            ['id'],
            [],
        );
        $registry->register('users', $existingDefinition);
        $store = new ShadowStore();

        $newDefinition = new TableDefinition(
            ['id', 'name'],
            ['id' => 'INT', 'name' => 'VARCHAR(255)'],
            ['id'],
            ['id'],
            [],
        );
        $mutation = new CreateTableMutation('users', $newDefinition, $registry, 'fixture statement');

        try {
            $mutation->apply($store, []);
            self::fail('Expected duplicate virtual table creation to fail.');
        } catch (TableAlreadyExistsException $exception) {
            self::assertSame("Table 'users' already exists.", $exception->getMessage());
            self::assertSame('fixture statement', $exception->getSql());
        }
    }

    public function testApplyWithIfNotExistsSkipsWhenTableExists(): void
    {
        $registry = new TableDefinitionRegistry();
        $originalDefinition = new TableDefinition(
            ['id'],
            ['id' => 'INT'],
            ['id'],
            ['id'],
            [],
        );
        $registry->register('users', $originalDefinition);
        $store = new ShadowStore();

        $newDefinition = new TableDefinition(
            ['id', 'name'],
            ['id' => 'INT', 'name' => 'VARCHAR(255)'],
            ['id'],
            ['id'],
            [],
        );
        $mutation = new CreateTableMutation('users', $newDefinition, $registry, 'fixture statement', true);
        $mutation->apply($store, []);

        $def = $registry->get('users');
        self::assertNotNull($def);
        self::assertSame(['id'], $def->columns);
    }

    public function testApplyWithIfNotExistsCreatesWhenTableDoesNotExist(): void
    {
        $registry = new TableDefinitionRegistry();
        $store = new ShadowStore();

        $definition = new TableDefinition(
            ['id'],
            ['id' => 'INT'],
            ['id'],
            ['id'],
            [],
        );
        $mutation = new CreateTableMutation('users', $definition, $registry, 'fixture statement', true);
        $mutation->apply($store, []);

        self::assertNotNull($registry->get('users'));
        self::assertSame(['id'], $registry->get('users')->columns);
    }

    public function testApplyRegistersATemporaryTableAsTemporary(): void
    {
        $registry = new TableDefinitionRegistry();

        (new CreateTableMutation('scratch', new TableDefinition(['id'], ['id' => 'INT'], [], [], []), $registry, 'fixture statement', false, true))->apply(new ShadowStore(), []);

        self::assertTrue($registry->isTemporary('scratch'));
    }

    public function testApplyRegistersATableAsNotTemporary(): void
    {
        $registry = new TableDefinitionRegistry();

        (new CreateTableMutation('users', new TableDefinition(['id'], ['id' => 'INT'], [], [], []), $registry, 'fixture statement'))->apply(new ShadowStore(), []);

        self::assertFalse($registry->isTemporary('users'));
    }

    public function testApplyOfATemporaryTableHidesTheTableOfItsName(): void
    {
        $registry = new TableDefinitionRegistry();
        $users = new TableDefinition(['id'], ['id' => 'INT'], ['id'], ['id'], []);
        $registry->register('users', $users);
        $store = new ShadowStore();
        $store->set('users', [['id' => 1]]);
        $temporary = new TableDefinition(['v'], ['v' => 'INT'], [], [], []);

        (new CreateTableMutation('users', $temporary, $registry, 'fixture statement', false, true))->apply($store, []);
        $whileHidden = [$registry->get('users'), $store->get('users'), $store->hidden('users')];
        $registry->markRemoved('users');
        $store->reveal('users');

        self::assertSame([$temporary, [], [['id' => 1]]], $whileHidden);
        self::assertSame([$users, [['id' => 1]]], [$registry->get('users'), $store->get('users')]);
    }

    public function testApplyOfATemporaryTableRefusesTheNameOfATemporaryTable(): void
    {
        $registry = new TableDefinitionRegistry();
        $registry->register('scratch', new TableDefinition(['id'], ['id' => 'INT'], [], [], []), true);

        $this->expectException(TableAlreadyExistsException::class);

        (new CreateTableMutation('scratch', new TableDefinition(['v'], ['v' => 'INT'], [], [], []), $registry, 'fixture statement', false, true))->apply(new ShadowStore(), []);
    }

    public function testApplyCreatesATableUnderTheTemporaryTableOfItsName(): void
    {
        $registry = new TableDefinitionRegistry();
        $temporary = new TableDefinition(['id'], ['id' => 'INT'], [], [], []);
        $registry->register('t', $temporary, true);
        $store = new ShadowStore();
        $store->hide('t');
        $store->set('t', [['id' => 7]]);
        $created = new TableDefinition(['id', 'v'], ['id' => 'INT', 'v' => 'INT'], [], [], []);

        (new CreateTableMutation('t', $created, $registry, 'fixture statement'))->apply($store, []);
        $whileHidden = [$registry->get('t'), $store->get('t'), $store->hidden('t')];
        $registry->markRemoved('t');
        $store->reveal('t');

        self::assertSame([$temporary, [['id' => 7]], []], $whileHidden);
        self::assertSame([$created, false], [$registry->get('t'), $registry->isTemporary('t')]);
    }

    public function testApplyRefusesATableTheTemporaryTableOfItsNameHides(): void
    {
        $registry = new TableDefinitionRegistry();
        $registry->register('users', new TableDefinition(['id'], ['id' => 'INT'], [], [], []));
        $registry->register('users', new TableDefinition(['v'], ['v' => 'INT'], [], [], []), true);

        $this->expectException(TableAlreadyExistsException::class);

        (new CreateTableMutation('users', new TableDefinition(['id'], ['id' => 'INT'], [], [], []), $registry, 'fixture statement'))->apply(new ShadowStore(), []);
    }
}
