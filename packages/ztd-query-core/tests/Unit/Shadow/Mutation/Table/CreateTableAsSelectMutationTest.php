<?php

declare(strict_types=1);

namespace Tests\Unit\Shadow\Mutation\Table;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use ZtdQuery\Connection\ResultColumn;
use ZtdQuery\Connection\ResultSet;
use ZtdQuery\Schema\ColumnDeclaration;
use ZtdQuery\Schema\ColumnTypeFamily;
use ZtdQuery\Schema\TableDefinition;
use ZtdQuery\Schema\TableDefinitionRegistry;
use ZtdQuery\Shadow\Mutation\Table\CreateTableAsSelectMutation;
use ZtdQuery\Shadow\ShadowStore;

#[UsesClass(ColumnDeclaration::class)]
#[UsesClass(ResultColumn::class)]
#[UsesClass(ResultSet::class)]
#[UsesClass(TableDefinition::class)]
#[UsesClass(TableDefinitionRegistry::class)]
#[UsesClass(ShadowStore::class)]
#[CoversClass(CreateTableAsSelectMutation::class)]
#[UsesClass(\ZtdQuery\Schema\RowSet::class)]
final class CreateTableAsSelectMutationTest extends TestCase
{
    public function testApplyRegistersTableWithColumnsFromSelect(): void
    {
        $registry = new TableDefinitionRegistry();
        $store = new ShadowStore();

        $mutation = new CreateTableAsSelectMutation(
            'users_copy',
            ['id', 'name'],
            $registry,
            new ColumnDeclaration(ColumnTypeFamily::TEXT, 'fixture_text'),
        );
        $mutation->apply($store, [['id' => 1, 'name' => 'Alice']]);

        $definition = $registry->get('users_copy');
        self::assertNotNull($definition);
        self::assertContains('id', $definition->columns);
        self::assertContains('name', $definition->columns);
    }

    public function testApplyStoresRowsFromSelectResult(): void
    {
        $registry = new TableDefinitionRegistry();
        $store = new ShadowStore();

        $mutation = new CreateTableAsSelectMutation(
            'users_copy',
            ['id', 'name'],
            $registry,
            new ColumnDeclaration(ColumnTypeFamily::TEXT, 'fixture_text'),
        );
        $rows = [
            ['id' => 1, 'name' => 'Alice'],
            ['id' => 2, 'name' => 'Bob'],
        ];
        $mutation->apply($store, $rows);

        self::assertSame($rows, $store->get('users_copy'));
    }

    public function testTableNameReturnsNewTableName(): void
    {
        $registry = new TableDefinitionRegistry();

        $mutation = new CreateTableAsSelectMutation(
            'users_copy',
            ['id'],
            $registry,
            new ColumnDeclaration(ColumnTypeFamily::TEXT, 'fixture_text'),
        );

        self::assertSame('users_copy', $mutation->tableName());
    }

    public function testApplyThrowsExceptionWhenTableExists(): void
    {
        $registry = new TableDefinitionRegistry();
        $existingDefinition = new TableDefinition(
            ['id'],
            ['id' => 'INT'],
            [],
            [],
            [],
        );
        $registry->register('users_copy', $existingDefinition);
        $store = new ShadowStore();

        $mutation = new CreateTableAsSelectMutation(
            'users_copy',
            ['id'],
            $registry,
            new ColumnDeclaration(ColumnTypeFamily::TEXT, 'fixture_text'),
        );

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage("Table 'users_copy' already exists.");

        $mutation->apply($store, [['id' => 1]]);
    }

    public function testApplyWithIfNotExistsSkipsWhenTableExists(): void
    {
        $registry = new TableDefinitionRegistry();
        $originalDefinition = new TableDefinition(
            ['id'],
            ['id' => 'INT'],
            [],
            [],
            [],
        );
        $registry->register('users_copy', $originalDefinition);
        $store = new ShadowStore();

        $mutation = new CreateTableAsSelectMutation(
            'users_copy',
            ['id', 'name'],
            $registry,
            new ColumnDeclaration(ColumnTypeFamily::TEXT, 'fixture_text'),
            true
        );
        $mutation->apply($store, [['id' => 1, 'name' => 'Alice']]);

        $def = $registry->get('users_copy');
        self::assertNotNull($def);
        self::assertSame(['id'], $def->columns);
    }

    public function testApplyInfersColumnsFromResultRowsForSelectStar(): void
    {
        $registry = new TableDefinitionRegistry();
        $store = new ShadowStore();

        $mutation = new CreateTableAsSelectMutation(
            'users_copy',
            [],
            $registry,
            new ColumnDeclaration(ColumnTypeFamily::TEXT, 'fixture_text'),
        );
        $mutation->apply($store, [['id' => 1, 'name' => 'Alice', 'email' => 'alice@example.com']]);

        $definition = $registry->get('users_copy');
        self::assertNotNull($definition);
        self::assertContains('id', $definition->columns);
        self::assertContains('name', $definition->columns);
        self::assertContains('email', $definition->columns);
    }

    public function testApplyResultSetCreatesEmptyTableFromMetadata(): void
    {
        $registry = new TableDefinitionRegistry();
        $store = new ShadowStore();

        $mutation = new CreateTableAsSelectMutation(
            'users_copy',
            [],
            $registry,
            new ColumnDeclaration(ColumnTypeFamily::TEXT, 'fixture_text'),
        );

        $result = new ResultSet([], [
            new ResultColumn('id', new ColumnDeclaration(ColumnTypeFamily::INTEGER, 'int4')),
            new ResultColumn('name', new ColumnDeclaration(ColumnTypeFamily::TEXT, 'text')),
        ]);

        $mutation->applyResultSet($store, $result);

        $definition = $registry->get('users_copy');
        self::assertNotNull($definition);
        self::assertSame(['id', 'name'], $definition->columns);
        self::assertSame(ColumnTypeFamily::INTEGER, $definition->typedColumns['id']->family);
        self::assertSame(ColumnTypeFamily::TEXT, $definition->typedColumns['name']->family);
        self::assertSame([], $store->get('users_copy'));
    }

    public function testApplyResultSetUsesMetadataTypesInsteadOfTextFallback(): void
    {
        $registry = new TableDefinitionRegistry();
        $store = new ShadowStore();
        $mutation = new CreateTableAsSelectMutation(
            'users_copy',
            ['id'],
            $registry,
            new ColumnDeclaration(ColumnTypeFamily::TEXT, 'fixture_text'),
        );
        $result = new ResultSet(
            [['id' => 1]],
            [new ResultColumn('id', new ColumnDeclaration(ColumnTypeFamily::INTEGER, 'int4'))],
        );

        $mutation->applyResultSet($store, $result);

        $definition = $registry->get('users_copy');
        self::assertNotNull($definition);
        self::assertSame('int4', $definition->columnTypes['id']);
        self::assertSame(ColumnTypeFamily::INTEGER, $definition->typedColumns['id']->family);
    }

    public function testApplyResultSetKeepsExplicitColumnNamesWithMetadataTypes(): void
    {
        $registry = new TableDefinitionRegistry();
        $store = new ShadowStore();
        $mutation = new CreateTableAsSelectMutation(
            'users_copy',
            ['display_id'],
            $registry,
            new ColumnDeclaration(ColumnTypeFamily::TEXT, 'fixture_text'),
        );
        $result = new ResultSet(
            [['source_id' => 1]],
            [new ResultColumn('source_id', new ColumnDeclaration(ColumnTypeFamily::INTEGER, 'int4'))],
        );

        $mutation->applyResultSet($store, $result);

        $definition = $registry->get('users_copy');
        self::assertNotNull($definition);
        self::assertSame(['display_id'], $definition->columns);
        self::assertSame(ColumnTypeFamily::INTEGER, $definition->typedColumns['display_id']->family);
    }

    public function testApplyKeepsParsedProjectionNamesWhenMetadataIsUnavailable(): void
    {
        $registry = new TableDefinitionRegistry();
        $store = new ShadowStore();
        $mutation = new CreateTableAsSelectMutation(
            'users_copy',
            ['display_name'],
            $registry,
            new ColumnDeclaration(ColumnTypeFamily::TEXT, 'fixture_text'),
        );

        $mutation->apply($store, [['source_name' => 'Alice']]);

        $definition = $registry->get('users_copy');
        self::assertNotNull($definition);
        self::assertSame(['display_name'], $definition->columns);
        self::assertSame('fixture_text', $definition->columnTypes['display_name']);
    }

    public function testApplyRegistersATemporaryTableAsTemporary(): void
    {
        $registry = new TableDefinitionRegistry();

        (new CreateTableAsSelectMutation('scratch', ['id'], $registry, new ColumnDeclaration(ColumnTypeFamily::TEXT, 'fixture_text'), false, true))->apply(new ShadowStore(), [['id' => 1]]);

        self::assertTrue($registry->isTemporary('scratch'));
    }

    public function testApplyRegistersATableAsNotTemporary(): void
    {
        $registry = new TableDefinitionRegistry();

        (new CreateTableAsSelectMutation('users_copy', ['id'], $registry, new ColumnDeclaration(ColumnTypeFamily::TEXT, 'fixture_text')))->apply(new ShadowStore(), [['id' => 1]]);

        self::assertFalse($registry->isTemporary('users_copy'));
    }

    public function testApplyOfATemporaryTableHidesTheTableOfItsName(): void
    {
        $registry = new TableDefinitionRegistry();
        $users = new TableDefinition(['id'], ['id' => 'INT'], [], [], []);
        $registry->register('users', $users);
        $store = new ShadowStore();
        $store->set('users', [['id' => 1], ['id' => 2]]);

        (new CreateTableAsSelectMutation('users', ['id'], $registry, new ColumnDeclaration(ColumnTypeFamily::TEXT, 'fixture_text'), false, true))->apply($store, [['id' => 1]]);
        $whileHidden = [$registry->isTemporary('users'), $store->get('users')];
        $registry->markRemoved('users');
        $store->reveal('users');

        self::assertSame([true, [['id' => 1]]], $whileHidden);
        self::assertSame([$users, [['id' => 1], ['id' => 2]]], [$registry->get('users'), $store->get('users')]);
    }

    public function testApplyCreatesATableUnderTheTemporaryTableOfItsName(): void
    {
        $registry = new TableDefinitionRegistry();
        $registry->register('t', new TableDefinition(['v'], ['v' => 'INT'], [], [], []), true);
        $store = new ShadowStore();
        $store->hide('t');

        (new CreateTableAsSelectMutation('t', ['id'], $registry, new ColumnDeclaration(ColumnTypeFamily::TEXT, 'fixture_text')))->apply($store, [['id' => 1]]);
        $whileHidden = [$registry->get('t')?->columns, $store->get('t')];
        $registry->markRemoved('t');
        $store->reveal('t');

        self::assertSame([['v'], []], $whileHidden);
        self::assertSame([['id'], [['id' => 1]]], [$registry->get('t')?->columns, $store->get('t')]);
    }

    public function testApplyRefusesTheNameOfAHiddenTable(): void
    {
        $registry = new TableDefinitionRegistry();
        $registry->register('t', new TableDefinition(['id'], ['id' => 'INT'], [], [], []));
        $registry->register('t', new TableDefinition(['v'], ['v' => 'INT'], [], [], []), true);

        $this->expectException(RuntimeException::class);

        (new CreateTableAsSelectMutation('t', ['id'], $registry, new ColumnDeclaration(ColumnTypeFamily::TEXT, 'fixture_text')))->apply(new ShadowStore(), [['id' => 1]]);
    }
}
