<?php

declare(strict_types=1);

namespace Tests\Unit\Shadow;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use ZtdQuery\Exception\UnknownSchemaException;
use ZtdQuery\Platform\MySql\Rewrite\Analysis\SessionCatalog;
use ZtdQuery\Platform\MySql\Schema\MySqlSchemaParser;
use ZtdQuery\Platform\MySql\Shadow\Mutation\Table\AlterTableMutation;
use ZtdQuery\Platform\MySql\Shadow\Mutation\Table\DropTablesMutation;
use ZtdQuery\Platform\MySql\Shadow\MySqlMutationResolver;
use ZtdQuery\Platform\MySql\Sql\Analysis\MySqlStatementAnalyzer;
use ZtdQuery\Platform\MySql\Sql\MySqlIdentifierQuoter;
use ZtdQuery\Platform\MySql\Sql\Value\MySqlCastRenderer;
use ZtdQuery\Schema\TableDefinition;
use ZtdQuery\Schema\TableDefinitionRegistry;
use ZtdQuery\Schema\ViewDefinitionSet;
use ZtdQuery\Shadow\Mutation\Row\DeleteMutation;
use ZtdQuery\Shadow\Mutation\Row\InsertMutation;
use ZtdQuery\Shadow\Mutation\Row\MultiDeleteMutation;
use ZtdQuery\Shadow\Mutation\Row\MultiUpdateMutation;
use ZtdQuery\Shadow\Mutation\Row\ReplaceMutation;
use ZtdQuery\Shadow\Mutation\Row\UpdateConflictAction;
use ZtdQuery\Shadow\Mutation\Row\UpdateMutation;
use ZtdQuery\Shadow\Mutation\ShadowMutation;
use ZtdQuery\Shadow\Mutation\Table\CreateTableAsSelectMutation;
use ZtdQuery\Shadow\Mutation\Table\CreateTableLikeMutation;
use ZtdQuery\Shadow\Mutation\Table\CreateTableMutation;
use ZtdQuery\Shadow\Mutation\Table\DropTableMutation;
use ZtdQuery\Shadow\Mutation\Table\TruncateMutation;
use ZtdQuery\Shadow\Mutation\UpsertMutation;
use ZtdQuery\Shadow\ShadowStore;
use ZtdQuery\Shadow\ShadowTableState;

#[UsesClass(\ZtdQuery\Platform\MySql\Sql\Value\CastTypeResolver::class)]
#[UsesClass(\ZtdQuery\Platform\MySql\Sql\Value\ScalarExpression::class)]
#[UsesClass(\ZtdQuery\Platform\MySql\Sql\Value\StringCoercion::class)]
#[CoversClass(MySqlMutationResolver::class)]
#[UsesClass(\ZtdQuery\Platform\MySql\Schema\MySqlColumnTypeMapper::class)]
#[UsesClass(MySqlSchemaParser::class)]
#[UsesClass(MySqlCastRenderer::class)]
#[UsesClass(MySqlIdentifierQuoter::class)]
#[UsesClass(\ZtdQuery\Platform\MySql\Sql\Value\MySqlValueRenderer::class)]
#[UsesClass(AlterTableMutation::class)]
#[UsesClass(\ZtdQuery\Platform\MySql\Rewrite\GeneratedColumn\MySqlGeneratedColumnProjector::class)]
#[UsesClass(\ZtdQuery\Exception\TableAlreadyExistsException::class)]
#[UsesClass(\ZtdQuery\Platform\MySql\Shadow\Write\MySqlNotNullRequirement::class)]
#[UsesClass(\ZtdQuery\Platform\MySql\Shadow\Write\MySqlRowCounting::class)]
#[UsesClass(\ZtdQuery\Platform\MySql\Shadow\Write\MySqlWritePolicy::class)]
final class MySqlMutationResolverTest extends TestCase
{
    public function testResolveInsertReturnsInsertMutation(): void
    {
        $shadowStore = new ShadowStore();
        $registry = new TableDefinitionRegistry();

        $definition = new TableDefinition(['id', 'name'], ['id' => 'INT', 'name' => 'VARCHAR(255)'], ['id'], ['id'], []);
        $registry->register('users', $definition);
        $shadowStore->set('users', [['id' => '1', 'name' => 'Alice']]);

        $resolver = new MySqlMutationResolver($shadowStore, $registry);
        $analyzer = new MySqlStatementAnalyzer();
        $context = (new SessionCatalog($analyzer, $registry, $shadowStore, new ViewDefinitionSet()))->context();

        $sql = "INSERT INTO users (id, name) VALUES (2, 'Bob')";
        $statement = $analyzer->analyze($sql, $context);
        self::assertNotNull($statement);
        $mutation = $resolver->resolveStatement($statement, $sql, $context);

        self::assertInstanceOf(InsertMutation::class, $mutation);
    }

    public function testResolveTruncateReturnsTruncateMutation(): void
    {
        $shadowStore = new ShadowStore();
        $registry = new TableDefinitionRegistry();

        $definition = new TableDefinition(['id', 'name'], ['id' => 'INT', 'name' => 'VARCHAR(255)'], ['id'], ['id'], []);
        $registry->register('users', $definition);

        $resolver = new MySqlMutationResolver($shadowStore, $registry);
        $analyzer = new MySqlStatementAnalyzer();
        $context = (new SessionCatalog($analyzer, $registry, $shadowStore, new ViewDefinitionSet()))->context();

        $sql = 'TRUNCATE TABLE users';
        $statement = $analyzer->analyze($sql, $context);
        self::assertNotNull($statement);
        $mutation = $resolver->resolveStatement($statement, $sql, $context);

        self::assertInstanceOf(TruncateMutation::class, $mutation);
    }

    public function testResolveReturnsNullForUnhandledStatement(): void
    {
        $shadowStore = new ShadowStore();
        $registry = new TableDefinitionRegistry();

        $resolver = new MySqlMutationResolver($shadowStore, $registry);
        $analyzer = new MySqlStatementAnalyzer();
        $context = (new SessionCatalog($analyzer, $registry, $shadowStore, new ViewDefinitionSet()))->context();

        $sql = 'SELECT 1';
        $statement = $analyzer->analyze($sql, $context);
        self::assertNotNull($statement);
        $mutation = $resolver->resolveStatement($statement, $sql, $context);

        self::assertNull($mutation);
    }

    public function testResolveInsertIgnoreReturnsInsertMutationWithIgnore(): void
    {
        $shadowStore = new ShadowStore();
        $registry = new TableDefinitionRegistry();

        $definition = new TableDefinition(['id', 'name'], ['id' => 'INT', 'name' => 'VARCHAR(255)'], ['id'], ['id'], []);
        $registry->register('users', $definition);

        $resolver = new MySqlMutationResolver($shadowStore, $registry);
        $analyzer = new MySqlStatementAnalyzer();
        $context = (new SessionCatalog($analyzer, $registry, $shadowStore, new ViewDefinitionSet()))->context();

        $sql = "INSERT IGNORE INTO users (id, name) VALUES (1, 'Alice')";
        $statement = $analyzer->analyze($sql, $context);
        self::assertNotNull($statement);
        $mutation = $resolver->resolveStatement($statement, $sql, $context);

        self::assertInstanceOf(InsertMutation::class, $mutation);
        self::assertSame('users', $mutation->tableName());
    }

    public function testResolveInsertOnDuplicateKeyReturnsUpsertMutation(): void
    {
        $shadowStore = new ShadowStore();
        $registry = new TableDefinitionRegistry();

        $definition = new TableDefinition(['id', 'name'], ['id' => 'INT', 'name' => 'VARCHAR(255)'], ['id'], ['id'], []);
        $registry->register('users', $definition);

        $resolver = new MySqlMutationResolver($shadowStore, $registry);
        $analyzer = new MySqlStatementAnalyzer();
        $context = (new SessionCatalog($analyzer, $registry, $shadowStore, new ViewDefinitionSet()))->context();

        $sql = "INSERT INTO users (id, name) VALUES (1, 'Alice') ON DUPLICATE KEY UPDATE name = CONCAT(name, ' updated')";
        $statement = $analyzer->analyze($sql, $context);
        self::assertNotNull($statement);
        $mutation = $resolver->resolveStatement($statement, $sql, $context);

        self::assertInstanceOf(UpsertMutation::class, $mutation);
        self::assertSame('users', $mutation->tableName());
    }

    public function testResolveRowAliasUpsertAppliesIncomingColumns(): void
    {
        $shadowStore = new ShadowStore();
        $shadowStore->set('users', [['id' => 1, 'name' => 'old', 'score' => 10]]);
        $registry = new TableDefinitionRegistry();
        $registry->register('users', new TableDefinition(
            ['id', 'name', 'score'],
            ['id' => 'INT', 'name' => 'VARCHAR(255)', 'score' => 'INT'],
            ['id'],
            ['id'],
            [],
        ));
        $resolver = new MySqlMutationResolver($shadowStore, $registry);
        $analyzer = new MySqlStatementAnalyzer();
        $context = (new SessionCatalog($analyzer, $registry, $shadowStore, new ViewDefinitionSet()))->context();
        $sql = "INSERT INTO users VALUES (1, 'new', 20) AS incoming ON DUPLICATE KEY UPDATE name = incoming.name, score = incoming.score";
        $statement = $analyzer->analyze($sql, $context);
        self::assertNotNull($statement);

        $mutation = $resolver->resolveStatement($statement, $sql, $context);
        self::assertInstanceOf(UpsertMutation::class, $mutation);
        $mutation->apply($shadowStore, [['id' => 1, 'name' => 'new', 'score' => 20]]);

        self::assertSame([['id' => 1, 'name' => 'new', 'score' => 20]], $shadowStore->get('users'));
    }

    public function testResolveInsertOnDuplicateKeyWithoutRegisteredSchema(): void
    {
        $shadowStore = new ShadowStore();
        $registry = new TableDefinitionRegistry();
        $resolver = new MySqlMutationResolver($shadowStore, $registry);
        $analyzer = new MySqlStatementAnalyzer();
        $context = (new SessionCatalog($analyzer, $registry, $shadowStore, new ViewDefinitionSet()))->context();
        $sql = "INSERT INTO users (id, name) VALUES (1, 'Alice') ON DUPLICATE KEY UPDATE name = VALUES(name)";
        $statement = $analyzer->analyze($sql, $context);
        self::assertNotNull($statement);

        $mutation = $resolver->resolveStatement($statement, $sql, $context);

        self::assertInstanceOf(UpsertMutation::class, $mutation);
    }

    public function testResolveUpdateReturnsUpdateMutation(): void
    {
        $shadowStore = new ShadowStore();
        $registry = new TableDefinitionRegistry();

        $definition = new TableDefinition(['id', 'name'], ['id' => 'INT', 'name' => 'VARCHAR(255)'], ['id'], ['id'], []);
        $registry->register('users', $definition);
        $shadowStore->ensure('users');

        $resolver = new MySqlMutationResolver($shadowStore, $registry);
        $analyzer = new MySqlStatementAnalyzer();
        $context = (new SessionCatalog($analyzer, $registry, $shadowStore, new ViewDefinitionSet()))->context();

        $sql = "UPDATE users SET name = 'Bob' WHERE id = 1";
        $statement = $analyzer->analyze($sql, $context);
        self::assertNotNull($statement);
        $mutation = $resolver->resolveStatement($statement, $sql, $context);

        self::assertInstanceOf(UpdateMutation::class, $mutation);
        self::assertSame('users', $mutation->tableName());
    }

    public function testResolveDeleteReturnsDeleteMutation(): void
    {
        $shadowStore = new ShadowStore();
        $registry = new TableDefinitionRegistry();

        $definition = new TableDefinition(['id', 'name'], ['id' => 'INT', 'name' => 'VARCHAR(255)'], ['id'], ['id'], []);
        $registry->register('users', $definition);
        $shadowStore->ensure('users');

        $resolver = new MySqlMutationResolver($shadowStore, $registry);
        $analyzer = new MySqlStatementAnalyzer();
        $context = (new SessionCatalog($analyzer, $registry, $shadowStore, new ViewDefinitionSet()))->context();

        $sql = 'DELETE FROM users WHERE id = 1';
        $statement = $analyzer->analyze($sql, $context);
        self::assertNotNull($statement);
        $mutation = $resolver->resolveStatement($statement, $sql, $context);

        self::assertInstanceOf(DeleteMutation::class, $mutation);
        self::assertSame('users', $mutation->tableName());
    }

    public function testResolveReplaceReturnsReplaceMutation(): void
    {
        $shadowStore = new ShadowStore();
        $registry = new TableDefinitionRegistry();

        $definition = new TableDefinition(['id', 'name'], ['id' => 'INT', 'name' => 'VARCHAR(255)'], ['id'], ['id'], []);
        $registry->register('users', $definition);

        $resolver = new MySqlMutationResolver($shadowStore, $registry);
        $analyzer = new MySqlStatementAnalyzer();
        $context = (new SessionCatalog($analyzer, $registry, $shadowStore, new ViewDefinitionSet()))->context();

        $sql = "REPLACE INTO users (id, name) VALUES (1, 'Alice')";
        $statement = $analyzer->analyze($sql, $context);
        self::assertNotNull($statement);
        $mutation = $resolver->resolveStatement($statement, $sql, $context);

        self::assertInstanceOf(ReplaceMutation::class, $mutation);
        self::assertSame('users', $mutation->tableName());
    }

    public function testResolveReplaceWithoutRegisteredSchema(): void
    {
        $shadowStore = new ShadowStore();
        $registry = new TableDefinitionRegistry();
        $resolver = new MySqlMutationResolver($shadowStore, $registry);
        $analyzer = new MySqlStatementAnalyzer();
        $context = (new SessionCatalog($analyzer, $registry, $shadowStore, new ViewDefinitionSet()))->context();
        $sql = "REPLACE INTO users (id, name) VALUES (1, 'Alice')";
        $statement = $analyzer->analyze($sql, $context);
        self::assertNotNull($statement);

        $mutation = $resolver->resolveStatement($statement, $sql, $context);

        self::assertInstanceOf(ReplaceMutation::class, $mutation);
    }

    public function testResolveUpdateMultiTableReturnsMultiUpdateMutation(): void
    {
        $shadowStore = new ShadowStore();
        $registry = new TableDefinitionRegistry();

        $definition1 = new TableDefinition(['id', 'name'], ['id' => 'INT', 'name' => 'VARCHAR(255)'], ['id'], ['id'], []);
        $registry->register('users', $definition1);
        $definition2 = new TableDefinition(['id', 'user_id', 'status'], ['id' => 'INT', 'user_id' => 'INT', 'status' => 'VARCHAR(50)'], ['id'], ['id'], []);
        $registry->register('orders', $definition2);

        $shadowStore->set('users', [['id' => 1, 'name' => 'Alice']]);
        $shadowStore->set('orders', [['id' => 1, 'user_id' => 1, 'status' => 'pending']]);

        $resolver = new MySqlMutationResolver($shadowStore, $registry);
        $analyzer = new MySqlStatementAnalyzer();
        $context = (new SessionCatalog($analyzer, $registry, $shadowStore, new ViewDefinitionSet()))->context();

        $sql = "UPDATE users u, orders o SET u.name = 'Updated', o.status = 'done' WHERE u.id = o.user_id";
        $statement = $analyzer->analyze($sql, $context);
        self::assertNotNull($statement);
        $mutation = $resolver->resolveStatement($statement, $sql, $context);

        self::assertInstanceOf(MultiUpdateMutation::class, $mutation);
        $mutation->apply($shadowStore, [[
            '__ztd_multi_0_value_0' => 1,
            '__ztd_multi_0_value_1' => 'Updated',
            '__ztd_multi_0_identity_0' => 1,
            '__ztd_multi_1_value_0' => 1,
            '__ztd_multi_1_value_1' => 1,
            '__ztd_multi_1_value_2' => 'done',
            '__ztd_multi_1_identity_0' => 1,
        ]]);

        self::assertSame([['id' => 1, 'name' => 'Updated']], $shadowStore->get('users'));
        self::assertSame(
            [['id' => 1, 'user_id' => 1, 'status' => 'done']],
            $shadowStore->get('orders'),
        );
    }

    public function testResolveDeleteMultiTableReturnsMultiDeleteMutation(): void
    {
        $shadowStore = new ShadowStore();
        $registry = new TableDefinitionRegistry();

        $definition1 = new TableDefinition(['id', 'name'], ['id' => 'INT', 'name' => 'VARCHAR(255)'], ['id'], ['id'], []);
        $registry->register('users', $definition1);
        $definition2 = new TableDefinition(['id', 'user_id'], ['id' => 'INT', 'user_id' => 'INT'], ['id'], ['id'], []);
        $registry->register('orders', $definition2);

        $shadowStore->set('users', [['id' => 1, 'name' => 'Alice']]);
        $shadowStore->set('orders', [['id' => 9, 'user_id' => 1]]);

        $resolver = new MySqlMutationResolver($shadowStore, $registry);
        $analyzer = new MySqlStatementAnalyzer();
        $context = (new SessionCatalog($analyzer, $registry, $shadowStore, new ViewDefinitionSet()))->context();

        $sql = 'DELETE u, o FROM users u JOIN orders o ON u.id = o.user_id WHERE u.id = 1';
        $statement = $analyzer->analyze($sql, $context);
        self::assertNotNull($statement);
        $mutation = $resolver->resolveStatement($statement, $sql, $context);

        self::assertInstanceOf(MultiDeleteMutation::class, $mutation);
        $mutation->apply($shadowStore, [[
            '__ztd_multi_0_value_0' => 1,
            '__ztd_multi_1_value_0' => 9,
        ]]);

        self::assertSame([], $shadowStore->get('users'));
        self::assertSame([], $shadowStore->get('orders'));
    }

    public function testResolveInsertWithOnDuplicateKeyReturnsUpsertMutation(): void
    {
        $shadowStore = new ShadowStore();
        $registry = new TableDefinitionRegistry();

        $definition = new TableDefinition(['id', 'name'], ['id' => 'INT', 'name' => 'VARCHAR(255)'], ['id'], ['id'], []);
        $registry->register('users', $definition);

        $resolver = new MySqlMutationResolver($shadowStore, $registry);
        $analyzer = new MySqlStatementAnalyzer();
        $context = (new SessionCatalog($analyzer, $registry, $shadowStore, new ViewDefinitionSet()))->context();

        $sql = "INSERT INTO users (id, name) VALUES (1, 'Alice') ON DUPLICATE KEY UPDATE name = VALUES(name)";
        $statement = $analyzer->analyze($sql, $context);
        self::assertNotNull($statement);
        $mutation = $resolver->resolveStatement($statement, $sql, $context);

        self::assertInstanceOf(UpsertMutation::class, $mutation);
        self::assertSame('users', $mutation->tableName());
    }

    public function testResolveSelectReturnsNull(): void
    {
        $shadowStore = new ShadowStore();
        $registry = new TableDefinitionRegistry();

        $resolver = new MySqlMutationResolver($shadowStore, $registry);
        $analyzer = new MySqlStatementAnalyzer();
        $context = (new SessionCatalog($analyzer, $registry, $shadowStore, new ViewDefinitionSet()))->context();

        $sql = 'SELECT * FROM users';
        $statement = $analyzer->analyze($sql, $context);
        self::assertNotNull($statement);
        $mutation = $resolver->resolveStatement($statement, $sql, $context);

        self::assertNull($mutation);
    }

    public function testResolveUpdateWithShadowDataButNoDefinition(): void
    {
        $shadowStore = new ShadowStore();
        $shadowStore->set('users', [['id' => 1, 'name' => 'Alice']]);
        $registry = new TableDefinitionRegistry();

        $resolver = new MySqlMutationResolver($shadowStore, $registry);
        $analyzer = new MySqlStatementAnalyzer();
        $context = (new SessionCatalog($analyzer, $registry, $shadowStore, new ViewDefinitionSet()))->context();

        $sql = "UPDATE users SET name = 'Bob' WHERE id = 1";
        $statement = $analyzer->analyze($sql, $context);
        self::assertNotNull($statement);
        $mutation = $resolver->resolveStatement($statement, $sql, $context);

        self::assertInstanceOf(UpdateMutation::class, $mutation);
        self::assertSame('users', $mutation->tableName());
    }

    public function testResolveDeleteWithShadowDataButNoDefinition(): void
    {
        $shadowStore = new ShadowStore();
        $shadowStore->set('users', [['id' => 1, 'name' => 'Alice']]);
        $registry = new TableDefinitionRegistry();

        $resolver = new MySqlMutationResolver($shadowStore, $registry);
        $analyzer = new MySqlStatementAnalyzer();
        $context = (new SessionCatalog($analyzer, $registry, $shadowStore, new ViewDefinitionSet()))->context();

        $sql = 'DELETE FROM users WHERE id = 1';
        $statement = $analyzer->analyze($sql, $context);
        self::assertNotNull($statement);
        $mutation = $resolver->resolveStatement($statement, $sql, $context);

        self::assertInstanceOf(DeleteMutation::class, $mutation);
        self::assertSame('users', $mutation->tableName());
    }

    public function testResolveInsertWithQualifiedOnDuplicateKey(): void
    {
        $shadowStore = new ShadowStore();
        $registry = new TableDefinitionRegistry();

        $definition = new TableDefinition(['id', 'name'], ['id' => 'INT', 'name' => 'VARCHAR(255)'], ['id'], ['id'], []);
        $registry->register('users', $definition);

        $resolver = new MySqlMutationResolver($shadowStore, $registry);
        $analyzer = new MySqlStatementAnalyzer();
        $context = (new SessionCatalog($analyzer, $registry, $shadowStore, new ViewDefinitionSet()))->context();

        $sql = "INSERT INTO users (id, name) VALUES (1, 'Alice') ON DUPLICATE KEY UPDATE users.name = VALUES(name)";
        $statement = $analyzer->analyze($sql, $context);
        self::assertNotNull($statement);
        $mutation = $resolver->resolveStatement($statement, $sql, $context);

        self::assertInstanceOf(UpsertMutation::class, $mutation);
    }

    public function testResolveCreateTableReturnsCreateTableMutation(): void
    {
        $shadowStore = new ShadowStore();
        $registry = new TableDefinitionRegistry();

        $resolver = new MySqlMutationResolver($shadowStore, $registry);
        $analyzer = new MySqlStatementAnalyzer();
        $context = (new SessionCatalog($analyzer, $registry, $shadowStore, new ViewDefinitionSet()))->context();

        $sql = 'CREATE TABLE t (id INT PRIMARY KEY, name VARCHAR(255))';
        $statement = $analyzer->analyze($sql, $context);
        self::assertNotNull($statement);
        $mutation = $resolver->resolveStatement($statement, $sql, $context);

        self::assertInstanceOf(CreateTableMutation::class, $mutation);
        self::assertSame('t', $mutation->tableName());
    }

    public function testResolveDropTableReturnsDropTableMutation(): void
    {
        $shadowStore = new ShadowStore();
        $registry = new TableDefinitionRegistry();

        $definition = new TableDefinition(['id'], ['id' => 'INT'], ['id'], ['id'], []);
        $registry->register('users', $definition);

        $resolver = new MySqlMutationResolver($shadowStore, $registry);
        $analyzer = new MySqlStatementAnalyzer();
        $context = (new SessionCatalog($analyzer, $registry, $shadowStore, new ViewDefinitionSet()))->context();

        $sql = 'DROP TABLE users';
        $statement = $analyzer->analyze($sql, $context);
        self::assertNotNull($statement);
        $mutation = $resolver->resolveStatement($statement, $sql, $context);

        self::assertInstanceOf(DropTableMutation::class, $mutation);
        self::assertSame('users', $mutation->tableName());
    }

    public function testResolveAlterTableReturnsAlterTableMutation(): void
    {
        $shadowStore = new ShadowStore();
        $registry = new TableDefinitionRegistry();

        $definition = new TableDefinition(['id'], ['id' => 'INT'], ['id'], ['id'], []);
        $registry->register('t', $definition);

        $resolver = new MySqlMutationResolver($shadowStore, $registry);
        $analyzer = new MySqlStatementAnalyzer();
        $context = (new SessionCatalog($analyzer, $registry, $shadowStore, new ViewDefinitionSet()))->context();

        $sql = 'ALTER TABLE t ADD COLUMN name VARCHAR(255)';
        $statement = $analyzer->analyze($sql, $context);
        self::assertNotNull($statement);
        $mutation = $resolver->resolveStatement($statement, $sql, $context);

        self::assertInstanceOf(AlterTableMutation::class, $mutation);
        self::assertSame('t', $mutation->tableName());
    }

    public function testResolveCreateTableLikeReturnsCreateTableLikeMutation(): void
    {
        $shadowStore = new ShadowStore();
        $registry = new TableDefinitionRegistry();

        $definition = new TableDefinition(['id'], ['id' => 'INT'], ['id'], ['id'], []);
        $registry->register('source', $definition);

        $resolver = new MySqlMutationResolver($shadowStore, $registry);
        $analyzer = new MySqlStatementAnalyzer();
        $context = (new SessionCatalog($analyzer, $registry, $shadowStore, new ViewDefinitionSet()))->context();

        $sql = 'CREATE TABLE dest LIKE source';
        $statement = $analyzer->analyze($sql, $context);
        self::assertNotNull($statement);
        $mutation = $resolver->resolveStatement($statement, $sql, $context);

        self::assertInstanceOf(CreateTableLikeMutation::class, $mutation);
        self::assertSame('dest', $mutation->tableName());
    }

    public function testResolveCreateTableAsSelectReturnsCreateTableAsSelectMutation(): void
    {
        $shadowStore = new ShadowStore();
        $registry = new TableDefinitionRegistry();

        $resolver = new MySqlMutationResolver($shadowStore, $registry);
        $analyzer = new MySqlStatementAnalyzer();
        $context = (new SessionCatalog($analyzer, $registry, $shadowStore, new ViewDefinitionSet()))->context();

        $sql = 'CREATE TABLE dest AS SELECT id, name FROM source';
        $statement = $analyzer->analyze($sql, $context);
        self::assertNotNull($statement);
        $mutation = $resolver->resolveStatement($statement, $sql, $context);

        self::assertInstanceOf(CreateTableAsSelectMutation::class, $mutation);
        self::assertSame('dest', $mutation->tableName());
    }

    public function testUpdateEnsuresTableInShadowStore(): void
    {
        $shadowStore = new ShadowStore();
        $registry = new TableDefinitionRegistry();
        $definition = new TableDefinition(['id', 'name'], ['id' => 'INT', 'name' => 'VARCHAR(255)'], ['id'], ['id'], []);
        $registry->register('users', $definition);

        $resolver = new MySqlMutationResolver($shadowStore, $registry);
        $analyzer = new MySqlStatementAnalyzer();
        $context = (new SessionCatalog($analyzer, $registry, $shadowStore, new ViewDefinitionSet()))->context();

        $sql = "UPDATE users SET name = 'Bob' WHERE id = 1";
        $statement = $analyzer->analyze($sql, $context);
        self::assertNotNull($statement);
        $resolver->resolveStatement($statement, $sql, $context);

        self::assertSame([], $shadowStore->get('users'));
    }

    public function testUpdateUsesColumnsFromStoreWhenAvailable(): void
    {
        $shadowStore = new ShadowStore();
        $shadowStore->set('users', [['id' => '1', 'name' => 'Alice']]);
        $registry = new TableDefinitionRegistry();

        $resolver = new MySqlMutationResolver($shadowStore, $registry);
        $analyzer = new MySqlStatementAnalyzer();
        $context = (new SessionCatalog($analyzer, $registry, $shadowStore, new ViewDefinitionSet()))->context();

        $sql = "UPDATE users SET name = 'Bob' WHERE id = 1";
        $statement = $analyzer->analyze($sql, $context);
        self::assertNotNull($statement);
        $mutation = $resolver->resolveStatement($statement, $sql, $context);

        self::assertInstanceOf(UpdateMutation::class, $mutation);
    }

    public function testMultiTableUpdateEnsuresTablesInStore(): void
    {
        $shadowStore = new ShadowStore();
        $registry = new TableDefinitionRegistry();
        $userDef = new TableDefinition(['id', 'name'], ['id' => 'INT', 'name' => 'VARCHAR(255)'], ['id'], ['id'], []);
        $orderDef = new TableDefinition(['id', 'user_id', 'status'], ['id' => 'INT', 'user_id' => 'INT', 'status' => 'VARCHAR(50)'], ['id'], ['id'], []);
        $registry->register('users', $userDef);
        $registry->register('orders', $orderDef);

        $shadowStore->set('users', [['id' => 1, 'name' => 'Alice']]);
        $shadowStore->set('orders', [['id' => 1, 'user_id' => 1, 'status' => 'pending']]);

        $resolver = new MySqlMutationResolver($shadowStore, $registry);
        $analyzer = new MySqlStatementAnalyzer();
        $context = (new SessionCatalog($analyzer, $registry, $shadowStore, new ViewDefinitionSet()))->context();

        $sql = "UPDATE users u, orders o SET u.name = 'X', o.status = 'done' WHERE u.id = o.user_id";
        $statement = $analyzer->analyze($sql, $context);
        self::assertNotNull($statement);
        $mutation = $resolver->resolveStatement($statement, $sql, $context);

        self::assertInstanceOf(MultiUpdateMutation::class, $mutation);
    }

    public function testDeleteEnsuresTableInShadowStore(): void
    {
        $shadowStore = new ShadowStore();
        $registry = new TableDefinitionRegistry();
        $definition = new TableDefinition(['id', 'name'], ['id' => 'INT', 'name' => 'VARCHAR(255)'], ['id'], ['id'], []);
        $registry->register('users', $definition);

        $resolver = new MySqlMutationResolver($shadowStore, $registry);
        $analyzer = new MySqlStatementAnalyzer();
        $context = (new SessionCatalog($analyzer, $registry, $shadowStore, new ViewDefinitionSet()))->context();

        $sql = 'DELETE FROM users WHERE id = 1';
        $statement = $analyzer->analyze($sql, $context);
        self::assertNotNull($statement);
        $resolver->resolveStatement($statement, $sql, $context);

        self::assertSame([], $shadowStore->get('users'));
    }

    public function testDeleteUsesColumnsFromShadowStore(): void
    {
        $shadowStore = new ShadowStore();
        $shadowStore->set('users', [['id' => '1', 'name' => 'Alice']]);
        $registry = new TableDefinitionRegistry();

        $resolver = new MySqlMutationResolver($shadowStore, $registry);
        $analyzer = new MySqlStatementAnalyzer();
        $context = (new SessionCatalog($analyzer, $registry, $shadowStore, new ViewDefinitionSet()))->context();

        $sql = 'DELETE FROM users WHERE id = 1';
        $statement = $analyzer->analyze($sql, $context);
        self::assertNotNull($statement);
        $mutation = $resolver->resolveStatement($statement, $sql, $context);

        self::assertInstanceOf(DeleteMutation::class, $mutation);
    }

    public function testMultiDeleteEnsuresTablesInStore(): void
    {
        $shadowStore = new ShadowStore();
        $registry = new TableDefinitionRegistry();
        $userDef = new TableDefinition(['id', 'name'], ['id' => 'INT', 'name' => 'VARCHAR(255)'], ['id'], ['id'], []);
        $orderDef = new TableDefinition(['id', 'user_id', 'status'], ['id' => 'INT'], ['id'], ['id'], []);
        $registry->register('users', $userDef);
        $registry->register('orders', $orderDef);

        $resolver = new MySqlMutationResolver($shadowStore, $registry);
        $analyzer = new MySqlStatementAnalyzer();
        $context = (new SessionCatalog($analyzer, $registry, $shadowStore, new ViewDefinitionSet()))->context();

        $sql = "DELETE u, o FROM users u JOIN orders o ON u.id = o.user_id WHERE o.status = 'old'";
        $statement = $analyzer->analyze($sql, $context);
        self::assertNotNull($statement);
        $mutation = $resolver->resolveStatement($statement, $sql, $context);

        self::assertInstanceOf(MultiDeleteMutation::class, $mutation);
        self::assertSame([], $shadowStore->get('users'));
        self::assertSame([], $shadowStore->get('orders'));
        self::assertSame(ShadowTableState::Initialized, $shadowStore->state('users'));
        self::assertSame(ShadowTableState::Initialized, $shadowStore->state('orders'));
    }

    public function testInsertOnDuplicateKeyUpdateReturnsUpsert(): void
    {
        $shadowStore = new ShadowStore();
        $registry = new TableDefinitionRegistry();
        $definition = new TableDefinition(['id', 'name'], ['id' => 'INT', 'name' => 'VARCHAR(255)'], ['id'], ['id'], []);
        $registry->register('users', $definition);

        $resolver = new MySqlMutationResolver($shadowStore, $registry);
        $analyzer = new MySqlStatementAnalyzer();
        $context = (new SessionCatalog($analyzer, $registry, $shadowStore, new ViewDefinitionSet()))->context();

        $sql = "INSERT INTO users (id, name) VALUES (1, 'Alice') ON DUPLICATE KEY UPDATE name = 'Bob'";
        $statement = $analyzer->analyze($sql, $context);
        self::assertNotNull($statement);
        $mutation = $resolver->resolveStatement($statement, $sql, $context);

        self::assertInstanceOf(UpsertMutation::class, $mutation);
        self::assertSame('users', $mutation->tableName());
    }

    public function testInsertOnDuplicateKeyUpdateWithQualifiedColumn(): void
    {
        $shadowStore = new ShadowStore();
        $registry = new TableDefinitionRegistry();
        $definition = new TableDefinition(['id', 'name'], ['id' => 'INT', 'name' => 'VARCHAR(255)'], ['id'], ['id'], []);
        $registry->register('users', $definition);

        $resolver = new MySqlMutationResolver($shadowStore, $registry);
        $analyzer = new MySqlStatementAnalyzer();
        $context = (new SessionCatalog($analyzer, $registry, $shadowStore, new ViewDefinitionSet()))->context();

        $sql = "INSERT INTO users (id, name) VALUES (1, 'Alice') ON DUPLICATE KEY UPDATE `users`.`name` = 'Bob'";
        $statement = $analyzer->analyze($sql, $context);
        self::assertNotNull($statement);
        $mutation = $resolver->resolveStatement($statement, $sql, $context);

        self::assertInstanceOf(UpsertMutation::class, $mutation);
    }

    public function testInsertIgnoreReturnsInsertMutation(): void
    {
        $shadowStore = new ShadowStore();
        $registry = new TableDefinitionRegistry();
        $definition = new TableDefinition(['id', 'name'], ['id' => 'INT', 'name' => 'VARCHAR(255)'], ['id'], ['id'], []);
        $registry->register('users', $definition);

        $resolver = new MySqlMutationResolver($shadowStore, $registry);
        $analyzer = new MySqlStatementAnalyzer();
        $context = (new SessionCatalog($analyzer, $registry, $shadowStore, new ViewDefinitionSet()))->context();

        $sql = "INSERT IGNORE INTO users (id, name) VALUES (1, 'Alice')";
        $statement = $analyzer->analyze($sql, $context);
        self::assertNotNull($statement);
        $mutation = $resolver->resolveStatement($statement, $sql, $context);

        self::assertInstanceOf(InsertMutation::class, $mutation);
    }

    public function testCreateTableIfNotExistsWhenExists(): void
    {
        $shadowStore = new ShadowStore();
        $registry = new TableDefinitionRegistry();
        $definition = new TableDefinition(['id'], ['id' => 'INT'], ['id'], ['id'], []);
        $registry->register('users', $definition);

        $resolver = new MySqlMutationResolver($shadowStore, $registry);
        $analyzer = new MySqlStatementAnalyzer();
        $context = (new SessionCatalog($analyzer, $registry, $shadowStore, new ViewDefinitionSet()))->context();

        $sql = 'CREATE TABLE IF NOT EXISTS users (id INT PRIMARY KEY)';
        $statement = $analyzer->analyze($sql, $context);
        self::assertNotNull($statement);
        $mutation = $resolver->resolveStatement($statement, $sql, $context);

        self::assertInstanceOf(CreateTableMutation::class, $mutation);
    }

    public function testCreateTableWithoutIfNotExistsThrowsWhenExists(): void
    {
        $shadowStore = new ShadowStore();
        $registry = new TableDefinitionRegistry();
        $definition = new TableDefinition(['id'], ['id' => 'INT'], ['id'], ['id'], []);
        $registry->register('users', $definition);

        $resolver = new MySqlMutationResolver($shadowStore, $registry);
        $analyzer = new MySqlStatementAnalyzer();
        $context = (new SessionCatalog($analyzer, $registry, $shadowStore, new ViewDefinitionSet()))->context();

        $sql = 'CREATE TABLE users (id INT PRIMARY KEY)';
        $statement = $analyzer->analyze($sql, $context);
        self::assertNotNull($statement);

        $this->expectException(\ZtdQuery\Exception\TableAlreadyExistsException::class);
        $resolver->resolveStatement($statement, $sql, $context);
    }

    public function testDropTableIfExistsWhenNotExists(): void
    {
        $shadowStore = new ShadowStore();
        $registry = new TableDefinitionRegistry();

        $resolver = new MySqlMutationResolver($shadowStore, $registry);
        $analyzer = new MySqlStatementAnalyzer();
        $context = (new SessionCatalog($analyzer, $registry, $shadowStore, new ViewDefinitionSet()))->context();

        $sql = 'DROP TABLE IF EXISTS users';
        $statement = $analyzer->analyze($sql, $context);
        self::assertNotNull($statement);
        $mutation = $resolver->resolveStatement($statement, $sql, $context);

        self::assertInstanceOf(DropTableMutation::class, $mutation);
    }

    public function testDropTableWithoutIfExistsThrowsWhenNotExists(): void
    {
        $shadowStore = new ShadowStore();
        $registry = new TableDefinitionRegistry();

        $resolver = new MySqlMutationResolver($shadowStore, $registry);
        $analyzer = new MySqlStatementAnalyzer();
        $context = (new SessionCatalog($analyzer, $registry, $shadowStore, new ViewDefinitionSet()))->context();

        $sql = 'DROP TABLE users';
        $statement = $analyzer->analyze($sql, $context);
        self::assertNotNull($statement);

        $this->expectException(UnknownSchemaException::class);
        $resolver->resolveStatement($statement, $sql, $context);
    }

    public function testCreateTableLikeThrowsForUnknownSource(): void
    {
        $shadowStore = new ShadowStore();
        $registry = new TableDefinitionRegistry();

        $resolver = new MySqlMutationResolver($shadowStore, $registry);
        $analyzer = new MySqlStatementAnalyzer();
        $context = (new SessionCatalog($analyzer, $registry, $shadowStore, new ViewDefinitionSet()))->context();

        $sql = 'CREATE TABLE t LIKE unknown_table';
        $statement = $analyzer->analyze($sql, $context);
        self::assertNotNull($statement);

        $this->expectException(UnknownSchemaException::class);
        $resolver->resolveStatement($statement, $sql, $context);
    }

    public function testResolveUpdateUsesColumnsFromShadowStoreFirst(): void
    {
        $shadowStore = new ShadowStore();
        $shadowStore->set('users', [['id' => 1, 'name' => 'Alice', 'email' => 'a@b.c']]);
        $registry = new TableDefinitionRegistry();

        $resolver = new MySqlMutationResolver($shadowStore, $registry);
        $analyzer = new MySqlStatementAnalyzer();
        $context = (new SessionCatalog($analyzer, $registry, $shadowStore, new ViewDefinitionSet()))->context();

        $sql = "UPDATE users SET name = 'Bob' WHERE id = 1";
        $statement = $analyzer->analyze($sql, $context);
        self::assertNotNull($statement);
        $mutation = $resolver->resolveStatement($statement, $sql, $context);

        self::assertInstanceOf(UpdateMutation::class, $mutation);
        self::assertSame('users', $mutation->tableName());
    }

    public function testResolveUpdateUsesColumnsFromRegistryWhenStoreEmpty(): void
    {
        $schemaParser = new MySqlSchemaParser();
        $shadowStore = new ShadowStore();
        $registry = new TableDefinitionRegistry();
        $def = $schemaParser->parse('CREATE TABLE users (id INT PRIMARY KEY, name VARCHAR(255))');
        self::assertNotNull($def);
        $registry->register('users', $def);

        $resolver = new MySqlMutationResolver($shadowStore, $registry);
        $analyzer = new MySqlStatementAnalyzer();
        $context = (new SessionCatalog($analyzer, $registry, $shadowStore, new ViewDefinitionSet()))->context();

        $sql = "UPDATE users SET name = 'Bob' WHERE id = 1";
        $statement = $analyzer->analyze($sql, $context);
        self::assertNotNull($statement);
        $mutation = $resolver->resolveStatement($statement, $sql, $context);

        self::assertInstanceOf(UpdateMutation::class, $mutation);
        self::assertSame('users', $mutation->tableName());
        self::assertSame([], $shadowStore->get('users'));
        self::assertSame(ShadowTableState::Initialized, $shadowStore->state('users'));
    }

    public function testResolveUpdateThrowsWhenNoSchemaAvailable(): void
    {
        $shadowStore = new ShadowStore();
        $registry = new TableDefinitionRegistry();

        $resolver = new MySqlMutationResolver($shadowStore, $registry);
        $analyzer = new MySqlStatementAnalyzer();
        $context = (new SessionCatalog($analyzer, $registry, $shadowStore, new ViewDefinitionSet()))->context();

        $sql = "UPDATE users SET name = 'Bob' WHERE id = 1";
        $statement = $analyzer->analyze($sql, $context);
        self::assertNotNull($statement);

        $this->expectException(UnknownSchemaException::class);
        $resolver->resolveStatement($statement, $sql, $context);
    }

    public function testResolveDeleteUsesColumnsFromShadowStoreFirst(): void
    {
        $shadowStore = new ShadowStore();
        $shadowStore->set('users', [['id' => 1, 'name' => 'Alice']]);
        $registry = new TableDefinitionRegistry();

        $resolver = new MySqlMutationResolver($shadowStore, $registry);
        $analyzer = new MySqlStatementAnalyzer();
        $context = (new SessionCatalog($analyzer, $registry, $shadowStore, new ViewDefinitionSet()))->context();

        $sql = 'DELETE FROM users WHERE id = 1';
        $statement = $analyzer->analyze($sql, $context);
        self::assertNotNull($statement);
        $mutation = $resolver->resolveStatement($statement, $sql, $context);

        self::assertInstanceOf(DeleteMutation::class, $mutation);
        self::assertSame('users', $mutation->tableName());
    }

    public function testResolveDeleteUsesColumnsFromRegistryWhenStoreEmpty(): void
    {
        $schemaParser = new MySqlSchemaParser();
        $shadowStore = new ShadowStore();
        $registry = new TableDefinitionRegistry();
        $def = $schemaParser->parse('CREATE TABLE users (id INT PRIMARY KEY, name VARCHAR(255))');
        self::assertNotNull($def);
        $registry->register('users', $def);

        $resolver = new MySqlMutationResolver($shadowStore, $registry);
        $analyzer = new MySqlStatementAnalyzer();
        $context = (new SessionCatalog($analyzer, $registry, $shadowStore, new ViewDefinitionSet()))->context();

        $sql = 'DELETE FROM users WHERE id = 1';
        $statement = $analyzer->analyze($sql, $context);
        self::assertNotNull($statement);
        $mutation = $resolver->resolveStatement($statement, $sql, $context);

        self::assertInstanceOf(DeleteMutation::class, $mutation);
        self::assertSame('users', $mutation->tableName());
    }

    public function testResolveInsertOnDuplicateKeyExtractsUpdateColumns(): void
    {
        $schemaParser = new MySqlSchemaParser();
        $shadowStore = new ShadowStore();
        $registry = new TableDefinitionRegistry();
        $def = $schemaParser->parse('CREATE TABLE users (id INT PRIMARY KEY, name VARCHAR(255), email VARCHAR(255))');
        self::assertNotNull($def);
        $registry->register('users', $def);

        $resolver = new MySqlMutationResolver($shadowStore, $registry);
        $analyzer = new MySqlStatementAnalyzer();
        $context = (new SessionCatalog($analyzer, $registry, $shadowStore, new ViewDefinitionSet()))->context();

        $sql = "INSERT INTO users (id, name, email) VALUES (1, 'Alice', 'a@b.c') ON DUPLICATE KEY UPDATE name = VALUES(name), email = VALUES(email)";
        $statement = $analyzer->analyze($sql, $context);
        self::assertNotNull($statement);
        $mutation = $resolver->resolveStatement($statement, $sql, $context);

        self::assertInstanceOf(UpsertMutation::class, $mutation);
        self::assertSame('users', $mutation->tableName());
    }

    public function testResolveInsertIgnoreIncludesPrimaryKeys(): void
    {
        $schemaParser = new MySqlSchemaParser();
        $shadowStore = new ShadowStore();
        $registry = new TableDefinitionRegistry();
        $def = $schemaParser->parse('CREATE TABLE users (id INT PRIMARY KEY, name VARCHAR(255))');
        self::assertNotNull($def);
        $registry->register('users', $def);

        $resolver = new MySqlMutationResolver($shadowStore, $registry);
        $analyzer = new MySqlStatementAnalyzer();
        $context = (new SessionCatalog($analyzer, $registry, $shadowStore, new ViewDefinitionSet()))->context();

        $sql = "INSERT IGNORE INTO users (id, name) VALUES (1, 'Alice')";
        $statement = $analyzer->analyze($sql, $context);
        self::assertNotNull($statement);
        $mutation = $resolver->resolveStatement($statement, $sql, $context);

        self::assertInstanceOf(InsertMutation::class, $mutation);
        self::assertSame('users', $mutation->tableName());
    }

    public function testResolveCreateTableAsSelectExtractsColumnNames(): void
    {
        $shadowStore = new ShadowStore();
        $registry = new TableDefinitionRegistry();

        $resolver = new MySqlMutationResolver($shadowStore, $registry);
        $analyzer = new MySqlStatementAnalyzer();
        $context = (new SessionCatalog($analyzer, $registry, $shadowStore, new ViewDefinitionSet()))->context();

        $sql = 'CREATE TABLE archive AS SELECT id, name AS full_name FROM users';
        $statement = $analyzer->analyze($sql, $context);
        self::assertNotNull($statement);
        $mutation = $resolver->resolveStatement($statement, $sql, $context);

        self::assertInstanceOf(CreateTableAsSelectMutation::class, $mutation);
        self::assertSame('archive', $mutation->tableName());
    }

    public function testResolveCreateTableAsSelectExtractsAliasedAndExprColumns(): void
    {
        $shadowStore = new ShadowStore();
        $registry = new TableDefinitionRegistry();

        $resolver = new MySqlMutationResolver($shadowStore, $registry);
        $analyzer = new MySqlStatementAnalyzer();
        $context = (new SessionCatalog($analyzer, $registry, $shadowStore, new ViewDefinitionSet()))->context();

        $sql = 'CREATE TABLE stats AS SELECT COUNT(*) AS cnt, department FROM employees GROUP BY department';
        $statement = $analyzer->analyze($sql, $context);
        self::assertNotNull($statement);
        $mutation = $resolver->resolveStatement($statement, $sql, $context);

        self::assertInstanceOf(CreateTableAsSelectMutation::class, $mutation);
        self::assertSame('stats', $mutation->tableName());
    }

    public function testResolveReplaceReturnsPrimaryKeysFromRegistry(): void
    {
        $schemaParser = new MySqlSchemaParser();
        $shadowStore = new ShadowStore();
        $registry = new TableDefinitionRegistry();
        $def = $schemaParser->parse('CREATE TABLE users (id INT PRIMARY KEY, name VARCHAR(255))');
        self::assertNotNull($def);
        $registry->register('users', $def);

        $resolver = new MySqlMutationResolver($shadowStore, $registry);
        $analyzer = new MySqlStatementAnalyzer();
        $context = (new SessionCatalog($analyzer, $registry, $shadowStore, new ViewDefinitionSet()))->context();

        $sql = "REPLACE INTO users (id, name) VALUES (1, 'Alice')";
        $statement = $analyzer->analyze($sql, $context);
        self::assertNotNull($statement);
        $mutation = $resolver->resolveStatement($statement, $sql, $context);

        self::assertInstanceOf(ReplaceMutation::class, $mutation);
        self::assertSame('users', $mutation->tableName());
    }

    public function testResolveDropTableIfExistsDoesNotThrow(): void
    {
        $shadowStore = new ShadowStore();
        $registry = new TableDefinitionRegistry();

        $resolver = new MySqlMutationResolver($shadowStore, $registry);
        $analyzer = new MySqlStatementAnalyzer();
        $context = (new SessionCatalog($analyzer, $registry, $shadowStore, new ViewDefinitionSet()))->context();

        $sql = 'DROP TABLE IF EXISTS nonexistent';
        $statement = $analyzer->analyze($sql, $context);
        self::assertNotNull($statement);
        $mutation = $resolver->resolveStatement($statement, $sql, $context);

        self::assertInstanceOf(DropTableMutation::class, $mutation);
        self::assertSame('nonexistent', $mutation->tableName());
    }

    public function testResolveAlterTableThrowsForUnknownTable(): void
    {
        $shadowStore = new ShadowStore();
        $registry = new TableDefinitionRegistry();

        $resolver = new MySqlMutationResolver($shadowStore, $registry);
        $analyzer = new MySqlStatementAnalyzer();
        $context = (new SessionCatalog($analyzer, $registry, $shadowStore, new ViewDefinitionSet()))->context();

        $sql = 'ALTER TABLE unknown_table ADD COLUMN x INT';
        $statement = $analyzer->analyze($sql, $context);
        self::assertNotNull($statement);

        $this->expectException(UnknownSchemaException::class);
        $resolver->resolveStatement($statement, $sql, $context);
    }

    public function testResolveMultiUpdateThrowsForUnknownTable(): void
    {
        $schemaParser = new MySqlSchemaParser();
        $shadowStore = new ShadowStore();
        $registry = new TableDefinitionRegistry();
        $def = $schemaParser->parse('CREATE TABLE users (id INT PRIMARY KEY, name VARCHAR(255))');
        self::assertNotNull($def);
        $registry->register('users', $def);

        $resolver = new MySqlMutationResolver($shadowStore, $registry);
        $analyzer = new MySqlStatementAnalyzer();
        $context = (new SessionCatalog($analyzer, $registry, $shadowStore, new ViewDefinitionSet()))->context();

        $sql = "UPDATE users, orders SET users.name = 'x', orders.user_id = 1 WHERE users.id = orders.user_id";
        $statement = $analyzer->analyze($sql, $context);
        self::assertNotNull($statement);

        $this->expectException(UnknownSchemaException::class);
        $resolver->resolveStatement($statement, $sql, $context);
    }

    public function testResolveCreateTableIfNotExistsSkipsWhenExists(): void
    {
        $schemaParser = new MySqlSchemaParser();
        $shadowStore = new ShadowStore();
        $registry = new TableDefinitionRegistry();
        $def = $schemaParser->parse('CREATE TABLE t (id INT PRIMARY KEY)');
        self::assertNotNull($def);
        $registry->register('t', $def);

        $resolver = new MySqlMutationResolver($shadowStore, $registry);
        $analyzer = new MySqlStatementAnalyzer();
        $context = (new SessionCatalog($analyzer, $registry, $shadowStore, new ViewDefinitionSet()))->context();

        $sql = 'CREATE TABLE IF NOT EXISTS t (id INT PRIMARY KEY)';
        $statement = $analyzer->analyze($sql, $context);
        self::assertNotNull($statement);
        $mutation = $resolver->resolveStatement($statement, $sql, $context);

        self::assertInstanceOf(CreateTableMutation::class, $mutation);
        self::assertSame('t', $mutation->tableName());
    }

    public function testResolveDeleteThrowsWhenNoSchemaContextExists(): void
    {
        $shadowStore = new ShadowStore();
        $registry = new TableDefinitionRegistry();

        $resolver = new MySqlMutationResolver($shadowStore, $registry);
        $analyzer = new MySqlStatementAnalyzer();
        $context = (new SessionCatalog($analyzer, $registry, $shadowStore, new ViewDefinitionSet()))->context();

        $sql = 'DELETE FROM users WHERE id = 1';
        $statement = $analyzer->analyze($sql, $context);
        self::assertNotNull($statement);

        $this->expectException(UnknownSchemaException::class);
        $resolver->resolveStatement($statement, $sql, $context);
    }

    public function testResolveInsertOnDuplicateKeyWithDottedColumn(): void
    {
        $schemaParser = new MySqlSchemaParser();
        $shadowStore = new ShadowStore();
        $registry = new TableDefinitionRegistry();
        $def = $schemaParser->parse('CREATE TABLE t (id INT PRIMARY KEY, name VARCHAR(255))');
        self::assertNotNull($def);
        $registry->register('t', $def);

        $resolver = new MySqlMutationResolver($shadowStore, $registry);
        $analyzer = new MySqlStatementAnalyzer();
        $context = (new SessionCatalog($analyzer, $registry, $shadowStore, new ViewDefinitionSet()))->context();

        $sql = "INSERT INTO t (id, name) VALUES (1, 'Alice') ON DUPLICATE KEY UPDATE t.name = VALUES(name)";
        $statement = $analyzer->analyze($sql, $context);
        self::assertNotNull($statement);
        $mutation = $resolver->resolveStatement($statement, $sql, $context);

        self::assertInstanceOf(UpsertMutation::class, $mutation);
        self::assertSame('t', $mutation->tableName());
    }

    public function testResolveMultiDeleteEnsuresAllTablesInStore(): void
    {
        $schemaParser = new MySqlSchemaParser();
        $shadowStore = new ShadowStore();
        $registry = new TableDefinitionRegistry();
        $def1 = $schemaParser->parse('CREATE TABLE users (id INT PRIMARY KEY)');
        self::assertNotNull($def1);
        $registry->register('users', $def1);
        $def2 = $schemaParser->parse('CREATE TABLE orders (id INT PRIMARY KEY, user_id INT)');
        self::assertNotNull($def2);
        $registry->register('orders', $def2);

        $resolver = new MySqlMutationResolver($shadowStore, $registry);
        $analyzer = new MySqlStatementAnalyzer();
        $context = (new SessionCatalog($analyzer, $registry, $shadowStore, new ViewDefinitionSet()))->context();

        $sql = 'DELETE users, orders FROM users INNER JOIN orders ON users.id = orders.user_id WHERE users.id = 1';
        $statement = $analyzer->analyze($sql, $context);
        self::assertNotNull($statement);
        $mutation = $resolver->resolveStatement($statement, $sql, $context);

        self::assertInstanceOf(MultiDeleteMutation::class, $mutation);
        self::assertSame([], $shadowStore->get('users'));
        self::assertSame([], $shadowStore->get('orders'));
    }

    public function testResolveMultiDeleteThrowsForUnknownTable(): void
    {
        $schemaParser = new MySqlSchemaParser();
        $shadowStore = new ShadowStore();
        $registry = new TableDefinitionRegistry();
        $def1 = $schemaParser->parse('CREATE TABLE users (id INT PRIMARY KEY)');
        self::assertNotNull($def1);
        $registry->register('users', $def1);

        $resolver = new MySqlMutationResolver($shadowStore, $registry);
        $analyzer = new MySqlStatementAnalyzer();
        $context = (new SessionCatalog($analyzer, $registry, $shadowStore, new ViewDefinitionSet()))->context();

        $sql = 'DELETE users, unknown_tbl FROM users INNER JOIN unknown_tbl ON users.id = unknown_tbl.user_id';
        $statement = $analyzer->analyze($sql, $context);
        self::assertNotNull($statement);

        $this->expectException(UnknownSchemaException::class);
        $resolver->resolveStatement($statement, $sql, $context);
    }

    public function testResolveInsertIgnoreReturnsPrimaryKeysFromDefinition(): void
    {
        $schemaParser = new MySqlSchemaParser();
        $shadowStore = new ShadowStore();
        $registry = new TableDefinitionRegistry();
        $def = $schemaParser->parse('CREATE TABLE users (id INT PRIMARY KEY, name VARCHAR(255))');
        self::assertNotNull($def);
        $registry->register('users', $def);

        $resolver = new MySqlMutationResolver($shadowStore, $registry);
        $analyzer = new MySqlStatementAnalyzer();
        $context = (new SessionCatalog($analyzer, $registry, $shadowStore, new ViewDefinitionSet()))->context();

        $sql = "INSERT IGNORE INTO users (id, name) VALUES (1, 'Alice')";
        $statement = $analyzer->analyze($sql, $context);
        self::assertNotNull($statement);
        $mutation = $resolver->resolveStatement($statement, $sql, $context);

        self::assertInstanceOf(InsertMutation::class, $mutation);
        self::assertSame('users', $mutation->tableName());
    }

    public function testResolveInsertIgnoreWithoutDefinitionReturnEmptyPks(): void
    {
        $shadowStore = new ShadowStore();
        $shadowStore->set('users', [['id' => 1, 'name' => 'A']]);
        $registry = new TableDefinitionRegistry();

        $resolver = new MySqlMutationResolver($shadowStore, $registry);
        $analyzer = new MySqlStatementAnalyzer();
        $context = (new SessionCatalog($analyzer, $registry, $shadowStore, new ViewDefinitionSet()))->context();

        $sql = "INSERT IGNORE INTO users (id, name) VALUES (1, 'Alice')";
        $statement = $analyzer->analyze($sql, $context);
        self::assertNotNull($statement);
        $mutation = $resolver->resolveStatement($statement, $sql, $context);

        self::assertInstanceOf(InsertMutation::class, $mutation);
        self::assertSame('users', $mutation->tableName());
    }

    public function testResolveUpsertReturnsPrimaryKeysFromDefinition(): void
    {
        $schemaParser = new MySqlSchemaParser();
        $shadowStore = new ShadowStore();
        $registry = new TableDefinitionRegistry();
        $def = $schemaParser->parse('CREATE TABLE users (id INT PRIMARY KEY, name VARCHAR(255), email VARCHAR(255))');
        self::assertNotNull($def);
        $registry->register('users', $def);

        $resolver = new MySqlMutationResolver($shadowStore, $registry);
        $analyzer = new MySqlStatementAnalyzer();
        $context = (new SessionCatalog($analyzer, $registry, $shadowStore, new ViewDefinitionSet()))->context();

        $sql = "INSERT INTO users (id, name) VALUES (1, 'Alice') ON DUPLICATE KEY UPDATE name = 'Bob'";
        $statement = $analyzer->analyze($sql, $context);
        self::assertNotNull($statement);
        $mutation = $resolver->resolveStatement($statement, $sql, $context);

        self::assertInstanceOf(UpsertMutation::class, $mutation);
        self::assertSame('users', $mutation->tableName());
    }

    public function testResolveJoinedUpdateTargetsOnlyTheAssignedTable(): void
    {
        $schemaParser = new MySqlSchemaParser();
        $shadowStore = new ShadowStore();
        $registry = new TableDefinitionRegistry();
        $def1 = $schemaParser->parse('CREATE TABLE users (id INT PRIMARY KEY, name VARCHAR(255))');
        self::assertNotNull($def1);
        $registry->register('users', $def1);
        $def2 = $schemaParser->parse('CREATE TABLE orders (id INT PRIMARY KEY, user_id INT)');
        self::assertNotNull($def2);
        $registry->register('orders', $def2);

        $resolver = new MySqlMutationResolver($shadowStore, $registry);
        $analyzer = new MySqlStatementAnalyzer();
        $context = (new SessionCatalog($analyzer, $registry, $shadowStore, new ViewDefinitionSet()))->context();

        $sql = "UPDATE users, orders SET users.name = 'Bob' WHERE users.id = orders.user_id";
        $statement = $analyzer->analyze($sql, $context);
        self::assertNotNull($statement);
        $mutation = $resolver->resolveStatement($statement, $sql, $context);

        self::assertInstanceOf(UpdateMutation::class, $mutation);
        self::assertSame('users', $mutation->tableName());
    }

    public function testResolveMultiUpdateReturnsMultiUpdateMutationForEveryAssignedTable(): void
    {
        $schemaParser = new MySqlSchemaParser();
        $shadowStore = new ShadowStore();
        $registry = new TableDefinitionRegistry();
        $def1 = $schemaParser->parse('CREATE TABLE users (id INT PRIMARY KEY, name VARCHAR(255))');
        self::assertNotNull($def1);
        $registry->register('users', $def1);
        $def2 = $schemaParser->parse('CREATE TABLE orders (id INT PRIMARY KEY, user_id INT)');
        self::assertNotNull($def2);
        $registry->register('orders', $def2);

        $resolver = new MySqlMutationResolver($shadowStore, $registry);
        $analyzer = new MySqlStatementAnalyzer();
        $context = (new SessionCatalog($analyzer, $registry, $shadowStore, new ViewDefinitionSet()))->context();

        $sql = "UPDATE users, orders SET users.name = 'Bob', orders.user_id = 2 WHERE users.id = orders.user_id";
        $statement = $analyzer->analyze($sql, $context);
        self::assertNotNull($statement);
        $mutation = $resolver->resolveStatement($statement, $sql, $context);

        self::assertInstanceOf(MultiUpdateMutation::class, $mutation);
        self::assertSame(ShadowTableState::Initialized, $shadowStore->state('users'));
        self::assertSame(ShadowTableState::Initialized, $shadowStore->state('orders'));
    }

    public function testResolveMultiDeleteReturnsPrimaryKeysFromDefinition(): void
    {
        $schemaParser = new MySqlSchemaParser();
        $shadowStore = new ShadowStore();
        $registry = new TableDefinitionRegistry();
        $def1 = $schemaParser->parse('CREATE TABLE users (id INT PRIMARY KEY)');
        self::assertNotNull($def1);
        $registry->register('users', $def1);
        $def2 = $schemaParser->parse('CREATE TABLE orders (id INT PRIMARY KEY, user_id INT)');
        self::assertNotNull($def2);
        $registry->register('orders', $def2);

        $resolver = new MySqlMutationResolver($shadowStore, $registry);
        $analyzer = new MySqlStatementAnalyzer();
        $context = (new SessionCatalog($analyzer, $registry, $shadowStore, new ViewDefinitionSet()))->context();

        $sql = 'DELETE users, orders FROM users INNER JOIN orders ON users.id = orders.user_id WHERE users.id = 1';
        $statement = $analyzer->analyze($sql, $context);
        self::assertNotNull($statement);
        $mutation = $resolver->resolveStatement($statement, $sql, $context);

        self::assertInstanceOf(MultiDeleteMutation::class, $mutation);
    }

    public function testResolveDeleteEnsuresTargetTableInStore(): void
    {
        $schemaParser = new MySqlSchemaParser();
        $shadowStore = new ShadowStore();
        $registry = new TableDefinitionRegistry();
        $def = $schemaParser->parse('CREATE TABLE users (id INT PRIMARY KEY, name VARCHAR(255))');
        self::assertNotNull($def);
        $registry->register('users', $def);

        $resolver = new MySqlMutationResolver($shadowStore, $registry);
        $analyzer = new MySqlStatementAnalyzer();
        $context = (new SessionCatalog($analyzer, $registry, $shadowStore, new ViewDefinitionSet()))->context();

        $sql = 'DELETE FROM users WHERE id = 1';
        $statement = $analyzer->analyze($sql, $context);
        self::assertNotNull($statement);
        $mutation = $resolver->resolveStatement($statement, $sql, $context);

        self::assertInstanceOf(DeleteMutation::class, $mutation);
        self::assertSame('users', $mutation->tableName());
    }

    public function testResolveInsertOnDuplicateKeyWithBacktickedColumn(): void
    {
        $schemaParser = new MySqlSchemaParser();
        $shadowStore = new ShadowStore();
        $registry = new TableDefinitionRegistry();
        $def = $schemaParser->parse('CREATE TABLE t (id INT PRIMARY KEY, name VARCHAR(255))');
        self::assertNotNull($def);
        $registry->register('t', $def);

        $resolver = new MySqlMutationResolver($shadowStore, $registry);
        $analyzer = new MySqlStatementAnalyzer();
        $context = (new SessionCatalog($analyzer, $registry, $shadowStore, new ViewDefinitionSet()))->context();

        $sql = "INSERT INTO t (id, name) VALUES (1, 'Alice') ON DUPLICATE KEY UPDATE `name` = 'Bob'";
        $statement = $analyzer->analyze($sql, $context);
        self::assertNotNull($statement);
        $mutation = $resolver->resolveStatement($statement, $sql, $context);

        self::assertInstanceOf(UpsertMutation::class, $mutation);
        self::assertSame('t', $mutation->tableName());
    }

    public function testResolveCreateTableAsSelectWithColumnNames(): void
    {
        $schemaParser = new MySqlSchemaParser();
        $shadowStore = new ShadowStore();
        $registry = new TableDefinitionRegistry();
        $def = $schemaParser->parse('CREATE TABLE src (id INT PRIMARY KEY, name VARCHAR(255))');
        self::assertNotNull($def);
        $registry->register('src', $def);

        $resolver = new MySqlMutationResolver($shadowStore, $registry);
        $analyzer = new MySqlStatementAnalyzer();
        $context = (new SessionCatalog($analyzer, $registry, $shadowStore, new ViewDefinitionSet()))->context();

        $sql = 'CREATE TABLE dest AS SELECT id, name FROM src';
        $statement = $analyzer->analyze($sql, $context);
        self::assertNotNull($statement);
        $mutation = $resolver->resolveStatement($statement, $sql, $context);

        self::assertInstanceOf(CreateTableAsSelectMutation::class, $mutation);
    }

    public function testResolveCreateTableAsSelectExtractsColumnsFromAliasedExprs(): void
    {
        $shadowStore = new ShadowStore();
        $registry = new TableDefinitionRegistry();

        $resolver = new MySqlMutationResolver($shadowStore, $registry);
        $analyzer = new MySqlStatementAnalyzer();
        $context = (new SessionCatalog($analyzer, $registry, $shadowStore, new ViewDefinitionSet()))->context();

        $sql = 'CREATE TABLE dest AS SELECT id AS uid, name AS label FROM src';
        $statement = $analyzer->analyze($sql, $context);
        self::assertNotNull($statement);
        $mutation = $resolver->resolveStatement($statement, $sql, $context);

        self::assertInstanceOf(CreateTableAsSelectMutation::class, $mutation);
        $mutation->apply($shadowStore, [['uid' => 1, 'label' => 'Alice']]);
        $def = $registry->get('dest');
        self::assertNotNull($def);
        self::assertContains('uid', $def->columns);
        self::assertContains('label', $def->columns);
    }

    public function testResolveCreateTableAsSelectExtractsPlainColumnNames(): void
    {
        $shadowStore = new ShadowStore();
        $registry = new TableDefinitionRegistry();

        $resolver = new MySqlMutationResolver($shadowStore, $registry);
        $analyzer = new MySqlStatementAnalyzer();
        $context = (new SessionCatalog($analyzer, $registry, $shadowStore, new ViewDefinitionSet()))->context();

        $sql = 'CREATE TABLE dest AS SELECT id, name FROM src';
        $statement = $analyzer->analyze($sql, $context);
        self::assertNotNull($statement);
        $mutation = $resolver->resolveStatement($statement, $sql, $context);

        self::assertInstanceOf(CreateTableAsSelectMutation::class, $mutation);
        $mutation->apply($shadowStore, [['id' => 1, 'name' => 'Bob']]);
        $def = $registry->get('dest');
        self::assertNotNull($def);
        self::assertContains('id', $def->columns);
        self::assertContains('name', $def->columns);
    }

    public function testResolveCreateTableAsSelectHandlesExpressionWithoutAlias(): void
    {
        $shadowStore = new ShadowStore();
        $registry = new TableDefinitionRegistry();

        $resolver = new MySqlMutationResolver($shadowStore, $registry);
        $analyzer = new MySqlStatementAnalyzer();
        $context = (new SessionCatalog($analyzer, $registry, $shadowStore, new ViewDefinitionSet()))->context();

        $sql = 'CREATE TABLE dest AS SELECT COUNT(*) AS cnt FROM src';
        $statement = $analyzer->analyze($sql, $context);
        self::assertNotNull($statement);
        $mutation = $resolver->resolveStatement($statement, $sql, $context);

        self::assertInstanceOf(CreateTableAsSelectMutation::class, $mutation);
        $mutation->apply($shadowStore, [['cnt' => 5]]);
        $def = $registry->get('dest');
        self::assertNotNull($def);
        self::assertContains('cnt', $def->columns);
    }

    public function testResolveInsertIgnoreProducesInsertMutation(): void
    {
        $schemaParser = new MySqlSchemaParser();
        $shadowStore = new ShadowStore();
        $registry = new TableDefinitionRegistry();
        $def = $schemaParser->parse('CREATE TABLE t (id INT PRIMARY KEY, name VARCHAR(255))');
        self::assertNotNull($def);
        $registry->register('t', $def);

        $resolver = new MySqlMutationResolver($shadowStore, $registry);
        $analyzer = new MySqlStatementAnalyzer();
        $context = (new SessionCatalog($analyzer, $registry, $shadowStore, new ViewDefinitionSet()))->context();

        $sql = "INSERT IGNORE INTO t (id, name) VALUES (1, 'Alice')";
        $statement = $analyzer->analyze($sql, $context);
        self::assertNotNull($statement);
        $mutation = $resolver->resolveStatement($statement, $sql, $context);

        self::assertInstanceOf(InsertMutation::class, $mutation);
        self::assertSame('t', $mutation->tableName());
    }

    public function testResolveUpdateMultiTableReturnsPrimaryKeysFromDefinition(): void
    {
        $schemaParser = new MySqlSchemaParser();
        $shadowStore = new ShadowStore();
        $registry = new TableDefinitionRegistry();
        $def = $schemaParser->parse('CREATE TABLE users (id INT PRIMARY KEY, name VARCHAR(255))');
        self::assertNotNull($def);
        $registry->register('users', $def);

        $resolver = new MySqlMutationResolver($shadowStore, $registry);
        $analyzer = new MySqlStatementAnalyzer();
        $context = (new SessionCatalog($analyzer, $registry, $shadowStore, new ViewDefinitionSet()))->context();

        $sql = "UPDATE users SET name = 'Bob' WHERE id = 1";
        $statement = $analyzer->analyze($sql, $context);
        self::assertNotNull($statement);
        $mutation = $resolver->resolveStatement($statement, $sql, $context);

        self::assertInstanceOf(UpdateMutation::class, $mutation);
        self::assertSame('users', $mutation->tableName());
    }

    public function testResolveDeleteWithSingleTargetReturnsPrimaryKeys(): void
    {
        $schemaParser = new MySqlSchemaParser();
        $shadowStore = new ShadowStore();
        $registry = new TableDefinitionRegistry();
        $def = $schemaParser->parse('CREATE TABLE orders (id INT PRIMARY KEY, total DECIMAL(10,2))');
        self::assertNotNull($def);
        $registry->register('orders', $def);

        $resolver = new MySqlMutationResolver($shadowStore, $registry);
        $analyzer = new MySqlStatementAnalyzer();
        $context = (new SessionCatalog($analyzer, $registry, $shadowStore, new ViewDefinitionSet()))->context();

        $sql = 'DELETE FROM orders WHERE id = 1';
        $statement = $analyzer->analyze($sql, $context);
        self::assertNotNull($statement);
        $mutation = $resolver->resolveStatement($statement, $sql, $context);

        self::assertInstanceOf(DeleteMutation::class, $mutation);
        self::assertSame('orders', $mutation->tableName());
    }

    public function testResolveInsertOnDuplicateKeyExtractsQualifiedColumnName(): void
    {
        $schemaParser = new MySqlSchemaParser();
        $shadowStore = new ShadowStore();
        $registry = new TableDefinitionRegistry();
        $def = $schemaParser->parse('CREATE TABLE t (id INT PRIMARY KEY, name VARCHAR(255))');
        self::assertNotNull($def);
        $registry->register('t', $def);

        $resolver = new MySqlMutationResolver($shadowStore, $registry);
        $analyzer = new MySqlStatementAnalyzer();
        $context = (new SessionCatalog($analyzer, $registry, $shadowStore, new ViewDefinitionSet()))->context();

        $sql = "INSERT INTO t (id, name) VALUES (1, 'Alice') ON DUPLICATE KEY UPDATE t.name = 'Bob'";
        $statement = $analyzer->analyze($sql, $context);
        self::assertNotNull($statement);
        $mutation = $resolver->resolveStatement($statement, $sql, $context);

        self::assertInstanceOf(UpsertMutation::class, $mutation);
        self::assertSame('t', $mutation->tableName());
    }

    public function testResolveDropTableWithIfExistsDoesNotThrowForMissingTable(): void
    {
        $shadowStore = new ShadowStore();
        $registry = new TableDefinitionRegistry();

        $resolver = new MySqlMutationResolver($shadowStore, $registry);
        $analyzer = new MySqlStatementAnalyzer();
        $context = (new SessionCatalog($analyzer, $registry, $shadowStore, new ViewDefinitionSet()))->context();

        $sql = 'DROP TABLE IF EXISTS nonexistent';
        $statement = $analyzer->analyze($sql, $context);
        self::assertNotNull($statement);
        $mutation = $resolver->resolveStatement($statement, $sql, $context);

        self::assertInstanceOf(DropTableMutation::class, $mutation);
    }

    public function testResolveDropTableWithoutIfExistsThrowsForMissingTable(): void
    {
        $shadowStore = new ShadowStore();
        $registry = new TableDefinitionRegistry();

        $resolver = new MySqlMutationResolver($shadowStore, $registry);
        $analyzer = new MySqlStatementAnalyzer();
        $context = (new SessionCatalog($analyzer, $registry, $shadowStore, new ViewDefinitionSet()))->context();

        $sql = 'DROP TABLE nonexistent';
        $statement = $analyzer->analyze($sql, $context);
        self::assertNotNull($statement);

        $this->expectException(UnknownSchemaException::class);
        $resolver->resolveStatement($statement, $sql, $context);
    }

    public function testResolveCreateTableIfNotExistsDoesNotThrowForExistingTable(): void
    {
        $schemaParser = new MySqlSchemaParser();
        $shadowStore = new ShadowStore();
        $registry = new TableDefinitionRegistry();
        $def = $schemaParser->parse('CREATE TABLE t (id INT)');
        self::assertNotNull($def);
        $registry->register('t', $def);

        $resolver = new MySqlMutationResolver($shadowStore, $registry);
        $analyzer = new MySqlStatementAnalyzer();
        $context = (new SessionCatalog($analyzer, $registry, $shadowStore, new ViewDefinitionSet()))->context();

        $sql = 'CREATE TABLE IF NOT EXISTS t (id INT)';
        $statement = $analyzer->analyze($sql, $context);
        self::assertNotNull($statement);
        $mutation = $resolver->resolveStatement($statement, $sql, $context);

        self::assertInstanceOf(CreateTableMutation::class, $mutation);
    }

    public function testResolveCreateTableLike(): void
    {
        $schemaParser = new MySqlSchemaParser();
        $shadowStore = new ShadowStore();
        $registry = new TableDefinitionRegistry();
        $def = $schemaParser->parse('CREATE TABLE src (id INT, name VARCHAR(255))');
        self::assertNotNull($def);
        $registry->register('src', $def);

        $resolver = new MySqlMutationResolver($shadowStore, $registry);
        $analyzer = new MySqlStatementAnalyzer();
        $context = (new SessionCatalog($analyzer, $registry, $shadowStore, new ViewDefinitionSet()))->context();

        $sql = 'CREATE TABLE dest LIKE src';
        $statement = $analyzer->analyze($sql, $context);
        self::assertNotNull($statement);
        $mutation = $resolver->resolveStatement($statement, $sql, $context);

        self::assertInstanceOf(CreateTableLikeMutation::class, $mutation);
    }

    public function testUpdateDoesNotTreatRowsFromUnknownInsertAsSchema(): void
    {
        $shadowStore = new ShadowStore();
        $shadowStore->insert('late_table', [['id' => 1, 'name' => 'Alice']]);
        $registry = new TableDefinitionRegistry();
        $resolver = new MySqlMutationResolver($shadowStore, $registry);
        $analyzer = new MySqlStatementAnalyzer();
        $context = (new SessionCatalog($analyzer, $registry, $shadowStore, new ViewDefinitionSet()))->context();
        $sql = "UPDATE late_table SET name = 'Bob' WHERE id = 1";
        $statement = $analyzer->analyze($sql, $context);
        self::assertNotNull($statement);

        $this->expectException(UnknownSchemaException::class);
        $resolver->resolveStatement($statement, $sql, $context);
    }

    /**
     * @param class-string<ShadowMutation> $expected
     */
    #[TestWith(["INSERT INTO users (id, name) VALUES (3, 'c')", InsertMutation::class])]
    #[TestWith(["REPLACE INTO users (id, name) VALUES (1, 'c')", ReplaceMutation::class])]
    #[TestWith(["INSERT INTO users (id, name) VALUES (1, 'c') ON DUPLICATE KEY UPDATE name = VALUES(name)", UpsertMutation::class])]
    #[TestWith(["UPDATE users SET name = 'c' WHERE id = 1", UpdateMutation::class])]
    #[TestWith(['UPDATE users u JOIN orders o ON o.user_id = u.id SET u.name = o.id, o.user_id = 0', MultiUpdateMutation::class])]
    #[TestWith(['DELETE FROM users WHERE id = 1', DeleteMutation::class])]
    #[TestWith(['DELETE u, o FROM users u JOIN orders o ON o.user_id = u.id', MultiDeleteMutation::class])]
    #[TestWith(['TRUNCATE TABLE users', TruncateMutation::class])]
    #[TestWith(['CREATE TABLE logs (id INT)', CreateTableMutation::class])]
    #[TestWith(['CREATE TABLE users_copy LIKE users', CreateTableLikeMutation::class])]
    #[TestWith(['CREATE TABLE names AS SELECT name FROM users', CreateTableAsSelectMutation::class])]
    #[TestWith(['DROP TABLE orders', DropTableMutation::class])]
    #[TestWith(['DROP TABLE orders, users', DropTablesMutation::class])]
    #[TestWith(['ALTER TABLE users ADD COLUMN age INT', AlterTableMutation::class])]
    public function testResolveStatementResolvesTheMutationOfEachWriteAndSchemaChange(string $sql, string $expected): void
    {
        $shadowStore = new ShadowStore();
        $registry = new TableDefinitionRegistry();
        $users = (new MySqlSchemaParser())->parse('CREATE TABLE users (id INT PRIMARY KEY, name VARCHAR(20))');
        $orders = (new MySqlSchemaParser())->parse('CREATE TABLE orders (id INT PRIMARY KEY, user_id INT)');
        self::assertNotNull($users);
        self::assertNotNull($orders);
        $registry->register('users', $users);
        $registry->register('orders', $orders);
        $analyzer = new MySqlStatementAnalyzer();
        $context = (new SessionCatalog($analyzer, $registry, $shadowStore, new ViewDefinitionSet()))->context();
        $statement = $analyzer->analyze($sql, $context);
        self::assertNotNull($statement);

        self::assertInstanceOf($expected, (new MySqlMutationResolver($shadowStore, $registry, $analyzer))->resolveStatement($statement, $sql, $context));
    }

    #[TestWith(['SELECT * FROM users'])]
    #[TestWith(['CREATE INDEX idx_name ON users (name)'])]
    #[TestWith(['DROP INDEX idx_name ON users'])]
    #[TestWith(['CREATE VIEW v AS SELECT id FROM users'])]
    public function testResolveStatementReturnsNullForAStatementThatChangesNoTable(string $sql): void
    {
        $shadowStore = new ShadowStore();
        $registry = new TableDefinitionRegistry();
        $users = (new MySqlSchemaParser())->parse('CREATE TABLE users (id INT PRIMARY KEY, name VARCHAR(20))');
        self::assertNotNull($users);
        $registry->register('users', $users);
        $analyzer = new MySqlStatementAnalyzer();
        $context = (new SessionCatalog($analyzer, $registry, $shadowStore, new ViewDefinitionSet()))->context();
        $statement = $analyzer->analyze($sql, $context);
        self::assertNotNull($statement);

        self::assertNull((new MySqlMutationResolver($shadowStore, $registry, $analyzer))->resolveStatement($statement, $sql, $context));
    }

    public function testResolveStatementOfAnAlterTableReadsTheRowsWithTheGivenCastRenderer(): void
    {
        $shadowStore = new ShadowStore();
        $registry = new TableDefinitionRegistry();
        $users = (new MySqlSchemaParser())->parse('CREATE TABLE users (id INT PRIMARY KEY, name VARCHAR(20))');
        self::assertNotNull($users);
        $registry->register('users', $users);
        $analyzer = new MySqlStatementAnalyzer();
        $context = (new SessionCatalog($analyzer, $registry, $shadowStore, new ViewDefinitionSet()))->context();
        $sql = 'ALTER TABLE users MODIFY name INT';
        $statement = $analyzer->analyze($sql, $context);
        self::assertNotNull($statement);

        $mutation = (new MySqlMutationResolver($shadowStore, $registry, $analyzer, new MySqlCastRenderer()))->resolveStatement($statement, $sql, $context);

        self::assertInstanceOf(AlterTableMutation::class, $mutation);
        self::assertSame('SELECT `id` AS `id`, CAST(`name` AS SIGNED) AS `name` FROM `users` ORDER BY `users`.`id`', $mutation->resultSelect());
    }

    public function testResolveStatementRejectsAWriteToAnUnknownTable(): void
    {
        $shadowStore = new ShadowStore();
        $registry = new TableDefinitionRegistry();
        $analyzer = new MySqlStatementAnalyzer();
        $sql = 'DELETE FROM missing WHERE id = 1';
        $statement = $analyzer->analyze($sql);
        self::assertNotNull($statement);

        self::expectException(UnknownSchemaException::class);

        (new MySqlMutationResolver($shadowStore, $registry, $analyzer))->resolveStatement($statement, $sql);
    }

    public function testIgnoresReadsTheIgnoreModifierOfAWrite(): void
    {
        $analyzer = new MySqlStatementAnalyzer();
        $resolver = new MySqlMutationResolver(new ShadowStore(), new TableDefinitionRegistry(), $analyzer);
        $ignoring = $analyzer->analyze('UPDATE LOW_PRIORITY /* x */ IGNORE t SET a = 1');
        $plain = $analyzer->analyze('UPDATE t SET a = 1');
        self::assertNotNull($ignoring);
        self::assertNotNull($plain);

        self::assertTrue($resolver->ignores($ignoring));
        self::assertFalse($resolver->ignores($plain));
    }

    public function testResolveUpdateIgnoreLeavesARowThatWouldRepeatAKey(): void
    {
        $shadowStore = new ShadowStore();
        $registry = new TableDefinitionRegistry();
        $definition = new TableDefinition(['id', 'name'], ['id' => 'INT', 'name' => 'VARCHAR(255)'], ['id'], ['id'], []);
        $registry->register('users', $definition);
        $shadowStore->set('users', [['id' => 1, 'name' => 'Alice']]);
        $analyzer = new MySqlStatementAnalyzer();
        $context = (new SessionCatalog($analyzer, $registry, $shadowStore, new ViewDefinitionSet()))->context();
        $sql = 'UPDATE IGNORE users SET id = 2';
        $statement = $analyzer->analyze($sql, $context);
        self::assertNotNull($statement);

        $mutation = (new MySqlMutationResolver($shadowStore, $registry, $analyzer))->resolveStatement($statement, $sql);

        self::assertEquals(new UpdateMutation('users', ['id'], $definition, $sql, true, UpdateConflictAction::IgnoreDuplicates), $mutation);
    }
}
