<?php

declare(strict_types=1);

namespace Tests\Unit\Rewrite;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Clause\InsertClause;
use SqlSemantics\Platform\MySql\Statement;
use ZtdQuery\Exception\InvalidStatementException;
use ZtdQuery\Platform\MySql\Rewrite\Analysis\SessionCatalog;
use ZtdQuery\Platform\MySql\Rewrite\MySqlQueryGuard;
use ZtdQuery\Platform\MySql\Rewrite\StatementRewriter;
use ZtdQuery\Platform\MySql\Schema\MySqlSchemaParser;
use ZtdQuery\Platform\MySql\Shadow\Mutation\Table\AlterTableMutation;
use ZtdQuery\Platform\MySql\Shadow\MySqlMutationResolver;
use ZtdQuery\Platform\MySql\Sql\Analysis\MySqlStatementAnalyzer;
use ZtdQuery\Platform\MySql\Sql\Value\MySqlCastRenderer;
use ZtdQuery\Rewrite\AffectedRowsMode;
use ZtdQuery\Rewrite\QueryKind;
use ZtdQuery\Rewrite\ShadowIdentityAllocator;
use ZtdQuery\Schema\TableDefinitionRegistry;
use ZtdQuery\Schema\ViewDefinitionSet;
use ZtdQuery\Shadow\Mutation\Row\InsertMutation;
use ZtdQuery\Shadow\Mutation\Table\TruncateMutation;
use ZtdQuery\Shadow\ShadowStore;

#[CoversClass(StatementRewriter::class)]
final class StatementRewriterTest extends TestCase
{
    public function testRewriteStatement(): void
    {
        $analyzer = new MySqlStatementAnalyzer();
        $store = new ShadowStore();
        $registry = new TableDefinitionRegistry();
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE users (id INT PRIMARY KEY, name VARCHAR(20))');
        self::assertNotNull($definition);
        $registry->register('users', $definition);
        $store->set('users', [['id' => 1, 'name' => 'Alice']]);
        $rewriter = new StatementRewriter(
            $analyzer,
            new MySqlQueryGuard($analyzer),
            new MySqlMutationResolver($store, $registry, $analyzer),
            $registry,
            $store,
            new ViewDefinitionSet(),
            new ShadowIdentityAllocator(),
            new MySqlCastRenderer(),
        );

        $plan = $rewriter->rewriteStatement('SELECT name FROM users WHERE id = ?', 'SELECT name FROM users WHERE id = ?');

        self::assertSame(QueryKind::READ, $plan->kind());
        self::assertStringStartsWith('WITH `users` AS', $plan->sql());
        self::assertStringEndsWith('SELECT name FROM users WHERE id = ?', $plan->sql());
        self::assertNull($plan->mutation());
    }

    public function testRead(): void
    {
        $analyzer = new MySqlStatementAnalyzer();
        $store = new ShadowStore();
        $registry = new TableDefinitionRegistry();
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE users (id INT PRIMARY KEY)');
        self::assertNotNull($definition);
        $registry->register('users', $definition);
        $rewriter = new StatementRewriter(
            $analyzer,
            new MySqlQueryGuard($analyzer),
            new MySqlMutationResolver($store, $registry, $analyzer),
            $registry,
            $store,
            new ViewDefinitionSet(),
            new ShadowIdentityAllocator(),
            new MySqlCastRenderer(),
        );
        $statement = $analyzer->analyze('SELECT id FROM users');
        self::assertNotNull($statement);

        $sql = $rewriter->read($statement);

        self::assertStringStartsWith('WITH `users` AS (SELECT CAST(NULL AS SIGNED) AS `id` FROM DUAL WHERE 0)', $sql);
        self::assertStringEndsWith('SELECT id FROM users', $sql);
    }

    public function testWrite(): void
    {
        $analyzer = new MySqlStatementAnalyzer();
        $store = new ShadowStore();
        $registry = new TableDefinitionRegistry();
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE users (id INT PRIMARY KEY)');
        self::assertNotNull($definition);
        $registry->register('users', $definition);
        $rewriter = new StatementRewriter(
            $analyzer,
            new MySqlQueryGuard($analyzer),
            new MySqlMutationResolver($store, $registry, $analyzer),
            $registry,
            $store,
            new ViewDefinitionSet(),
            new ShadowIdentityAllocator(),
            new MySqlCastRenderer(),
        );
        $statement = $analyzer->analyze('TRUNCATE TABLE users');
        self::assertNotNull($statement);

        $plan = $rewriter->write($statement, 'TRUNCATE TABLE users');

        self::assertSame(QueryKind::WRITE_SIMULATED, $plan->kind());
        self::assertSame('SELECT 1 FROM DUAL WHERE FALSE', $plan->sql());
        self::assertInstanceOf(TruncateMutation::class, $plan->mutation());
        self::assertSame(AffectedRowsMode::None, $plan->affectedRowsMode());
    }

    public function testInsert(): void
    {
        $analyzer = new MySqlStatementAnalyzer();
        $store = new ShadowStore();
        $registry = new TableDefinitionRegistry();
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE users (id INT PRIMARY KEY, name VARCHAR(20))');
        self::assertNotNull($definition);
        $registry->register('users', $definition);
        $rewriter = new StatementRewriter(
            $analyzer,
            new MySqlQueryGuard($analyzer),
            new MySqlMutationResolver($store, $registry, $analyzer),
            $registry,
            $store,
            new ViewDefinitionSet(),
            new ShadowIdentityAllocator(),
            new MySqlCastRenderer(),
        );
        $sql = "INSERT INTO users (name, id) VALUES ('Bob', 2)";
        $statement = $analyzer->analyze($sql, (new SessionCatalog($analyzer, $registry, $store, new ViewDefinitionSet()))->context());
        self::assertNotNull($statement);
        $clause = $statement->writeClauses()[0] ?? null;
        self::assertInstanceOf(InsertClause::class, $clause);
        [$relations, , $source] = $rewriter->shadowed($statement);

        $select = $rewriter->insert($statement, $clause, $relations, $source, $sql);

        self::assertStringContainsString("CAST('Bob' AS CHAR) AS `name`", $select->select);
        self::assertStringContainsString('CAST(2 AS SIGNED) AS `id`', $select->select);
    }

    public function testSchemaChange(): void
    {
        $analyzer = new MySqlStatementAnalyzer();
        $store = new ShadowStore();
        $registry = new TableDefinitionRegistry();
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE users (id INT PRIMARY KEY, name VARCHAR(20))');
        self::assertNotNull($definition);
        $registry->register('users', $definition);
        $rewriter = new StatementRewriter(
            $analyzer,
            new MySqlQueryGuard($analyzer),
            new MySqlMutationResolver($store, $registry, $analyzer),
            $registry,
            $store,
            new ViewDefinitionSet(),
            new ShadowIdentityAllocator(),
            new MySqlCastRenderer(),
        );
        $context = (new SessionCatalog($analyzer, $registry, $store, new ViewDefinitionSet()))->context();
        $sql = 'ALTER TABLE users DROP COLUMN name';
        $statement = $analyzer->analyze($sql, $context);
        self::assertNotNull($statement);

        $plan = $rewriter->schemaChange($statement, $context, $sql, $sql);

        self::assertSame(QueryKind::DDL_SIMULATED, $plan->kind());
        self::assertInstanceOf(AlterTableMutation::class, $plan->mutation());
        self::assertStringEndsWith('SELECT `id` AS `id` FROM `users`', $plan->sql());
    }

    #[TestWith(['8.0.44', 'unknown_column', "Key column 'x' doesn't exist in table."])]
    #[TestWith(['8.4.7', 'unknown_column', "Key column 'x' doesn't exist in table."])]
    #[TestWith(['8.1.0', 'no_visible_column', 'A table must have at least one visible column.'])]
    #[TestWith(['9.0.1', 'no_visible_column', 'A table must have at least one visible column.'])]
    #[TestWith(['9.1.0', 'no_visible_column', 'A table must have at least one visible column.'])]
    public function testRewriteStatementRefusesACreateTableWithoutAColumnAsTheServerReleaseDoes(string $version, string $reason, string $message): void
    {
        $analyzer = new MySqlStatementAnalyzer($version);
        $store = new ShadowStore();
        $registry = new TableDefinitionRegistry();
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE users (id INT PRIMARY KEY)');
        self::assertNotNull($definition);
        $registry->register('users', $definition);
        $rewriter = new StatementRewriter(
            $analyzer,
            new MySqlQueryGuard($analyzer),
            new MySqlMutationResolver($store, $registry, $analyzer),
            $registry,
            $store,
            new ViewDefinitionSet(),
            new ShadowIdentityAllocator(),
            new MySqlCastRenderer(),
        );
        $sql = 'CREATE TABLE t (FOREIGN KEY (x) REFERENCES t ON DELETE RESTRICT)';

        $this->expectExceptionObject(new InvalidStatementException($sql, $reason, $message));

        $rewriter->rewriteStatement($sql, $sql);
    }

    public function testShadowed(): void
    {
        $analyzer = new MySqlStatementAnalyzer();
        $store = new ShadowStore();
        $registry = new TableDefinitionRegistry();
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE users (id INT PRIMARY KEY)');
        self::assertNotNull($definition);
        $registry->register('users', $definition);
        $rewriter = new StatementRewriter(
            $analyzer,
            new MySqlQueryGuard($analyzer),
            new MySqlMutationResolver($store, $registry, $analyzer),
            $registry,
            $store,
            new ViewDefinitionSet(),
            new ShadowIdentityAllocator(),
            new MySqlCastRenderer(),
        );
        $statement = $analyzer->analyze('SELECT id FROM users');
        self::assertInstanceOf(Statement::class, $statement);

        [$relations, $shadowed, $source] = $rewriter->shadowed($statement);

        self::assertSame(['id'], $relations->columns('users'));
        self::assertSame([], $shadowed->declaredNames());
        self::assertSame(0, $source->positionalCount());
    }

    public function testBound(): void
    {
        $analyzer = new MySqlStatementAnalyzer();
        $store = new ShadowStore();
        $registry = new TableDefinitionRegistry();
        $rewriter = new StatementRewriter(
            $analyzer,
            new MySqlQueryGuard($analyzer),
            new MySqlMutationResolver($store, $registry, $analyzer),
            $registry,
            $store,
            new ViewDefinitionSet(),
            new ShadowIdentityAllocator(),
            new MySqlCastRenderer(),
        );
        $statement = $analyzer->analyze('SELECT ?');
        self::assertNotNull($statement);

        self::assertSame('SELECT ?', $rewriter->bound('SELECT :__ztd_p1', $statement));
    }

    public function testWriteResolvesAnInsertMutation(): void
    {
        $analyzer = new MySqlStatementAnalyzer();
        $store = new ShadowStore();
        $registry = new TableDefinitionRegistry();
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE users (id INT PRIMARY KEY)');
        self::assertNotNull($definition);
        $registry->register('users', $definition);
        $rewriter = new StatementRewriter(
            $analyzer,
            new MySqlQueryGuard($analyzer),
            new MySqlMutationResolver($store, $registry, $analyzer),
            $registry,
            $store,
            new ViewDefinitionSet(),
            new ShadowIdentityAllocator(),
            new MySqlCastRenderer(),
        );
        $statement = $analyzer->analyze('INSERT INTO users VALUES (1)');
        self::assertNotNull($statement);

        $plan = $rewriter->write($statement, 'INSERT INTO users VALUES (1)');

        self::assertInstanceOf(InsertMutation::class, $plan->mutation());
        self::assertStringContainsString('CAST(1 AS SIGNED) AS `id`', $plan->sql());
    }
}
