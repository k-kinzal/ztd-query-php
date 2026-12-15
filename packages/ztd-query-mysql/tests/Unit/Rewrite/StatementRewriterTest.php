<?php

declare(strict_types=1);

namespace Tests\Unit\Rewrite;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use SqlSemantics\Clause\InsertClause;
use SqlSemantics\Platform\MySql\Statement;
use ZtdQuery\Exception\InvalidStatementException;
use ZtdQuery\Exception\TableAlreadyExistsException;
use ZtdQuery\Exception\UnsupportedSqlException;
use ZtdQuery\Platform\MySql\Rewrite\Analysis\SessionCatalog;
use ZtdQuery\Platform\MySql\Rewrite\Analysis\StatementValidator;
use ZtdQuery\Platform\MySql\Rewrite\Context\TableContextBuilder;
use ZtdQuery\Platform\MySql\Rewrite\MySqlQueryGuard;
use ZtdQuery\Platform\MySql\Rewrite\Shadow\ShadowRelations;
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
#[UsesClass(\ZtdQuery\Platform\MySql\Shadow\Write\ImplicitDefaults::class)]
#[UsesClass(\ZtdQuery\Platform\MySql\Shadow\Write\MySqlNotNullRequirement::class)]
#[UsesClass(\ZtdQuery\Platform\MySql\Shadow\Write\MySqlRowCounting::class)]
#[UsesClass(\ZtdQuery\Platform\MySql\Shadow\Write\MySqlWritePolicy::class)]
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

    #[TestWith(['8.0.44', 'OK'])]
    #[TestWith(['9.1.0', "1824 Failed to open the referenced table 'nope'"])]
    public function testDdlChecksACreateTableAsTheServerReleaseDoesBeforeItPlansIt(string $version, string $expected): void
    {
        $analyzer = new MySqlStatementAnalyzer($version);
        $store = new ShadowStore();
        $registry = new TableDefinitionRegistry();
        $rewriter = new StatementRewriter($analyzer, new MySqlQueryGuard($analyzer), new MySqlMutationResolver($store, $registry, $analyzer), $registry, $store, new ViewDefinitionSet(), new ShadowIdentityAllocator(), new MySqlCastRenderer());
        $context = (new SessionCatalog($analyzer, $registry, $store, new ViewDefinitionSet()))->context();
        $sql = 'CREATE TABLE t (a INT REFERENCES nope (id))';
        $statement = $analyzer->analyze($sql, $context);
        self::assertNotNull($statement);

        try {
            $plan = $rewriter->ddl($statement, new StatementValidator(), $context, $sql, $sql);
            self::assertSame(QueryKind::DDL_SIMULATED, $plan->kind());
            $outcome = 'OK';
        } catch (InvalidStatementException $refusal) {
            $error = $refusal->databaseError();
            $outcome = $error === null ? $refusal->getReason() : $error->driverErrorCode . ' ' . $error->message;
        }

        self::assertSame($expected, $outcome);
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

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function providerCreateTable(): iterable
    {
        $statements = [
            ['CREATE TABLE _sqlfaker_identifier ( FOREIGN KEY ( _sqlfaker_identifier ) REFERENCES _sqlfaker_identifier ON DELETE RESTRICT )', "unknown_column Key column '_sqlfaker_identifier' doesn't exist in table.", '4028 A table must have at least one visible column.'],
            ['CREATE TABLE t (a INT, KEY k (a), KEY k (x))', "1061 Duplicate key name 'k'", "1061 Duplicate key name 'k'"],
            ['CREATE TABLE t (a INT, b INT, CONSTRAINT k FOREIGN KEY (a) REFERENCES items (id), CONSTRAINT k2 FOREIGN KEY (a) REFERENCES items (id), KEY k2 (b))', "1061 Duplicate key name 'k2'", "1061 Duplicate key name 'k2'"],
            ['CREATE TABLE t (a INT, FOREIGN KEY (a) REFERENCES items)', "1239 Incorrect foreign key definition for 'foreign key without name': Key reference and table reference don't match", 'OK'],
            ['CREATE TABLE t (a INT REFERENCES nope (id))', 'OK', "1824 Failed to open the referenced table 'nope'"],
            ['CREATE TABLE t (a INT, CHECK (x > 0), b INT CHECK (a > 0))', "3813 Column check constraint 't_chk_2' references other column.", "3813 Column check constraint 't_chk_2' references other column."],
            ['CREATE TABLE t (a INT, CONSTRAINT c CHECK (a > 0), CONSTRAINT c CHECK (a > 1), b INT AS (x))', "3822 Duplicate check constraint name 'c'.", "3822 Duplicate check constraint name 'c'."],
            ['CREATE TABLE IF NOT EXISTS items (a INT, KEY k (a), KEY k (a))', 'OK', 'OK'],
            ['CREATE TABLE IF NOT EXISTS items (a INT, CHECK (x > 0))', "3820 Check constraint 'items_chk_1' refers to non-existing column 'x'.", "3820 Check constraint 'items_chk_1' refers to non-existing column 'x'."],
        ];
        foreach ($statements as [$sql, $late, $early]) {
            foreach (['8.0.44' => $late, '8.4.7' => $late, '9.1.0' => $early] as $version => $expected) {
                yield "{$version}: {$sql}" => [$version, $sql, $expected];
            }
        }
    }

    #[DataProvider('providerCreateTable')]
    public function testRewriteStatementRefusesACreateTableAtTheErrorTheServerReleaseReportsFirst(string $version, string $sql, string $expected): void
    {
        $analyzer = new MySqlStatementAnalyzer($version);
        $store = new ShadowStore();
        $registry = new TableDefinitionRegistry();
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE items (id INTEGER PRIMARY KEY NOT NULL, value INTEGER, label VARCHAR(80))');
        self::assertNotNull($definition);
        $registry->register('items', $definition);
        $rewriter = new StatementRewriter($analyzer, new MySqlQueryGuard($analyzer), new MySqlMutationResolver($store, $registry, $analyzer), $registry, $store, new ViewDefinitionSet(), new ShadowIdentityAllocator(), new MySqlCastRenderer());

        try {
            $rewriter->rewriteStatement($sql, $sql);
            $outcome = 'OK';
        } catch (InvalidStatementException $refusal) {
            $error = $refusal->databaseError();
            $outcome = $error === null ? $refusal->getReason() . ' ' . substr($refusal->getMessage(), strlen('ZTD Invalid Statement: ')) : $error->driverErrorCode . ' ' . $error->message;
        } catch (UnsupportedSqlException) {
            $outcome = 'unsupported';
        } catch (RuntimeException $refusal) {
            $outcome = $refusal instanceof TableAlreadyExistsException ? 'exists' : $refusal::class;
        }

        self::assertSame($expected, $outcome);
    }

    /**
     * @param list<string>|null $columns
     */
    #[TestWith(['CREATE TABLE t (a INT) AS SELECT 1 AS a, items.* FROM items', ['a', 'id', 'value']])]
    #[TestWith(['CREATE TABLE t AS SELECT 1', ['1']])]
    #[TestWith(['CREATE TABLE t (a INT)', null])]
    public function testQueryColumnsAnswersTheColumnsOfTheQueryOfCreateTableAsSelect(string $sql, ?array $columns): void
    {
        $analyzer = new MySqlStatementAnalyzer('8.4.7');
        $store = new ShadowStore();
        $registry = new TableDefinitionRegistry();
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE items (id INT PRIMARY KEY, value INT)');
        self::assertNotNull($definition);
        $registry->register('items', $definition);
        $rewriter = new StatementRewriter($analyzer, new MySqlQueryGuard($analyzer), new MySqlMutationResolver($store, $registry, $analyzer), $registry, $store, new ViewDefinitionSet(), new ShadowIdentityAllocator(), new MySqlCastRenderer());
        $context = (new SessionCatalog($analyzer, $registry, $store, new ViewDefinitionSet()))->context();
        $statement = $analyzer->analyze($sql, $context);
        self::assertNotNull($statement);

        self::assertSame($columns, $rewriter->queryColumns($statement, $context));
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

    /**
     * @param array{bool, bool, bool} $expected
     */
    #[TestWith(['', 'INSERT INTO t (id) VALUES (1)', [false, false, true]])]
    #[TestWith(['STRICT_TRANS_TABLES', 'INSERT INTO t (id) VALUES (1)', [true, false, true]])]
    #[TestWith(['strict_all_tables', 'INSERT INTO t (id) VALUES (1), (2)', [true, false, false]])]
    #[TestWith(['STRICT_TRANS_TABLES', 'INSERT IGNORE INTO t (id) VALUES (1)', [true, true, true]])]
    #[TestWith(['', 'INSERT INTO t SET id = 1', [false, false, true]])]
    #[TestWith(['', 'INSERT INTO t (id) SELECT 1', [false, false, false]])]
    #[TestWith(['', 'REPLACE INTO t (id) VALUES (1), (2)', [false, false, false]])]
    public function testImplicitDefaultsReadsStrictModeIgnoreAndWhetherTheStatementWritesASingleRow(string $sqlMode, string $sql, array $expected): void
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
        $insert = $statement->writeClauses()[0] ?? null;
        self::assertInstanceOf(InsertClause::class, $insert);

        $rule = $rewriter->implicitDefaults($statement, $insert);

        self::assertSame($expected, [$rule->strict, $rule->ignore, $rule->singleRow]);
    }

    public function testProposalColumnsAreTheNotNullColumnsWithoutADefaultOfTheTable(): void
    {
        $analyzer = new MySqlStatementAnalyzer();
        $store = new ShadowStore();
        $registry = new TableDefinitionRegistry();
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE t (id INT AUTO_INCREMENT PRIMARY KEY, a INT NOT NULL, b INT NOT NULL DEFAULT 1, c INT)');
        self::assertNotNull($definition);
        $registry->register('t', $definition);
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
        $statement = $analyzer->analyze('INSERT INTO t (a) VALUES (1)');
        self::assertNotNull($statement);
        $insert = $statement->writeClauses()[0] ?? null;
        self::assertInstanceOf(InsertClause::class, $insert);
        $relations = new ShadowRelations(['t' => TableContextBuilder::contextFromDefinition($definition, [])]);

        self::assertSame(['a'], $rewriter->proposalColumns($statement, $relations, $insert)->columns);
    }
}
