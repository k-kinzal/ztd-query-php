<?php

declare(strict_types=1);

namespace Tests\Unit\Rewrite;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Clause\InsertClause;
use SqlSemantics\Platform\MySql\Statement;
use ZtdQuery\Exception\InvalidStatementException;
use ZtdQuery\Platform\MySql\Rewrite\Analysis\SessionCatalog;
use ZtdQuery\Platform\MySql\Rewrite\MySqlQueryGuard;
use ZtdQuery\Platform\MySql\Rewrite\StatementRewriter;
use ZtdQuery\Platform\MySql\Schema\MySqlColumnTypeMapper;
use ZtdQuery\Platform\MySql\Schema\MySqlSchemaParser;
use ZtdQuery\Platform\MySql\Shadow\Mutation\Table\AlterTableMutation;
use ZtdQuery\Platform\MySql\Shadow\MySqlMutationResolver;
use ZtdQuery\Platform\MySql\Sql\Analysis\MySqlStatementAnalyzer;
use ZtdQuery\Platform\MySql\Sql\Value\ColumnStorage;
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

    public function testRewriteStatementRefusesADeleteTargetNamingNoTableOfItsFromClause(): void
    {
        $analyzer = new MySqlStatementAnalyzer();
        $store = new ShadowStore();
        $registry = new TableDefinitionRegistry();
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE other (id INT)');
        self::assertNotNull($definition);
        $registry->register('other', $definition);
        $rewriter = new StatementRewriter($analyzer, new MySqlQueryGuard($analyzer), new MySqlMutationResolver($store, $registry, $analyzer), $registry, $store, new ViewDefinitionSet(), new ShadowIdentityAllocator(), new MySqlCastRenderer());

        try {
            $rewriter->rewriteStatement('DELETE x FROM other', 'DELETE x FROM other');
            self::fail('The statement was not refused.');
        } catch (InvalidStatementException $refusal) {
            self::assertSame('unknown_delete_target', $refusal->getReason());
            self::assertSame("Unknown table 'x' in MULTI DELETE", $refusal->databaseError()?->message);
        }
    }

    public function testRewriteStatementRefusesADeleteTargetNamingNoTableInASessionThatKnowsNoRelation(): void
    {
        $analyzer = new MySqlStatementAnalyzer();
        $store = new ShadowStore();
        $registry = new TableDefinitionRegistry();
        $rewriter = new StatementRewriter($analyzer, new MySqlQueryGuard($analyzer), new MySqlMutationResolver($store, $registry, $analyzer), $registry, $store, new ViewDefinitionSet(), new ShadowIdentityAllocator(), new MySqlCastRenderer());

        try {
            $rewriter->rewriteStatement('DELETE x FROM other', 'DELETE x FROM other');
            self::fail('The statement was not refused.');
        } catch (InvalidStatementException $refusal) {
            self::assertSame('unknown_delete_target', $refusal->getReason());
            self::assertSame("Unknown table 'x' in MULTI DELETE", $refusal->databaseError()?->message);
        }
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

        self::assertStringContainsString((new ColumnStorage(new MySqlCastRenderer()))->assign("'Bob'", 'name', (new MySqlColumnTypeMapper())->map('VARCHAR(20)')) . ' AS `name`', $select->select);
        self::assertStringContainsString((new ColumnStorage(new MySqlCastRenderer()))->assign('2', 'id', (new MySqlColumnTypeMapper())->map('INT')) . ' AS `id`', $select->select);
    }

    /**
     * @param array{string|null, string|null, int} $expected
     */
    #[TestWith(['numbered', ['numbered', 'id', 1]])]
    #[TestWith(['keyed', [null, null, 0]])]
    public function testGeneratedKeysAnswersTheAutoIncrementColumnAnInsertWrites(string $table, array $expected): void
    {
        $analyzer = new MySqlStatementAnalyzer();
        $store = new ShadowStore();
        $registry = new TableDefinitionRegistry();
        $numbered = (new MySqlSchemaParser())->parse('CREATE TABLE numbered (id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(20))');
        $keyed = (new MySqlSchemaParser())->parse('CREATE TABLE keyed (id INT PRIMARY KEY)');
        self::assertNotNull($numbered);
        self::assertNotNull($keyed);
        $registry->register('numbered', $numbered);
        $registry->register('keyed', $keyed);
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
        $statement = $analyzer->analyze("INSERT INTO $table (id) VALUES (1)", (new SessionCatalog($analyzer, $registry, $store, new ViewDefinitionSet()))->context());
        self::assertNotNull($statement);
        $clause = $statement->writeClauses()[0] ?? null;
        self::assertInstanceOf(InsertClause::class, $clause);
        [$relations] = $rewriter->shadowed($statement);

        $keys = $rewriter->generatedKeys($relations, $clause);

        self::assertSame($expected, [$keys->table, $keys->column, $keys->listed]);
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
        self::assertStringEndsWith('SELECT `id` AS `id` FROM `users` ORDER BY `users`.`id`', $plan->sql());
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
        self::assertStringContainsString((new ColumnStorage(new MySqlCastRenderer()))->assign('1', 'id', (new MySqlColumnTypeMapper())->map('INT')) . ' AS `id`', $plan->sql());
    }

    /**
     * @return iterable<string, array{string, string, string, string}>
     */
    public static function providerLenient(): iterable
    {
        yield 'IGNORE in strict mode' => ['STRICT_TRANS_TABLES,NO_ZERO_DATE,strict_all_tables', 'INSERT IGNORE INTO users VALUES (1)', 'SELECT 1 AS `id` UNION ALL SELECT 2 AS `id`', "SELECT /*+ SET_VAR(sql_mode = 'NO_ZERO_DATE') */ 1 AS `id` UNION ALL SELECT 2 AS `id`"];
        yield 'IGNORE in strict mode alone' => ['STRICT_TRANS_TABLES', 'UPDATE IGNORE users SET id = 1', 'SELECT 1 AS `id`', "SELECT /*+ SET_VAR(sql_mode = '') */ 1 AS `id`"];
        yield 'no IGNORE' => ['STRICT_TRANS_TABLES', 'INSERT INTO users VALUES (1)', 'SELECT 1 AS `id`', 'SELECT 1 AS `id`'];
        yield 'IGNORE outside strict mode' => ['NO_ZERO_DATE', 'UPDATE IGNORE users SET id = 1', 'SELECT 1 AS `id`', 'SELECT 1 AS `id`'];
        yield 'a select that does not begin with SELECT' => ['STRICT_TRANS_TABLES', 'INSERT IGNORE INTO users VALUES (1)', '(SELECT 1 AS `id`)', '(SELECT 1 AS `id`)'];
    }

    #[DataProvider('providerLenient')]
    public function testLenient(string $sqlMode, string $sql, string $select, string $expected): void
    {
        $analyzer = new MySqlStatementAnalyzer(null, null, null, $sqlMode);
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
        $statement = $analyzer->analyze($sql);
        self::assertNotNull($statement);

        self::assertSame($expected, $rewriter->lenient($select, $statement));
    }

    public function testStorage(): void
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
        $type = (new MySqlColumnTypeMapper())->map('INT');

        self::assertSame(
            (new ColumnStorage(new MySqlCastRenderer()))->assign("'1.6'", 'n', $type),
            $rewriter->storage()->assign("'1.6'", 'n', $type),
        );
    }

    #[TestWith(['', true])]
    #[TestWith(['STRICT_TRANS_TABLES,NO_AUTO_VALUE_ON_ZERO', false])]
    #[TestWith(['strict_trans_tables, no_auto_value_on_zero', false])]
    public function testZeroGeneratesUnlessTheSessionSetsNoAutoValueOnZero(string $sqlMode, bool $expected): void
    {
        $analyzer = new MySqlStatementAnalyzer(sqlMode: $sqlMode);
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

        self::assertSame($expected, $rewriter->zeroGenerates());
    }

    #[TestWith(['', 'INSERT INTO t (id) VALUES (1)', true])]
    #[TestWith(['STRICT_TRANS_TABLES', 'INSERT INTO t (id) VALUES (1)', false])]
    #[TestWith(['strict_all_tables', 'INSERT INTO t (id) VALUES (1)', false])]
    #[TestWith(['STRICT_TRANS_TABLES', 'INSERT IGNORE INTO t (id) VALUES (1)', true])]
    public function testFillsMissingOutsideStrictModeAndWithIgnore(string $sqlMode, string $sql, bool $expected): void
    {
        $analyzer = new MySqlStatementAnalyzer(sqlMode: $sqlMode);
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
        $statement = $analyzer->analyze($sql);
        self::assertNotNull($statement);

        self::assertSame($expected, $rewriter->fillsMissing($statement));
    }
}
