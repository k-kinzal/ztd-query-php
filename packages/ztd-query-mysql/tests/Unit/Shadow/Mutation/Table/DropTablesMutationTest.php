<?php

declare(strict_types=1);

namespace Tests\Unit\Shadow\Mutation\Table;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use ZtdQuery\Exception\SchemaNotFoundException;
use ZtdQuery\Platform\MySql\Shadow\Mutation\Table\DropTablesMutation;
use ZtdQuery\Schema\TableDefinition;
use ZtdQuery\Schema\TableDefinitionRegistry;
use ZtdQuery\Shadow\Mutation\Table\DropTableMutation;
use ZtdQuery\Shadow\ShadowStore;

#[CoversClass(DropTablesMutation::class)]
final class DropTablesMutationTest extends TestCase
{
    public function testApplyDropsEveryNamedTable(): void
    {
        $registry = new TableDefinitionRegistry();
        $registry->register('users', new TableDefinition(['id'], ['id' => 'INT'], ['id'], ['id'], []));
        $registry->register('orders', new TableDefinition(['id'], ['id' => 'INT'], ['id'], ['id'], []));
        $registry->register('items', new TableDefinition(['id'], ['id' => 'INT'], ['id'], ['id'], []));
        $store = new ShadowStore();
        $store->set('users', [['id' => 1]]);
        $store->set('orders', [['id' => 2]]);
        $store->set('items', [['id' => 3]]);
        $sql = 'DROP TABLE users, orders';

        (new DropTablesMutation([
            new DropTableMutation('users', $registry, $sql),
            new DropTableMutation('orders', $registry, $sql),
        ]))->apply($store, []);

        self::assertSame(['items'], array_keys($registry->getAll()));
        self::assertTrue($registry->isRemoved('users'));
        self::assertTrue($registry->isRemoved('orders'));
        self::assertSame(['items' => [['id' => 3]]], $store->getAll());
    }

    public function testApplySkipsAMissingTableNamedWithIfExists(): void
    {
        $registry = new TableDefinitionRegistry();
        $registry->register('users', new TableDefinition(['id'], ['id' => 'INT'], ['id'], ['id'], []));
        $store = new ShadowStore();
        $store->set('users', [['id' => 1]]);
        $sql = 'DROP TABLE IF EXISTS missing, users';

        (new DropTablesMutation([
            new DropTableMutation('missing', $registry, $sql, true),
            new DropTableMutation('users', $registry, $sql, true),
        ]))->apply($store, []);

        self::assertSame([], $registry->getAll());
        self::assertSame([], $store->getAll());
    }

    public function testApplyStopsAtTheFirstMissingTable(): void
    {
        $registry = new TableDefinitionRegistry();
        $registry->register('users', new TableDefinition(['id'], ['id' => 'INT'], ['id'], ['id'], []));
        $registry->register('orders', new TableDefinition(['id'], ['id' => 'INT'], ['id'], ['id'], []));
        $sql = 'DROP TABLE users, missing, orders';
        $mutation = new DropTablesMutation([
            new DropTableMutation('users', $registry, $sql),
            new DropTableMutation('missing', $registry, $sql),
            new DropTableMutation('orders', $registry, $sql),
        ]);

        self::expectException(SchemaNotFoundException::class);

        $mutation->apply(new ShadowStore(), []);
    }

    public function testTableNameReturnsTheFirstDroppedTable(): void
    {
        $registry = new TableDefinitionRegistry();

        self::assertSame('orders', (new DropTablesMutation([
            new DropTableMutation('orders', $registry, 'DROP TABLE orders, users'),
            new DropTableMutation('users', $registry, 'DROP TABLE orders, users'),
        ]))->tableName());
    }

    public function testTableNameIsEmptyWithoutATable(): void
    {
        self::assertSame('', (new DropTablesMutation([]))->tableName());
    }
}
