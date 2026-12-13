<?php

declare(strict_types=1);

namespace Tests\Unit\Shadow\Resolution;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Binding\TableReference;
use SqlSemantics\Binding\TableResolutionKind;
use SqlSemantics\QualifiedName;
use SqlSemantics\Span;
use ZtdQuery\Exception\UnknownSchemaException;
use ZtdQuery\Exception\UnsupportedSqlException;
use ZtdQuery\Platform\MySql\Shadow\Resolution\MutationTableLookup;
use ZtdQuery\Platform\MySql\Shadow\Resolution\RowMutationResolver;
use ZtdQuery\Schema\TableDefinition;
use ZtdQuery\Schema\TableDefinitionRegistry;
use ZtdQuery\Shadow\Mutation\Row\DeleteMutation;
use ZtdQuery\Shadow\Mutation\Row\MultiDeleteMutation;
use ZtdQuery\Shadow\Mutation\Row\MultiTableMutationTarget;
use ZtdQuery\Shadow\Mutation\Row\MultiUpdateMutation;
use ZtdQuery\Shadow\Mutation\Row\UpdateConflictAction;
use ZtdQuery\Shadow\Mutation\Row\UpdateMutation;
use ZtdQuery\Shadow\ShadowStore;
use ZtdQuery\Shadow\ShadowTableState;

#[CoversClass(RowMutationResolver::class)]
#[UsesClass(MutationTableLookup::class)]
final class RowMutationResolverTest extends TestCase
{
    public function testResolveUpdateOfOneTableUpdatesItByItsPrimaryKey(): void
    {
        $registry = new TableDefinitionRegistry();
        $registry->register('Users', new TableDefinition(['id', 'name'], ['id' => 'INT', 'name' => 'TEXT'], ['id'], ['id'], []));
        $store = new ShadowStore();

        $mutation = (new RowMutationResolver($registry, $store))->resolveUpdate([
            new TableReference(new Span(7, 12), new QualifiedName(null, 'users'), 'u', TableResolutionKind::Declared, writeTarget: true),
            new TableReference(new Span(20, 25), new QualifiedName(null, 'users'), 'u', TableResolutionKind::Declared, writeTarget: true),
        ], 'UPDATE users u SET name = 1');

        self::assertEquals(new UpdateMutation('Users', ['id'], $registry->get('Users'), 'UPDATE users u SET name = 1', true), $mutation);
        self::assertSame(ShadowTableState::Initialized, $store->state('Users'));
    }

    public function testResolveUpdateWithIgnoreLeavesARowThatWouldRepeatAKey(): void
    {
        $registry = new TableDefinitionRegistry();
        $registry->register('users', new TableDefinition(['id'], ['id' => 'INT'], ['id'], ['id'], []));

        $mutation = (new RowMutationResolver($registry, new ShadowStore()))->resolveUpdate([
            new TableReference(new Span(14, 19), new QualifiedName(null, 'users'), null, TableResolutionKind::Declared, writeTarget: true),
        ], 'UPDATE IGNORE users SET id = 1', true);

        self::assertEquals(new UpdateMutation('users', ['id'], $registry->get('users'), 'UPDATE IGNORE users SET id = 1', true, UpdateConflictAction::IgnoreDuplicates), $mutation);
    }

    public function testResolveUpdateOfSeveralTablesIsAMultiTableUpdate(): void
    {
        $registry = new TableDefinitionRegistry();
        $registry->register('users', new TableDefinition(['id', 'name'], ['id' => 'INT', 'name' => 'TEXT'], ['id'], ['id'], []));
        $registry->register('orders', new TableDefinition(['id', 'user_id'], ['id' => 'INT', 'user_id' => 'INT'], ['id'], ['id'], []));

        $mutation = (new RowMutationResolver($registry, new ShadowStore()))->resolveUpdate([
            new TableReference(new Span(7, 12), new QualifiedName(null, 'users'), null, TableResolutionKind::Declared, writeTarget: true),
            new TableReference(new Span(14, 20), new QualifiedName(null, 'orders'), 'o', TableResolutionKind::Declared, writeTarget: true),
        ], 'UPDATE users, orders o SET users.name = o.id');

        self::assertEquals(new MultiUpdateMutation([
            new MultiTableMutationTarget('users', ['id', 'name'], ['id'], $registry->get('users')),
            new MultiTableMutationTarget('orders', ['id', 'user_id'], ['id'], $registry->get('orders')),
        ], 'UPDATE users, orders o SET users.name = o.id'), $mutation);
    }

    public function testResolveUpdateRejectsATableTheSessionDoesNotKnow(): void
    {
        $resolver = new RowMutationResolver(new TableDefinitionRegistry(), new ShadowStore());

        self::expectException(UnknownSchemaException::class);

        $resolver->resolveUpdate([
            new TableReference(new Span(7, 14), new QualifiedName(null, 'missing'), null, TableResolutionKind::Missing, writeTarget: true),
        ], 'UPDATE missing SET id = 1');
    }

    public function testResolveDeleteOfOneTableDeletesByItsPrimaryKey(): void
    {
        $registry = new TableDefinitionRegistry();
        $registry->register('users', new TableDefinition(['id', 'name'], ['id' => 'INT', 'name' => 'TEXT'], ['id'], ['id'], []));

        $mutation = (new RowMutationResolver($registry, new ShadowStore()))->resolveDelete([
            new TableReference(new Span(12, 17), new QualifiedName(null, 'users'), null, TableResolutionKind::Declared, writeTarget: true),
        ], 'DELETE FROM users');

        self::assertEquals(new DeleteMutation('users', ['id']), $mutation);
    }

    public function testResolveDeleteOfAShadowTableWithoutADefinitionHasNoKey(): void
    {
        $store = new ShadowStore();
        $store->set('logs', [['message' => 'a']]);

        $mutation = (new RowMutationResolver(new TableDefinitionRegistry(), $store))->resolveDelete([
            new TableReference(new Span(12, 16), new QualifiedName(null, 'LOGS'), null, TableResolutionKind::Declared, writeTarget: true),
        ], 'DELETE FROM LOGS');

        self::assertEquals(new DeleteMutation('logs', []), $mutation);
    }

    public function testResolveDeleteOfSeveralTablesIsAMultiTableDelete(): void
    {
        $registry = new TableDefinitionRegistry();
        $registry->register('users', new TableDefinition(['id'], ['id' => 'INT'], ['id'], ['id'], []));
        $store = new ShadowStore();
        $store->set('logs', [['user_id' => 1, 'message' => 'a']]);

        $mutation = (new RowMutationResolver($registry, $store))->resolveDelete([
            new TableReference(new Span(7, 8), new QualifiedName(null, 'users'), 'u', TableResolutionKind::Declared, writeTarget: true),
            new TableReference(new Span(10, 11), new QualifiedName(null, 'logs'), 'l', TableResolutionKind::Declared, writeTarget: true),
        ], 'DELETE u, l FROM users u JOIN logs l ON l.user_id = u.id');

        self::assertEquals(new MultiDeleteMutation([
            new MultiTableMutationTarget('users', ['id'], ['id'], $registry->get('users')),
            new MultiTableMutationTarget('logs', ['user_id', 'message'], []),
        ]), $mutation);
    }

    public function testResolveDeleteRejectsADroppedTable(): void
    {
        $registry = new TableDefinitionRegistry();
        $registry->register('users', new TableDefinition(['id'], ['id' => 'INT'], ['id'], ['id'], []));
        $registry->markRemoved('users');

        self::expectException(UnsupportedSqlException::class);
        self::expectExceptionMessage('Table was removed from the virtual schema');

        (new RowMutationResolver($registry, new ShadowStore()))->resolveDelete([
            new TableReference(new Span(12, 17), new QualifiedName(null, 'users'), null, TableResolutionKind::Declared, writeTarget: true),
        ], 'DELETE FROM users');
    }

    public function testDistinctKeepsTheFirstReferenceToEachAliasOrTable(): void
    {
        $first = new TableReference(new Span(0, 1), new QualifiedName(null, 'users'), 'u', TableResolutionKind::Declared);
        $second = new TableReference(new Span(2, 3), new QualifiedName(null, 'users'), 'u', TableResolutionKind::Declared);
        $third = new TableReference(new Span(4, 9), new QualifiedName(null, 'users'), null, TableResolutionKind::Declared);
        $fourth = new TableReference(new Span(10, 15), new QualifiedName(null, 'users'), null, TableResolutionKind::Declared);

        self::assertSame([$first, $third], RowMutationResolver::distinct([$first, $second, $third, $fourth]));
        self::assertSame([], RowMutationResolver::distinct([]));
    }

    public function testMultiTableTargetsReadTheColumnsOfAShadowTableWithoutADefinitionFromItsRows(): void
    {
        $registry = new TableDefinitionRegistry();
        $registry->register('users', new TableDefinition(['id', 'name'], ['id' => 'INT', 'name' => 'TEXT'], ['id'], ['id'], []));
        $store = new ShadowStore();
        $store->set('tags', []);

        self::assertEquals([
            new MultiTableMutationTarget('users', ['id', 'name'], ['id'], $registry->get('users')),
            new MultiTableMutationTarget('tags', [], []),
        ], (new RowMutationResolver($registry, $store))->multiTableTargets([
            new TableReference(new Span(7, 12), new QualifiedName(null, 'users'), null, TableResolutionKind::Declared),
            new TableReference(new Span(14, 18), new QualifiedName(null, 'tags'), null, TableResolutionKind::Declared),
        ], 'DELETE users, tags FROM users JOIN tags'));
    }

    public function testMultiTableTargetsRejectAnUnknownTable(): void
    {
        $resolver = new RowMutationResolver(new TableDefinitionRegistry(), new ShadowStore());

        self::expectException(UnknownSchemaException::class);

        $resolver->multiTableTargets([
            new TableReference(new Span(7, 14), new QualifiedName(null, 'missing'), null, TableResolutionKind::Missing),
        ], 'DELETE missing FROM missing');
    }

    public function testTargetReturnsTheHeldNameAndInitializesItsShadow(): void
    {
        $registry = new TableDefinitionRegistry();
        $registry->register('Users', new TableDefinition(['id'], ['id' => 'INT'], ['id'], ['id'], []));
        $store = new ShadowStore();

        self::assertSame('Users', (new RowMutationResolver($registry, $store))->target(
            new TableReference(new Span(7, 12), new QualifiedName(null, 'users'), null, TableResolutionKind::Declared),
            'UPDATE users SET id = 1',
        ));
        self::assertSame(['Users' => []], $store->getAll());
    }

    public function testTargetRejectsATableTheSessionDoesNotHold(): void
    {
        $store = new ShadowStore();
        $resolver = new RowMutationResolver(new TableDefinitionRegistry(), $store);

        self::expectException(UnknownSchemaException::class);

        $resolver->target(
            new TableReference(new Span(7, 14), new QualifiedName(null, 'missing'), null, TableResolutionKind::Missing),
            'UPDATE missing SET id = 1',
        );
    }
}
