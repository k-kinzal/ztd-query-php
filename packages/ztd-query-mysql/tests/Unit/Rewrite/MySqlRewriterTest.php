<?php

declare(strict_types=1);

namespace Tests\Unit\Rewrite;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use ZtdQuery\Exception\InvalidStatementException;
use ZtdQuery\Exception\RemovedTableException;
use ZtdQuery\Exception\UnknownSchemaException;
use ZtdQuery\Exception\UnsupportedSqlException;
use ZtdQuery\Platform\MySql\Rewrite\LoadData\MySqlLoadDataProjector;
use ZtdQuery\Platform\MySql\Rewrite\MySqlRewriter;
use ZtdQuery\Platform\MySql\Schema\MySqlColumnTypeMapper;
use ZtdQuery\Platform\MySql\Schema\MySqlSchemaParser;
use ZtdQuery\Platform\MySql\Schema\View\MySqlViewDefinitionParser;
use ZtdQuery\Platform\MySql\Shadow\Mutation\Table\AlterTableMutation;
use ZtdQuery\Platform\MySql\Sql\Value\ColumnStorage;
use ZtdQuery\Platform\MySql\Sql\Value\MySqlCastRenderer;
use ZtdQuery\Rewrite\QueryKind;
use ZtdQuery\Schema\ResultColumnOrigin;
use ZtdQuery\Schema\TableDefinitionRegistry;
use ZtdQuery\Schema\ViewDefinitionSet;
use ZtdQuery\Shadow\Mutation\Row\DeleteMutation;
use ZtdQuery\Shadow\Mutation\Row\InsertMutation;
use ZtdQuery\Shadow\Mutation\Row\ReplaceMutation;
use ZtdQuery\Shadow\Mutation\Row\UpdateMutation;
use ZtdQuery\Shadow\Mutation\Table\CreateTableAsSelectMutation;
use ZtdQuery\Shadow\Mutation\Table\CreateTableLikeMutation;
use ZtdQuery\Shadow\Mutation\Table\CreateTableMutation;
use ZtdQuery\Shadow\Mutation\Table\DropTableMutation;
use ZtdQuery\Shadow\Mutation\Table\TruncateMutation;
use ZtdQuery\Shadow\Row\GeneratedKeys;
use ZtdQuery\Shadow\ShadowStore;
use ZtdQuery\Shadow\ShadowTableState;

#[UsesClass(\ZtdQuery\Platform\MySql\Rewrite\LoadData\InputFile::class)]
#[UsesClass(\ZtdQuery\Platform\MySql\Rewrite\LoadData\InputFormat::class)]
#[UsesClass(\ZtdQuery\Platform\MySql\Rewrite\LoadData\RecordParser::class)]


#[UsesClass(\ZtdQuery\Platform\MySql\Sql\Value\CastTypeResolver::class)]
#[UsesClass(\ZtdQuery\Platform\MySql\Sql\Value\ScalarExpression::class)]
#[UsesClass(\ZtdQuery\Platform\MySql\Sql\Value\StringCoercion::class)]
#[CoversClass(MySqlRewriter::class)]
#[UsesClass(\ZtdQuery\Platform\MySql\Rewrite\Analysis\SessionDatabase::class)]
#[UsesClass(\ZtdQuery\Platform\MySql\Schema\MySqlSchemaReflector::class)]
#[UsesClass(MySqlColumnTypeMapper::class)]
#[UsesClass(MySqlLoadDataProjector::class)]
#[UsesClass(MySqlSchemaParser::class)]
#[UsesClass(\ZtdQuery\Platform\MySql\Sql\Transaction\MySqlTransactionStatementParser::class)]
#[UsesClass(AlterTableMutation::class)]
#[UsesClass(MySqlCastRenderer::class)]
#[UsesClass(\ZtdQuery\Platform\MySql\Sql\MySqlIdentifierQuoter::class)]
#[UsesClass(\ZtdQuery\Platform\MySql\Sql\Value\MySqlValueRenderer::class)]
#[UsesClass(MySqlViewDefinitionParser::class)]
#[UsesClass(\ZtdQuery\Platform\MySql\Rewrite\GeneratedColumn\MySqlGeneratedColumnProjector::class)]
#[CoversClass(\ZtdQuery\Platform\MySql\Rewrite\StatementRewriter::class)]
#[UsesClass(\ZtdQuery\Platform\MySql\Rewrite\Analysis\ResultColumnOrigins::class)]
#[UsesClass(ResultColumnOrigin::class)]
#[UsesClass(\ZtdQuery\Rewrite\FirstBrokenCheckSelect::class)]
#[UsesClass(\ZtdQuery\Schema\CheckConstraint::class)]
#[UsesClass(\ZtdQuery\Exception\Constraint\CheckViolationException::class)]
#[UsesClass(\ZtdQuery\Platform\MySql\Rewrite\Error\MySqlErrors::class)]
#[UsesClass(\ZtdQuery\Exception\Database\DatabaseError::class)]
#[UsesClass(\ZtdQuery\Exception\NotNullViolationException::class)]
#[UsesClass(\ZtdQuery\Exception\TableAlreadyExistsException::class)]
#[UsesClass(\ZtdQuery\Platform\MySql\Shadow\Write\ImplicitDefaults::class)]
#[UsesClass(\ZtdQuery\Platform\MySql\Shadow\Write\MySqlNotNullRequirement::class)]
#[UsesClass(\ZtdQuery\Platform\MySql\Shadow\Write\MySqlRowCounting::class)]
#[UsesClass(\ZtdQuery\Platform\MySql\Shadow\Write\MySqlWritePolicy::class)]
final class MySqlRewriterTest extends TestCase
{
    public function testPartitionSelectionUsesRegisteredPartitionMetadata(): void
    {
        $store = new ShadowStore();
        $store->set('events', [
            ['id' => 1, 'event_date' => '2023-06-01'],
            ['id' => 2, 'event_date' => '2024-06-01'],
        ]);
        $registry = new TableDefinitionRegistry();
        $definition = (new MySqlSchemaParser())->parse(
            'CREATE TABLE events (id INT, event_date DATE) '
            . 'PARTITION BY RANGE (YEAR(event_date)) ('
            . 'PARTITION p2023 VALUES LESS THAN (2024), '
            . 'PARTITION p2024 VALUES LESS THAN (2025), '
            . 'PARTITION pmax VALUES LESS THAN MAXVALUE)',
        );
        self::assertNotNull($definition);
        $registry->register('events', $definition);

        $schemaParser = new MySqlSchemaParser();
        $rewriter = new MySqlRewriter($store, $registry);

        $sql = $rewriter
            ->rewrite('SELECT id FROM events PARTITION (p2024)')
            ->sql();

        self::assertStringStartsWith('WITH `events` AS', $sql);
        self::assertStringContainsString(
            'FROM (SELECT * FROM events WHERE ((YEAR(event_date)) >= 2024 AND (YEAR(event_date)) < 2025)) AS events',
            $sql,
        );
    }

    public function testPartitionSelectionUsesDefinitionWithoutMaterializedRows(): void
    {
        $registry = new TableDefinitionRegistry();
        $definition = (new MySqlSchemaParser())->parse(
            'CREATE TABLE events (id INT) PARTITION BY RANGE (id) ('
            . 'PARTITION p0 VALUES LESS THAN (10), PARTITION pmax VALUES LESS THAN MAXVALUE)',
        );
        self::assertNotNull($definition);
        $registry->register('events', $definition);

        $store = new ShadowStore();
        $schemaParser = new MySqlSchemaParser();
        $rewriter = new MySqlRewriter($store, $registry);

        $sql = $rewriter
            ->rewrite('SELECT id FROM events PARTITION (p0)')
            ->sql();

        self::assertStringContainsString('FROM (SELECT * FROM events WHERE ((id) IS NULL OR (id) < 10)) AS events', $sql);
    }

    public function testGeneratedExpressionIsPresentBeforeTheFirstShadowWrite(): void
    {
        $store = new ShadowStore();
        $registry = new TableDefinitionRegistry();
        $definition = (new MySqlSchemaParser())->parse(
            'CREATE TABLE orders (qty INT, total INT GENERATED ALWAYS AS (qty * 2) STORED)',
        );
        self::assertNotNull($definition);
        $registry->register('orders', $definition);

        $schemaParser = new MySqlSchemaParser();
        $rewriter = new MySqlRewriter($store, $registry);

        $sql = $rewriter->rewrite('SELECT total FROM orders')->sql();

        self::assertStringContainsString('(qty * 2) AS `total`', $sql);
    }

    #[TestWith(['INSERT INTO events PARTITION (p0) VALUES (20)'])]
    #[TestWith(['REPLACE INTO events PARTITION (p0) VALUES (20)'])]
    #[TestWith(['DELETE FROM events PARTITION (p0)'])]
    #[TestWith(['DELETE FROM events PARTITION (p0) WHERE id > 0'])]
    public function testRewriteRefusesAWriteIntoSelectedPartitions(string $sql): void
    {
        $registry = new TableDefinitionRegistry();
        $definition = (new MySqlSchemaParser())->parse(
            'CREATE TABLE events (id INT) PARTITION BY RANGE (id) ('
            . 'PARTITION p0 VALUES LESS THAN (10), PARTITION pmax VALUES LESS THAN MAXVALUE)',
        );
        self::assertNotNull($definition);
        $registry->register('events', $definition);
        $rewriter = new MySqlRewriter(new ShadowStore(), $registry);

        self::expectException(UnsupportedSqlException::class);

        $rewriter->rewrite($sql);
    }

    public function testRewriteOrderedUpdateOrdersByTheColumnsAsTheyWere(): void
    {
        $registry = new TableDefinitionRegistry();
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE t (id INT PRIMARY KEY, v VARCHAR(20))');
        self::assertNotNull($definition);
        $registry->register('t', $definition);
        $rewriter = new MySqlRewriter(new ShadowStore(), $registry);

        $sql = $rewriter->rewrite('UPDATE t SET id = 30 ORDER BY id DESC LIMIT 1')->sql();

        self::assertStringEndsWith(
            'SELECT ' . (new ColumnStorage(new MySqlCastRenderer()))->assign('30', 'id', (new MySqlColumnTypeMapper())->map('INT')) . ' AS `id`, `t`.`v`, `t`.`id` AS `__ztd_original_id` FROM (SELECT * FROM t ORDER BY id DESC LIMIT 1) AS `t`',
            $sql,
        );
    }

    public function testRewriteInsertOfARollupQueryNamesItsColumnsOutsideTheQuery(): void
    {
        $registry = new TableDefinitionRegistry();
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE totals (region VARCHAR(20), amount INT)');
        self::assertNotNull($definition);
        $registry->register('totals', $definition);
        $sales = (new MySqlSchemaParser())->parse('CREATE TABLE sales (region VARCHAR(20), amount INT)');
        self::assertNotNull($sales);
        $registry->register('sales', $sales);
        $rewriter = new MySqlRewriter(new ShadowStore(), $registry);

        $sql = $rewriter->rewrite('INSERT INTO totals SELECT region, SUM(amount) FROM sales GROUP BY region WITH ROLLUP')->sql();

        self::assertStringContainsString(
            '`__ztd_insert_source` (`__ztd_insert_0`, `__ztd_insert_1`) AS (SELECT * FROM (SELECT region, SUM(amount) FROM sales GROUP BY region WITH ROLLUP) AS `__ztd_insert_query`)',
            $sql,
        );
    }

    #[TestWith(['UPDATE t SET v = (SELECT MAX(x) FROM nosuch)'])]
    #[TestWith(['DELETE FROM t WHERE id IN (SELECT id FROM nosuch)'])]
    #[TestWith(['INSERT INTO t SELECT a, b FROM nosuch'])]
    public function testRewriteSimulatesAWriteToAKnownTableThatReadsAnUnknownOne(string $sql): void
    {
        $registry = new TableDefinitionRegistry();
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE t (id INT PRIMARY KEY, v INT)');
        self::assertNotNull($definition);
        $registry->register('t', $definition);
        $rewriter = new MySqlRewriter(new ShadowStore(), $registry);

        $plan = $rewriter->rewrite($sql);

        self::assertSame(QueryKind::WRITE_SIMULATED, $plan->kind());
        self::assertNotNull($plan->mutation());
        self::assertStringContainsString('nosuch', $plan->sql());
    }

    #[TestWith(['INSERT INTO nosuch (a, b) VALUES (1, 2), (3, 4)'])]
    #[TestWith(['INSERT INTO nosuch VALUES (1)'])]
    #[TestWith(['INSERT INTO nosuch SET a = 1'])]
    #[TestWith(['INSERT INTO nosuch (a) SELECT id FROM t'])]
    #[TestWith(['INSERT INTO nosuch (a) VALUES (1) ON DUPLICATE KEY UPDATE a = 2'])]
    #[TestWith(['INSERT IGNORE INTO nosuch (a) VALUES (1)'])]
    #[TestWith(['REPLACE INTO nosuch (a) VALUES (1)'])]
    #[TestWith(['REPLACE INTO nosuch VALUES (1)'])]
    public function testRewriteRefusesAnInsertIntoAnUnknownTableUnderTheUnknownSchemaPolicy(string $sql): void
    {
        $registry = new TableDefinitionRegistry();
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE t (id INT PRIMARY KEY, v INT)');
        self::assertNotNull($definition);
        $registry->register('t', $definition);
        $rewriter = new MySqlRewriter(new ShadowStore(), $registry);

        $this->expectException(UnknownSchemaException::class);
        $this->expectExceptionMessage('Unknown table: nosuch');

        $rewriter->rewrite($sql);
    }

    #[TestWith(["LOAD DATA INFILE '%s' INTO TABLE t"])]
    #[TestWith(["LOAD DATA LOW_PRIORITY INFILE '%s' INTO TABLE nosuch"])]
    #[TestWith(["LOAD DATA CONCURRENT INFILE '%s' IGNORE INTO TABLE t"])]
    public function testRewriteRefusesALoadWithoutLocalBeforeLookingUpItsTable(string $template): void
    {
        $stream = tmpfile();
        self::assertIsResource($stream);
        self::assertSame(4, fwrite($stream, "1\t2\n"));
        $path = stream_get_meta_data($stream)['uri'] ?? null;
        self::assertIsString($path);
        $registry = new TableDefinitionRegistry();
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE t (id INT PRIMARY KEY, v INT)');
        self::assertNotNull($definition);
        $registry->register('t', $definition);
        $rewriter = new MySqlRewriter(new ShadowStore(), $registry);

        try {
            $rewriter->rewrite(sprintf($template, $path));
            self::fail('A LOAD DATA without LOCAL was simulated.');
        } catch (UnsupportedSqlException $refusal) {
            self::assertSame('LOAD DATA without LOCAL cannot be simulated', $refusal->getCategory());
            self::assertTrue($refusal->isNotSimulated());
        }
    }

    public function testRewriteSimulatesALocalLoadAsTheInsertOfTheClientsFile(): void
    {
        $stream = tmpfile();
        self::assertIsResource($stream);
        self::assertSame(4, fwrite($stream, "1\t2\n"));
        $path = stream_get_meta_data($stream)['uri'] ?? null;
        self::assertIsString($path);
        $registry = new TableDefinitionRegistry();
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE t (id INT PRIMARY KEY, v INT)');
        self::assertNotNull($definition);
        $registry->register('t', $definition);
        $rewriter = new MySqlRewriter(new ShadowStore(), $registry);

        $plan = $rewriter->rewrite(sprintf("LOAD DATA LOCAL INFILE '%s' INTO TABLE t", $path));

        self::assertSame(QueryKind::WRITE_SIMULATED, $plan->kind());
        self::assertInstanceOf(InsertMutation::class, $plan->mutation());
        self::assertSame('t', $plan->mutation()->tableName());
    }

    #[TestWith(['SELECT * FROM t', 't'])]
    #[TestWith(['SELECT * FROM T', 'T'])]
    #[TestWith(['SELECT * FROM test.t', 't'])]
    #[TestWith(['SELECT k.id FROM k JOIN t ON t.id = k.id', 't'])]
    #[TestWith(['INSERT INTO t (id, v) VALUES (1, 2)', 't'])]
    #[TestWith(['INSERT INTO k SELECT id FROM t', 't'])]
    #[TestWith(['UPDATE t SET v = 1', 't'])]
    #[TestWith(['DELETE FROM t', 't'])]
    #[TestWith(['TRUNCATE TABLE t', 't'])]
    public function testRewriteRefusesATableTheSessionDroppedAsMySqlRefusesAMissingTable(string $sql, string $table): void
    {
        $registry = new TableDefinitionRegistry();
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE t (id INT PRIMARY KEY, v INT)');
        self::assertNotNull($definition);
        $registry->register('t', $definition);
        $kept = (new MySqlSchemaParser())->parse('CREATE TABLE k (id INT PRIMARY KEY)');
        self::assertNotNull($kept);
        $registry->register('k', $kept);
        $registry->markRemoved('t');
        $rewriter = new MySqlRewriter(new ShadowStore(), $registry, null, new \ZtdQuery\Platform\MySql\Sql\Analysis\MySqlStatementAnalyzer(null, null, 'test'));

        $this->expectException(RemovedTableException::class);
        $this->expectExceptionMessage(sprintf("Table 'test.%s' doesn't exist", $table));

        $rewriter->rewrite($sql);
    }

    public function testRewriteReadsATableCreatedAgainAfterItWasDropped(): void
    {
        $registry = new TableDefinitionRegistry();
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE t (id INT PRIMARY KEY, v INT)');
        self::assertNotNull($definition);
        $registry->register('t', $definition);
        $registry->markRemoved('t');
        $registry->register('t', $definition);
        $rewriter = new MySqlRewriter(new ShadowStore(), $registry);

        $plan = $rewriter->rewrite('SELECT * FROM t');

        self::assertSame(QueryKind::READ, $plan->kind());
    }

    public function testRewriteReadTellsTheSessionTableColumnEachResultColumnReads(): void
    {
        $registry = new TableDefinitionRegistry();
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE t (id INT PRIMARY KEY, v INT)');
        self::assertNotNull($definition);
        $registry->register('t', $definition);
        $rewriter = new MySqlRewriter(new ShadowStore(), $registry);

        $plan = $rewriter->rewrite('SELECT v AS value, id + 1 FROM t');

        self::assertEquals([new ResultColumnOrigin(null, 't', 'v'), null], $plan->resultColumns());
    }

    /**
     * @param array{string|null, string|null, int} $expected
     */
    #[TestWith(['INSERT INTO t (v) VALUES (5), (6)', ['t', 'id', 2]])]
    #[TestWith(['REPLACE INTO t (id, v) VALUES (?, 5)', ['t', 'id', 1]])]
    #[TestWith(['INSERT INTO t SET v = 1', ['t', 'id', 1]])]
    #[TestWith(['INSERT INTO t (v) SELECT 1', ['t', 'id', 0]])]
    #[TestWith(['UPDATE t SET v = 1', [null, null, 0]])]
    #[TestWith(['INSERT INTO k (id) VALUES (1)', [null, null, 0]])]
    public function testRewriteTellsTheAutoIncrementColumnWhoseKeysAnInsertsRowsTell(string $sql, array $expected): void
    {
        $registry = new TableDefinitionRegistry();
        $numbered = (new MySqlSchemaParser())->parse('CREATE TABLE t (id INT AUTO_INCREMENT PRIMARY KEY, v INT)');
        $keyed = (new MySqlSchemaParser())->parse('CREATE TABLE k (id INT PRIMARY KEY)');
        self::assertNotNull($numbered);
        self::assertNotNull($keyed);
        $registry->register('t', $numbered);
        $registry->register('k', $keyed);
        $keys = (new MySqlRewriter(new ShadowStore(), $registry))->rewrite($sql)->generatedKeys();

        self::assertSame($expected, [$keys->table, $keys->column, $keys->listed]);
    }

    public function testRewriteRefusesAnAssignmentOfAColumnTheWrittenTableDoesNotHave(): void
    {
        $registry = new TableDefinitionRegistry();
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE t (id INT PRIMARY KEY, v INT)');
        self::assertNotNull($definition);
        $registry->register('t', $definition);
        $rewriter = new MySqlRewriter(new ShadowStore(), $registry);

        $this->expectException(UnsupportedSqlException::class);

        $rewriter->rewrite('UPDATE t JOIN nosuch ON 1 SET v = 2, w = 3');
    }

    #[TestWith(['CREATE TABLE users LIKE users', 'duplicate_alias', "Not unique table/alias: 'users'."])]
    #[TestWith(['CREATE TEMPORARY TABLE users LIKE users', 'duplicate_alias', "Not unique table/alias: 'users'."])]
    #[TestWith(['CREATE TABLE IF NOT EXISTS users LIKE users', 'duplicate_alias', "Not unique table/alias: 'users'."])]
    #[TestWith(['CREATE TABLE missing LIKE missing', 'duplicate_alias', "Not unique table/alias: 'missing'."])]
    #[TestWith(['WITH RECURSIVE users AS (TABLE users) DELETE FROM users', 'invalid_recursion', "Recursive Common Table Expression 'users' should contain a UNION."])]
    #[TestWith(['WITH RECURSIVE _x AS (TABLE _x) DELETE FROM _x', 'invalid_recursion', "Recursive Common Table Expression '_x' should contain a UNION."])]
    #[TestWith(['WITH RECURSIVE r AS (SELECT id FROM r) UPDATE users JOIN r ON 1 SET users.id = 2', 'invalid_recursion', "Recursive Common Table Expression 'r' should contain a UNION."])]
    public function testRewriteRefusesAStatementForTheReasonMySqlGivesFirst(string $sql, string $reason, string $detail): void
    {
        $registry = new TableDefinitionRegistry();
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE users (id INT PRIMARY KEY, name VARCHAR(255))');
        self::assertNotNull($definition);
        $registry->register('users', $definition);
        $rewriter = new MySqlRewriter(new ShadowStore(), $registry);

        $this->expectExceptionObject(new InvalidStatementException($sql, $reason, $detail));

        $rewriter->rewrite($sql);
    }

    public function testRewriteRefusesACreateTableLikeOfAMissingTableBeforeATargetThatExists(): void
    {
        $registry = new TableDefinitionRegistry();
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE users (id INT PRIMARY KEY, name VARCHAR(255))');
        self::assertNotNull($definition);
        $registry->register('users', $definition);
        $rewriter = new MySqlRewriter(new ShadowStore(), $registry);

        $this->expectExceptionObject(new UnknownSchemaException('CREATE TABLE users LIKE missing', 'missing', 'table'));

        $rewriter->rewrite('CREATE TABLE users LIKE missing');
    }

    public function testRewriteSimulatesAJoinedUpdateWhoseAssignmentsNameColumnsOfTheWrittenTable(): void
    {
        $registry = new TableDefinitionRegistry();
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE t (id INT PRIMARY KEY, v INT)');
        self::assertNotNull($definition);
        $registry->register('t', $definition);
        $rewriter = new MySqlRewriter(new ShadowStore(), $registry);

        $plan = $rewriter->rewrite('UPDATE t JOIN nosuch ON nosuch.id = t.id SET v = 2');

        self::assertSame(QueryKind::WRITE_SIMULATED, $plan->kind());
        self::assertStringEndsWith('SELECT ' . (new ColumnStorage(new MySqlCastRenderer()))->assign('2', 'v', (new MySqlColumnTypeMapper())->map('INT')) . ' AS `v`, `t`.`id`, `t`.`id` AS `__ztd_original_id` FROM t JOIN nosuch ON nosuch.id = t.id', $plan->sql());
    }

    #[TestWith(['SELECT app.users.id FROM app.users', QueryKind::READ])]
    #[TestWith(['SELECT id FROM app.users WHERE app.users.v = 1', QueryKind::READ])]
    #[TestWith(['INSERT INTO app.users VALUES (1, 2)', QueryKind::WRITE_SIMULATED])]
    #[TestWith(['UPDATE app.users SET v = 3', QueryKind::WRITE_SIMULATED])]
    #[TestWith(['DELETE FROM app.users WHERE id = 1', QueryKind::WRITE_SIMULATED])]
    public function testRewriteReadsADatabaseQualifiedTableAsTheSessionsOneWithoutACurrentDatabase(string $sql, QueryKind $kind): void
    {
        $registry = new TableDefinitionRegistry();
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE users (id INT PRIMARY KEY, v INT)');
        self::assertNotNull($definition);
        $registry->register('users', $definition);
        $rewriter = new MySqlRewriter(new ShadowStore(), $registry);

        $plan = $rewriter->rewrite($sql);

        self::assertSame($kind, $plan->kind());
        self::assertStringStartsWith('WITH `users` AS', $plan->sql());
        self::assertStringNotContainsString('app.', $plan->sql());
    }

    public function testRewriteRefusesATableOfAnotherDatabaseThanTheCurrentOne(): void
    {
        $registry = new TableDefinitionRegistry();
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE users (id INT PRIMARY KEY, v INT)');
        self::assertNotNull($definition);
        $registry->register('users', $definition);
        $rewriter = new MySqlRewriter(new ShadowStore(), $registry, null, new \ZtdQuery\Platform\MySql\Sql\Analysis\MySqlStatementAnalyzer(null, null, 'test'));

        $this->expectException(UnknownSchemaException::class);

        $rewriter->rewrite('SELECT id FROM app.users');
    }

    public function testRewriteRefusesAnInsertIntoATableOfAnotherDatabaseThanTheCurrentOne(): void
    {
        $registry = new TableDefinitionRegistry();
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE users (id INT PRIMARY KEY, v INT)');
        self::assertNotNull($definition);
        $registry->register('users', $definition);
        $rewriter = new MySqlRewriter(new ShadowStore(), $registry, null, new \ZtdQuery\Platform\MySql\Sql\Analysis\MySqlStatementAnalyzer(null, null, 'test'));

        $this->expectException(UnknownSchemaException::class);

        $rewriter->rewrite('INSERT INTO other.users (id, v) VALUES (1, 2)');
    }

    public function testRewriteReadsTheTablesOfTheDatabaseUseSwitchedTo(): void
    {
        $analyzer = new \ZtdQuery\Platform\MySql\Sql\Analysis\MySqlStatementAnalyzer('8.0.44', null, 'a');
        $connection = new \Tests\Fake\FakeMySqlServer('a', ['a' => ['contacts'], 'b' => ['contacts']]);
        $store = new ShadowStore();
        $registry = new TableDefinitionRegistry();
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE contacts (id INT PRIMARY KEY, name VARCHAR(30) NOT NULL)');
        self::assertNotNull($definition);
        $registry->register('contacts', $definition);
        $store->set('contacts', [['id' => 1, 'name' => 'tenant-a']]);
        $rewriter = new MySqlRewriter($store, $registry, null, $analyzer, null, new \ZtdQuery\Platform\MySql\Schema\MySqlSchemaReflector($connection, $analyzer));

        $use = $rewriter->rewrite('USE b');
        $connection->database = 'b';
        $inB = $rewriter->rewrite('SELECT name FROM contacts')->sql();
        $rewriter->rewrite('USE a');
        $connection->database = 'a';
        $inA = $rewriter->rewrite('SELECT name FROM contacts')->sql();

        self::assertSame(QueryKind::READ, $use->kind());
        self::assertSame('USE b', $use->sql());
        self::assertStringNotContainsString('tenant-a', $inB);
        self::assertStringContainsString('tenant-a', $inA);
    }

    public function testCurrentDatabaseChangedMakesTheRewriterFollowADatabaseTheClientSwitchedOutsideSql(): void
    {
        $analyzer = new \ZtdQuery\Platform\MySql\Sql\Analysis\MySqlStatementAnalyzer('8.0.44', null, 'a');
        $connection = new \Tests\Fake\FakeMySqlServer('a', ['b' => ['contacts']]);
        $store = new ShadowStore();
        $store->set('contacts', [['id' => 1, 'name' => 'tenant-a']]);
        $rewriter = new MySqlRewriter($store, new TableDefinitionRegistry(), null, $analyzer, null, new \ZtdQuery\Platform\MySql\Schema\MySqlSchemaReflector($connection, $analyzer));

        $connection->database = 'b';
        $rewriter->currentDatabaseChanged();
        $sql = $rewriter->rewrite('SELECT name FROM contacts')->sql();

        self::assertSame('b', $analyzer->database());
        self::assertStringNotContainsString('tenant-a', $sql);
    }

    public function testRewriteRefusesATableOfADatabaseTheSessionSwitchedFrom(): void
    {
        $analyzer = new \ZtdQuery\Platform\MySql\Sql\Analysis\MySqlStatementAnalyzer('8.0.44', null, 'a');
        $connection = new \Tests\Fake\FakeMySqlServer('a', ['b' => ['contacts']]);
        $store = new ShadowStore();
        $store->set('contacts', [['id' => 1, 'name' => 'tenant-a']]);
        $rewriter = new MySqlRewriter($store, new TableDefinitionRegistry(), null, $analyzer, null, new \ZtdQuery\Platform\MySql\Schema\MySqlSchemaReflector($connection, $analyzer));
        $rewriter->rewrite('USE b');
        $connection->database = 'b';

        $this->expectException(UnsupportedSqlException::class);
        $this->expectExceptionMessage('Table a.contacts of a database other than the current one');
        $rewriter->rewrite('SELECT name FROM a.contacts');
    }

    public function testRewriteMultipleRefusesStatementsAfterUse(): void
    {
        $rewriter = new MySqlRewriter(new ShadowStore(), new TableDefinitionRegistry());
        self::assertSame(2, $rewriter->rewriteMultiple('SELECT 1; USE b')->count());

        $rewriter = new MySqlRewriter(new ShadowStore(), new TableDefinitionRegistry());
        $this->expectException(UnsupportedSqlException::class);
        $this->expectExceptionMessage('USE followed by other statements in one multi-statement');
        $rewriter->rewriteMultiple('USE b; SELECT 1');
    }

    public function testRegisteredViewIsKnownAndMaterialized(): void
    {
        $store = new ShadowStore();
        $registry = new TableDefinitionRegistry();
        $schemaParser = new MySqlSchemaParser();
        $definition = $schemaParser->parse(<<<'SQL'
CREATE TABLE users (
    id INT NOT NULL AUTO_INCREMENT,
    name VARCHAR(255) NOT NULL,
    email VARCHAR(255) NOT NULL,
    PRIMARY KEY (id)
)
SQL);
        self::assertNotNull($definition);
        $registry->register('users', $definition);
        $store->set('users', [['id' => 1, 'name' => 'Alice', 'email' => 'alice@example.com']]);
        $views = new ViewDefinitionSet();
        $views->register('active_users', (new MySqlViewDefinitionParser())->fromQuery('SELECT id FROM app.users'));
        $rewriter = new MySqlRewriter($store, $registry, $views);

        $sql = $rewriter->rewrite('SELECT * FROM active_users')->sql();
        self::assertStringStartsWith('WITH `users` AS', $sql);
        self::assertStringContainsString('`active_users` AS (SELECT id FROM users)', $sql);

        $viewOnlyStore = new ShadowStore();
        $viewOnlyRegistry = new TableDefinitionRegistry();
        $viewOnlyViews = new ViewDefinitionSet();
        $viewOnlyViews->register('constant_view', (new MySqlViewDefinitionParser())->fromQuery('SELECT 1 AS id'));
        $viewOnlyRewriter = new MySqlRewriter($viewOnlyStore, $viewOnlyRegistry, $viewOnlyViews);

        $this->expectException(UnknownSchemaException::class);
        $viewOnlyRewriter->rewrite('SELECT * FROM missing_table');
    }

    public function testDatabaseQualifiedSelectUsesShadowCte(): void
    {
        $store = new ShadowStore();
        $store->set('users', [['id' => 1, 'name' => 'Alice', 'email' => 'alice@example.com']]);
        $registry = new TableDefinitionRegistry();
        $definition = (new MySqlSchemaParser())->parse(<<<'SQL'
CREATE TABLE users (
    id INT NOT NULL AUTO_INCREMENT,
    name VARCHAR(255) NOT NULL,
    email VARCHAR(255) NOT NULL,
    PRIMARY KEY (id)
)
SQL);
        self::assertNotNull($definition);
        $registry->register('users', $definition);

        $schemaParser = new MySqlSchemaParser();
        $rewriter = new MySqlRewriter($store, $registry, null, new \ZtdQuery\Platform\MySql\Sql\Analysis\MySqlStatementAnalyzer(null, null, 'app'));

        $plan = $rewriter->rewrite('SELECT name FROM app.users');

        self::assertStringStartsWith('WITH `users` AS', $plan->sql());
        self::assertStringEndsWith('SELECT name FROM users', $plan->sql());
    }

    public function testExplainPassesThroughUnchanged(): void
    {
        $store = new ShadowStore();
        $registry = new TableDefinitionRegistry();
        $schemaParser = new MySqlSchemaParser();
        $rewriter = new MySqlRewriter($store, $registry);

        $sql = 'EXPLAIN SELECT * FROM users';

        $plan = $rewriter->rewrite($sql);

        self::assertSame(QueryKind::READ, $plan->kind());
        self::assertSame($sql, $plan->sql());
    }

    public function testDescribePassesThroughUnchanged(): void
    {
        $store = new ShadowStore();
        $registry = new TableDefinitionRegistry();
        $schemaParser = new MySqlSchemaParser();
        $rewriter = new MySqlRewriter($store, $registry);

        $sql = 'DESCRIBE users';

        $plan = $rewriter->rewrite($sql);

        self::assertSame(QueryKind::READ, $plan->kind());
        self::assertSame($sql, $plan->sql());
    }

    public function testShowCreateTablePassesThroughUnchanged(): void
    {
        $store = new ShadowStore();
        $registry = new TableDefinitionRegistry();
        $schemaParser = new MySqlSchemaParser();
        $rewriter = new MySqlRewriter($store, $registry);

        $sql = 'SHOW CREATE TABLE users';

        $plan = $rewriter->rewrite($sql);

        self::assertSame(QueryKind::READ, $plan->kind());
        self::assertSame($sql, $plan->sql());
    }

    public function testDerivedTableKeepsNestedPhysicalRelationInShadowScope(): void
    {
        $store = new ShadowStore();
        $store->set('users', [['id' => 1, 'name' => 'Alice', 'email' => 'alice@example.com']]);
        $registry = new TableDefinitionRegistry();
        $definition = (new MySqlSchemaParser())->parse(<<<'SQL'
CREATE TABLE users (
    id INT NOT NULL AUTO_INCREMENT,
    name VARCHAR(255) NOT NULL,
    email VARCHAR(255) NOT NULL,
    PRIMARY KEY (id)
)
SQL);
        self::assertNotNull($definition);
        $registry->register('users', $definition);

        $schemaParser = new MySqlSchemaParser();
        $rewriter = new MySqlRewriter($store, $registry);

        $plan = $rewriter->rewrite('SELECT * FROM (SELECT id, name FROM users) AS selected');

        self::assertStringStartsWith('WITH `users` AS', $plan->sql());
    }

    public function testHashCommentDoesNotCreateAPhantomSelectSource(): void
    {
        $store = new ShadowStore();
        $store->set('users', [['id' => 1, 'name' => 'Alice', 'email' => 'alice@example.com']]);
        $registry = new TableDefinitionRegistry();
        $definition = (new MySqlSchemaParser())->parse(<<<'SQL'
CREATE TABLE users (
    id INT NOT NULL AUTO_INCREMENT,
    name VARCHAR(255) NOT NULL,
    email VARCHAR(255) NOT NULL,
    PRIMARY KEY (id)
)
SQL);
        self::assertNotNull($definition);
        $registry->register('users', $definition);

        $schemaParser = new MySqlSchemaParser();
        $rewriter = new MySqlRewriter($store, $registry);

        $plan = $rewriter->rewrite("# SELECT * FROM unknown_table\nSELECT * FROM users");

        self::assertSame(QueryKind::READ, $plan->kind());
        self::assertStringContainsString('FROM users', $plan->sql());
    }

    public function testCteReferencesAreMatchedCaseInsensitivelyDuringSchemaValidation(): void
    {
        $registry = new TableDefinitionRegistry();
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE known_table (id INT PRIMARY KEY)');
        self::assertNotNull($definition);
        $registry->register('known_table', $definition);

        $store = new ShadowStore();
        $schemaParser = new MySqlSchemaParser();
        $rewriter = new MySqlRewriter($store, $registry);

        $plan = $rewriter->rewrite(
            'WITH users AS (SELECT 1 AS id) SELECT * FROM Users',
        );

        self::assertSame(QueryKind::READ, $plan->kind());
    }

    public function testUnknownTableAfterDeclaredCteIsRejected(): void
    {
        $registry = new TableDefinitionRegistry();
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE known_table (id INT PRIMARY KEY)');
        self::assertNotNull($definition);
        $registry->register('known_table', $definition);

        $this->expectException(UnknownSchemaException::class);
        $this->expectExceptionMessage('missing_table');

        $store = new ShadowStore();
        $schemaParser = new MySqlSchemaParser();
        $rewriter = new MySqlRewriter($store, $registry);

        $rewriter->rewrite(
            'WITH users AS (SELECT 1 AS id) SELECT * FROM Users JOIN missing_table ON TRUE',
        );
    }





















    public function testRewriteReadAddsCte(): void
    {
        $shadowStore = new ShadowStore();
        $shadowStore->set('users', [['id' => 1, 'name' => 'Alice']]);
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();
        $def = $schemaParser->parse('CREATE TABLE users (id INT, name VARCHAR(255))');
        self::assertNotNull($def);
        $registry->register('users', $def);

        $rewriter = new MySqlRewriter($shadowStore, $registry);

        $plan = $rewriter->rewrite('SELECT * FROM users');

        self::assertSame(QueryKind::READ, $plan->kind());
        self::assertStringStartsWith('WITH `users` AS', $plan->sql());
    }

    public function testRewritesSingleSetExpressionsWithoutTreatingThemAsMultipleStatements(): void
    {
        $store = new ShadowStore();
        $registry = new TableDefinitionRegistry();
        $schemaParser = new MySqlSchemaParser();
        $rewriter = new MySqlRewriter($store, $registry);


        $except = $rewriter->rewrite('SELECT 1 EXCEPT SELECT 2');
        $intersect = $rewriter->rewrite('SELECT 1 INTERSECT SELECT 2');
        $caseExists = $rewriter->rewrite('SELECT 1 WHERE CASE WHEN EXISTS(SELECT 1) THEN TRUE ELSE FALSE END');

        self::assertSame(QueryKind::READ, $except->kind());
        self::assertSame('SELECT 1 EXCEPT SELECT 2', $except->sql());
        self::assertSame(QueryKind::READ, $intersect->kind());
        self::assertSame('SELECT 1 INTERSECT SELECT 2', $intersect->sql());
        self::assertSame(QueryKind::READ, $caseExists->kind());
    }

    public function testCompositeReadRejectsSelectInto(): void
    {
        $store = new ShadowStore();
        $registry = new TableDefinitionRegistry();
        $schemaParser = new MySqlSchemaParser();
        $rewriter = new MySqlRewriter($store, $registry);


        $this->expectException(UnsupportedSqlException::class);
        $this->expectExceptionMessage('Statement type not supported');

        $rewriter->rewrite('SELECT 1 INTO @result EXCEPT SELECT 2');
    }

    public function testCompositeReadAllowsTablesWithoutSchemaContext(): void
    {
        $store = new ShadowStore();
        $registry = new TableDefinitionRegistry();
        $schemaParser = new MySqlSchemaParser();
        $rewriter = new MySqlRewriter($store, $registry);


        $plan = $rewriter->rewrite('SELECT * FROM missing EXCEPT SELECT * FROM other');

        self::assertSame(QueryKind::READ, $plan->kind());
        self::assertSame('SELECT * FROM missing EXCEPT SELECT * FROM other', $plan->sql());
    }

    public function testCompositeReadRejectsUnknownTableWithSchemaContext(): void
    {
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();
        $definition = $schemaParser->parse('CREATE TABLE known (id INT)');
        self::assertNotNull($definition);
        $registry->register('known', $definition);
        $store = new ShadowStore();
        $schemaParser = new MySqlSchemaParser();
        $rewriter = new MySqlRewriter($store, $registry);


        $this->expectException(UnknownSchemaException::class);
        $this->expectExceptionMessage('unknown_table');

        $rewriter->rewrite('SELECT * FROM known EXCEPT SELECT * FROM unknown_table');
    }

    public function testRewriteMultipleUsesLexicalStatementBoundaries(): void
    {
        $store = new ShadowStore();
        $registry = new TableDefinitionRegistry();
        $schemaParser = new MySqlSchemaParser();
        $rewriter = new MySqlRewriter($store, $registry);


        $plan = $rewriter->rewriteMultiple('SELECT 1 EXCEPT SELECT 2; SELECT 3');

        self::assertCount(2, $plan->plans());
        self::assertSame('SELECT 1 EXCEPT SELECT 2', $plan->plans()[0]->sql());
        self::assertSame('SELECT 3', $plan->plans()[1]->sql());
    }

    public function testRewriteUpdateCreatesMutation(): void
    {
        $shadowStore = new ShadowStore();
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();
        $def = $schemaParser->parse('CREATE TABLE users (id INT PRIMARY KEY, name VARCHAR(255))');
        self::assertNotNull($def);
        $registry->register('users', $def);

        $rewriter = new MySqlRewriter($shadowStore, $registry);

        $plan = $rewriter->rewrite("UPDATE users SET name = 'Bob' WHERE id = 1");

        self::assertSame(QueryKind::WRITE_SIMULATED, $plan->kind());
        self::assertInstanceOf(UpdateMutation::class, $plan->mutation());
        self::assertSame('users', $plan->mutation()->tableName());
        self::assertStringContainsString('`users`.`id` AS `__ztd_original_id`', $plan->sql());
        self::assertMatchesRegularExpression('/^(?:WITH\b|SELECT\b)/i', $plan->sql(), 'UPDATE result-select must start with SELECT or WITH...SELECT');
    }

    public function testRewriteInsertCreatesMutation(): void
    {
        $shadowStore = new ShadowStore();
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();
        $def = $schemaParser->parse('CREATE TABLE users (id INT, name VARCHAR(255))');
        self::assertNotNull($def);
        $registry->register('users', $def);

        $rewriter = new MySqlRewriter($shadowStore, $registry);

        $plan = $rewriter->rewrite("INSERT INTO users (id, name) VALUES (1, 'Alice')");

        self::assertSame(QueryKind::WRITE_SIMULATED, $plan->kind());
        self::assertInstanceOf(InsertMutation::class, $plan->mutation());
        self::assertSame('users', $plan->mutation()->tableName());
        self::assertMatchesRegularExpression('/^(?:WITH\b|SELECT\b)/i', $plan->sql(), 'INSERT result-select must start with SELECT or WITH...SELECT');
    }

    public function testRewriteInsertUsesDefaultsFromRegistryWithoutShadowRows(): void
    {
        $schemaParser = new MySqlSchemaParser();
        $definition = $schemaParser->parse("CREATE TABLE settings (id INT, label VARCHAR(20) DEFAULT 'new')");
        self::assertNotNull($definition);
        $registry = new TableDefinitionRegistry();
        $registry->register('settings', $definition);
        $store = new ShadowStore();
        $schemaParser = new MySqlSchemaParser();
        $rewriter = new MySqlRewriter($store, $registry);


        $plan = $rewriter->rewrite('INSERT INTO settings (id) VALUES (1)');

        self::assertStringContainsString("'new'", $plan->sql());
        self::assertStringContainsString('AS `label`', $plan->sql());
    }

    public function testRewriteInsertUsesIdentityStrategyFromRegistryWithoutShadowRows(): void
    {
        $schemaParser = new MySqlSchemaParser();
        $definition = $schemaParser->parse('CREATE TABLE users (id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(20))');
        self::assertNotNull($definition);
        $registry = new TableDefinitionRegistry();
        $registry->register('users', $definition);
        $store = new ShadowStore();
        $schemaParser = new MySqlSchemaParser();
        $rewriter = new MySqlRewriter($store, $registry);


        $plan = $rewriter->rewrite("INSERT INTO users (name) VALUES ('Alice')");

        self::assertStringContainsString('CAST(1 AS SIGNED) AS `id`', $plan->sql());
    }

    public function testRewriteDeleteCreatesMutation(): void
    {
        $shadowStore = new ShadowStore();
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();
        $def = $schemaParser->parse('CREATE TABLE users (id INT, name VARCHAR(255))');
        self::assertNotNull($def);
        $registry->register('users', $def);

        $rewriter = new MySqlRewriter($shadowStore, $registry);

        $plan = $rewriter->rewrite('DELETE FROM users WHERE id = 1');

        self::assertSame(QueryKind::WRITE_SIMULATED, $plan->kind());
        self::assertInstanceOf(DeleteMutation::class, $plan->mutation());
        self::assertSame('users', $plan->mutation()->tableName());
        self::assertMatchesRegularExpression('/^(?:WITH\b|SELECT\b)/i', $plan->sql(), 'DELETE result-select must start with SELECT or WITH...SELECT');
    }

    public function testRewriteForbiddenStatementThrowsException(): void
    {
        $shadowStore = new ShadowStore();
        $registry = new TableDefinitionRegistry();

        $schemaParser = new MySqlSchemaParser();
        $rewriter = new MySqlRewriter($shadowStore, $registry);

        self::expectException(UnsupportedSqlException::class);
        self::expectExceptionMessage('Statement type not supported');
        $rewriter->rewrite('CREATE DATABASE test');
    }

    public function testRewriteTruncateCreatesMutation(): void
    {
        $shadowStore = new ShadowStore();
        $shadowStore->set('users', [['id' => 1, 'name' => 'Alice']]);
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();
        $def = $schemaParser->parse('CREATE TABLE users (id INT, name VARCHAR(255))');
        self::assertNotNull($def);
        $registry->register('users', $def);

        $rewriter = new MySqlRewriter($shadowStore, $registry);

        $plan = $rewriter->rewrite('TRUNCATE TABLE users');

        self::assertSame(QueryKind::WRITE_SIMULATED, $plan->kind());
        self::assertInstanceOf(TruncateMutation::class, $plan->mutation());
        self::assertSame('users', $plan->mutation()->tableName());
        self::assertMatchesRegularExpression('/^(?:WITH\b|SELECT\b)/i', $plan->sql(), 'TRUNCATE result-select must start with SELECT or WITH...SELECT');
    }

    public function testTruncateMutationClearsTable(): void
    {
        $shadowStore = new ShadowStore();
        $shadowStore->set('users', [
            ['id' => 1, 'name' => 'Alice'],
            ['id' => 2, 'name' => 'Bob'],
        ]);
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();
        $def = $schemaParser->parse('CREATE TABLE users (id INT, name VARCHAR(255))');
        self::assertNotNull($def);
        $registry->register('users', $def);

        $rewriter = new MySqlRewriter($shadowStore, $registry);

        $plan = $rewriter->rewrite('TRUNCATE TABLE users');

        $mutation = $plan->mutation();
        self::assertInstanceOf(TruncateMutation::class, $mutation);
        $mutation->apply($shadowStore, []);

        self::assertSame([], $shadowStore->get('users'));
    }

    public function testRewriteReplaceCreatesMutation(): void
    {
        $shadowStore = new ShadowStore();
        $shadowStore->set('users', [['id' => 1, 'name' => 'Alice']]);
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();
        $def = $schemaParser->parse('CREATE TABLE users (id INT PRIMARY KEY, name VARCHAR(255))');
        self::assertNotNull($def);
        $registry->register('users', $def);

        $rewriter = new MySqlRewriter($shadowStore, $registry);

        $plan = $rewriter->rewrite("REPLACE INTO users (id, name) VALUES (1, 'Bob')");

        self::assertSame(QueryKind::WRITE_SIMULATED, $plan->kind());
        self::assertInstanceOf(ReplaceMutation::class, $plan->mutation());
        self::assertSame('users', $plan->mutation()->tableName());
        self::assertMatchesRegularExpression('/^(?:WITH\b|SELECT\b)/i', $plan->sql(), 'REPLACE result-select must start with SELECT or WITH...SELECT');
    }

    public function testReplaceMutationReplacesExistingRow(): void
    {
        $shadowStore = new ShadowStore();
        $shadowStore->set('users', [['id' => 1, 'name' => 'Alice']]);
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();
        $def = $schemaParser->parse('CREATE TABLE users (id INT PRIMARY KEY, name VARCHAR(255))');
        self::assertNotNull($def);
        $registry->register('users', $def);

        $rewriter = new MySqlRewriter($shadowStore, $registry);

        $plan = $rewriter->rewrite("REPLACE INTO users (id, name) VALUES (1, 'Bob')");

        $mutation = $plan->mutation();
        self::assertInstanceOf(ReplaceMutation::class, $mutation);
        $mutation->apply($shadowStore, [['id' => 1, 'name' => 'Bob']]);

        $rows = $shadowStore->get('users');
        self::assertCount(1, $rows);
        self::assertSame('Bob', $rows[0]['name']);
    }

    public function testReplaceMutationInsertsNewRow(): void
    {
        $shadowStore = new ShadowStore();
        $shadowStore->set('users', [['id' => 1, 'name' => 'Alice']]);
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();
        $def = $schemaParser->parse('CREATE TABLE users (id INT PRIMARY KEY, name VARCHAR(255))');
        self::assertNotNull($def);
        $registry->register('users', $def);

        $rewriter = new MySqlRewriter($shadowStore, $registry);

        $plan = $rewriter->rewrite("REPLACE INTO users (id, name) VALUES (2, 'Bob')");

        $mutation = $plan->mutation();
        self::assertInstanceOf(ReplaceMutation::class, $mutation);
        $mutation->apply($shadowStore, [['id' => 2, 'name' => 'Bob']]);

        $rows = $shadowStore->get('users');
        self::assertCount(2, $rows);
    }

    public function testRewriteCreateTableCreatesMutation(): void
    {
        $shadowStore = new ShadowStore();
        $registry = new TableDefinitionRegistry();

        $schemaParser = new MySqlSchemaParser();
        $rewriter = new MySqlRewriter($shadowStore, $registry);

        $plan = $rewriter->rewrite('CREATE TABLE users (id INT PRIMARY KEY, name VARCHAR(255))');

        self::assertSame(QueryKind::DDL_SIMULATED, $plan->kind());
        self::assertInstanceOf(CreateTableMutation::class, $plan->mutation());
    }

    public function testCreateTableMutationRegistersSchema(): void
    {
        $shadowStore = new ShadowStore();
        $registry = new TableDefinitionRegistry();

        $schemaParser = new MySqlSchemaParser();
        $rewriter = new MySqlRewriter($shadowStore, $registry);

        $plan = $rewriter->rewrite('CREATE TABLE users (id INT PRIMARY KEY, name VARCHAR(255))');

        $mutation = $plan->mutation();
        self::assertInstanceOf(CreateTableMutation::class, $mutation);
        $mutation->apply($shadowStore, []);

        $definition = $registry->get('users');
        self::assertNotNull($definition);
        self::assertContains('id', $definition->columns);
        self::assertContains('name', $definition->columns);

        self::assertSame([], $shadowStore->get('users'));
    }

    public function testCreateTableIfNotExistsSkipsExistingTable(): void
    {
        $shadowStore = new ShadowStore();
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();
        $def = $schemaParser->parse('CREATE TABLE users (id INT PRIMARY KEY)');
        self::assertNotNull($def);
        $registry->register('users', $def);

        $rewriter = new MySqlRewriter($shadowStore, $registry);

        $plan = $rewriter->rewrite('CREATE TABLE IF NOT EXISTS users (id INT PRIMARY KEY, name VARCHAR(255), email VARCHAR(255))');

        $mutation = $plan->mutation();
        self::assertInstanceOf(CreateTableMutation::class, $mutation);

        $mutation->apply($shadowStore, []);

        $definition = $registry->get('users');
        self::assertNotNull($definition);
        self::assertContains('id', $definition->columns);
        self::assertNotContains('email', $definition->columns);
    }

    public function testRewriteDropTableCreatesMutation(): void
    {
        $shadowStore = new ShadowStore();
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();
        $def = $schemaParser->parse('CREATE TABLE users (id INT PRIMARY KEY, name VARCHAR(255))');
        self::assertNotNull($def);
        $registry->register('users', $def);

        $rewriter = new MySqlRewriter($shadowStore, $registry);

        $plan = $rewriter->rewrite('DROP TABLE users');

        self::assertSame(QueryKind::DDL_SIMULATED, $plan->kind());
        self::assertInstanceOf(DropTableMutation::class, $plan->mutation());
    }

    public function testDropTableMutationUnregistersSchema(): void
    {
        $shadowStore = new ShadowStore();
        $shadowStore->set('users', [['id' => 1, 'name' => 'Alice']]);
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();
        $def = $schemaParser->parse('CREATE TABLE users (id INT PRIMARY KEY, name VARCHAR(255))');
        self::assertNotNull($def);
        $registry->register('users', $def);

        $rewriter = new MySqlRewriter($shadowStore, $registry);

        $plan = $rewriter->rewrite('DROP TABLE users');

        $mutation = $plan->mutation();
        self::assertInstanceOf(DropTableMutation::class, $mutation);
        $mutation->apply($shadowStore, []);

        self::assertNull($registry->get('users'));

        self::assertSame([], $shadowStore->get('users'));
    }

    public function testDropTableIfExistsSkipsNonExistentTable(): void
    {
        $shadowStore = new ShadowStore();
        $registry = new TableDefinitionRegistry();

        $schemaParser = new MySqlSchemaParser();
        $rewriter = new MySqlRewriter($shadowStore, $registry);

        $plan = $rewriter->rewrite('DROP TABLE IF EXISTS users');

        $mutation = $plan->mutation();
        self::assertInstanceOf(DropTableMutation::class, $mutation);

        $mutation->apply($shadowStore, []);
    }

    public function testRewriteDropTemporaryTableDropsATableTheSessionCreatedTemporary(): void
    {
        $store = new ShadowStore();
        $registry = new TableDefinitionRegistry();
        $rewriter = new MySqlRewriter($store, $registry);
        $rewriter->rewrite('CREATE TEMPORARY TABLE scratch (id INT)')->mutation()?->apply($store, []);

        $rewriter->rewrite('DROP TEMPORARY TABLE scratch')->mutation()?->apply($store, []);

        self::assertFalse($registry->has('scratch'));
    }

    public function testRewriteDropTemporaryTableRefusesATableTheSessionCreatedAsUnknown(): void
    {
        $store = new ShadowStore();
        $registry = new TableDefinitionRegistry();
        $rewriter = new MySqlRewriter($store, $registry);
        $rewriter->rewrite('CREATE TABLE t2 (id INT)')->mutation()?->apply($store, []);

        $this->expectExceptionObject(new UnknownSchemaException('DROP TEMPORARY TABLE t2', 't2', 'table'));

        try {
            $rewriter->rewrite('DROP TEMPORARY TABLE t2');
        } finally {
            self::assertTrue($registry->has('t2'));
        }
    }

    public function testRewriteDropTemporaryTableIfExistsKeepsATableThatIsNotTemporary(): void
    {
        $store = new ShadowStore();
        $registry = new TableDefinitionRegistry();
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE users (id INT PRIMARY KEY)');
        self::assertNotNull($definition);
        $registry->register('users', $definition);
        $rewriter = new MySqlRewriter($store, $registry);

        $rewriter->rewrite('DROP TEMPORARY TABLE IF EXISTS users')->mutation()?->apply($store, []);

        self::assertSame($definition, $registry->get('users'));
    }

    public function testDropNonExistentTableThrowsUnknownSchemaException(): void
    {
        $shadowStore = new ShadowStore();
        $registry = new TableDefinitionRegistry();

        $schemaParser = new MySqlSchemaParser();
        $rewriter = new MySqlRewriter($shadowStore, $registry);

        self::expectException(UnknownSchemaException::class);
        self::expectExceptionMessage('Unknown table');

        $rewriter->rewrite('DROP TABLE users');
    }

    public function testRewriteAlterTableAddColumnCreatesMutation(): void
    {
        $shadowStore = new ShadowStore();
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();
        $def = $schemaParser->parse('CREATE TABLE users (id INT PRIMARY KEY, name VARCHAR(255))');
        self::assertNotNull($def);
        $registry->register('users', $def);

        $rewriter = new MySqlRewriter($shadowStore, $registry);

        $plan = $rewriter->rewrite('ALTER TABLE users ADD COLUMN email VARCHAR(255)');

        self::assertSame(QueryKind::DDL_SIMULATED, $plan->kind());
        self::assertInstanceOf(AlterTableMutation::class, $plan->mutation());
    }

    public function testAlterTableAddColumnModifiesSchema(): void
    {
        $shadowStore = new ShadowStore();
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();
        $def = $schemaParser->parse('CREATE TABLE users (id INT PRIMARY KEY, name VARCHAR(255))');
        self::assertNotNull($def);
        $registry->register('users', $def);

        $rewriter = new MySqlRewriter($shadowStore, $registry);

        $plan = $rewriter->rewrite('ALTER TABLE users ADD COLUMN email VARCHAR(255)');

        $mutation = $plan->mutation();
        self::assertInstanceOf(AlterTableMutation::class, $mutation);
        $mutation->apply($shadowStore, []);

        $definition = $registry->get('users');
        self::assertNotNull($definition);
        self::assertContains('id', $definition->columns);
        self::assertContains('name', $definition->columns);
        self::assertContains('email', $definition->columns);
    }

    public function testAlterTableDropColumnModifiesSchema(): void
    {
        $shadowStore = new ShadowStore();
        $shadowStore->set('users', [['id' => 1, 'name' => 'Alice', 'email' => 'alice@example.com']]);
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();
        $def = $schemaParser->parse('CREATE TABLE users (id INT PRIMARY KEY, name VARCHAR(255), email VARCHAR(255))');
        self::assertNotNull($def);
        $registry->register('users', $def);

        $rewriter = new MySqlRewriter($shadowStore, $registry);

        $plan = $rewriter->rewrite('ALTER TABLE users DROP COLUMN email');

        $mutation = $plan->mutation();
        self::assertInstanceOf(AlterTableMutation::class, $mutation);
        self::assertStringEndsWith('SELECT `id` AS `id`, `name` AS `name` FROM `users` ORDER BY `users`.`id`', $plan->sql());
        $mutation->apply($shadowStore, [['id' => 1, 'name' => 'Alice']]);

        $definition = $registry->get('users');
        self::assertNotNull($definition);
        self::assertContains('id', $definition->columns);
        self::assertContains('name', $definition->columns);
        self::assertNotContains('email', $definition->columns);

        $rows = $shadowStore->get('users');
        self::assertCount(1, $rows);
        self::assertArrayNotHasKey('email', $rows[0]);
    }

    public function testAlterTableModifyColumnModifiesSchema(): void
    {
        $shadowStore = new ShadowStore();
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();
        $def = $schemaParser->parse('CREATE TABLE users (id INT PRIMARY KEY, name VARCHAR(100))');
        self::assertNotNull($def);
        $registry->register('users', $def);

        $rewriter = new MySqlRewriter($shadowStore, $registry);

        $plan = $rewriter->rewrite('ALTER TABLE users MODIFY COLUMN name VARCHAR(500)');

        $mutation = $plan->mutation();
        self::assertInstanceOf(AlterTableMutation::class, $mutation);
        $mutation->apply($shadowStore, []);

        $definition = $registry->get('users');
        self::assertNotNull($definition);
        self::assertSame('VARCHAR(500)', $definition->columnTypes['name']);
    }

    public function testAlterTableChangeColumnRenamesColumn(): void
    {
        $shadowStore = new ShadowStore();
        $shadowStore->set('users', [['id' => 1, 'name' => 'Alice']]);
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();
        $def = $schemaParser->parse('CREATE TABLE users (id INT PRIMARY KEY, name VARCHAR(255))');
        self::assertNotNull($def);
        $registry->register('users', $def);

        $rewriter = new MySqlRewriter($shadowStore, $registry);

        $plan = $rewriter->rewrite('ALTER TABLE users CHANGE COLUMN name full_name VARCHAR(255)');

        $mutation = $plan->mutation();
        self::assertInstanceOf(AlterTableMutation::class, $mutation);
        self::assertStringEndsWith('AS `full_name` FROM `users` ORDER BY `users`.`id`', $plan->sql());
        $mutation->apply($shadowStore, [['id' => 1, 'full_name' => 'Alice']]);

        $definition = $registry->get('users');
        self::assertNotNull($definition);
        self::assertContains('id', $definition->columns);
        self::assertContains('full_name', $definition->columns);
        self::assertNotContains('name', $definition->columns);

        $rows = $shadowStore->get('users');
        self::assertCount(1, $rows);
        self::assertArrayHasKey('full_name', $rows[0]);
        self::assertSame('Alice', $rows[0]['full_name']);
        self::assertArrayNotHasKey('name', $rows[0]);
    }

    public function testAlterTableRenameRenamesTable(): void
    {
        $shadowStore = new ShadowStore();
        $shadowStore->set('users', [['id' => 1, 'name' => 'Alice']]);
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();
        $def = $schemaParser->parse('CREATE TABLE users (id INT PRIMARY KEY, name VARCHAR(255))');
        self::assertNotNull($def);
        $registry->register('users', $def);

        $rewriter = new MySqlRewriter($shadowStore, $registry);

        $plan = $rewriter->rewrite('ALTER TABLE users RENAME TO members');

        $mutation = $plan->mutation();
        self::assertInstanceOf(AlterTableMutation::class, $mutation);
        $mutation->apply($shadowStore, [['id' => 1, 'name' => 'Alice']]);

        self::assertNull($registry->get('users'));
        $definition = $registry->get('members');
        self::assertNotNull($definition);
        self::assertContains('id', $definition->columns);
        self::assertContains('name', $definition->columns);

        self::assertSame([], $shadowStore->get('users'));
        $rows = $shadowStore->get('members');
        self::assertCount(1, $rows);
        self::assertSame('Alice', $rows[0]['name']);
    }

    public function testAlterNonExistentTableThrowsUnknownSchemaException(): void
    {
        $shadowStore = new ShadowStore();
        $registry = new TableDefinitionRegistry();

        $schemaParser = new MySqlSchemaParser();
        $rewriter = new MySqlRewriter($shadowStore, $registry);

        self::expectException(UnknownSchemaException::class);
        self::expectExceptionMessage('Unknown table');

        $rewriter->rewrite('ALTER TABLE users ADD COLUMN email VARCHAR(255)');
    }

    public function testRewriteMultipleProcessesEachStatement(): void
    {
        $shadowStore = new ShadowStore();
        $shadowStore->set('users', [['id' => 1, 'name' => 'Alice']]);
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();
        $def = $schemaParser->parse('CREATE TABLE users (id INT PRIMARY KEY, name VARCHAR(255))');
        self::assertNotNull($def);
        $registry->register('users', $def);

        $rewriter = new MySqlRewriter($shadowStore, $registry);

        $multiPlan = $rewriter->rewriteMultiple('SELECT * FROM users; INSERT INTO users (id, name) VALUES (2, \'Bob\')');

        self::assertSame(2, $multiPlan->count());
        $firstPlan = $multiPlan->get(0);
        self::assertNotNull($firstPlan);
        self::assertSame(QueryKind::READ, $firstPlan->kind());

        $secondPlan = $multiPlan->get(1);
        self::assertNotNull($secondPlan);
        self::assertSame(QueryKind::WRITE_SIMULATED, $secondPlan->kind());
        self::assertInstanceOf(InsertMutation::class, $secondPlan->mutation());
    }

    public function testRewriteMultipleWithForbiddenStatementThrowsException(): void
    {
        $shadowStore = new ShadowStore();
        $registry = new TableDefinitionRegistry();

        $schemaParser = new MySqlSchemaParser();
        $rewriter = new MySqlRewriter($shadowStore, $registry);

        self::expectException(UnsupportedSqlException::class);

        $rewriter->rewriteMultiple('SELECT 1; DROP DATABASE test');
    }

    public function testRewriteSingleStatementStillWorks(): void
    {
        $shadowStore = new ShadowStore();
        $shadowStore->set('users', [['id' => 1, 'name' => 'Alice']]);
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();
        $def = $schemaParser->parse('CREATE TABLE users (id INT PRIMARY KEY, name VARCHAR(255))');
        self::assertNotNull($def);
        $registry->register('users', $def);

        $rewriter = new MySqlRewriter($shadowStore, $registry);

        $plan = $rewriter->rewrite('SELECT * FROM users');
        self::assertSame(QueryKind::READ, $plan->kind());
    }

    public function testRewriteMultipleStatementsThrowsException(): void
    {
        $shadowStore = new ShadowStore();
        $registry = new TableDefinitionRegistry();

        $schemaParser = new MySqlSchemaParser();
        $rewriter = new MySqlRewriter($shadowStore, $registry);

        self::expectException(UnsupportedSqlException::class);
        self::expectExceptionMessage('Multi-statement');
        $rewriter->rewrite('SELECT 1; SELECT 2');
    }

    public function testRewriteCreateTableLikeCreatesMutation(): void
    {
        $shadowStore = new ShadowStore();
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();
        $def = $schemaParser->parse('CREATE TABLE users (id INT PRIMARY KEY, name VARCHAR(255), email VARCHAR(255))');
        self::assertNotNull($def);
        $registry->register('users', $def);

        $rewriter = new MySqlRewriter($shadowStore, $registry);

        $plan = $rewriter->rewrite('CREATE TABLE members LIKE users');

        self::assertSame(QueryKind::DDL_SIMULATED, $plan->kind());
        self::assertInstanceOf(CreateTableLikeMutation::class, $plan->mutation());
    }

    public function testCreateTableLikeCopiesSchema(): void
    {
        $shadowStore = new ShadowStore();
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();
        $def = $schemaParser->parse('CREATE TABLE users (id INT PRIMARY KEY, name VARCHAR(255), email VARCHAR(255))');
        self::assertNotNull($def);
        $registry->register('users', $def);

        $rewriter = new MySqlRewriter($shadowStore, $registry);

        $plan = $rewriter->rewrite('CREATE TABLE members LIKE users');

        $mutation = $plan->mutation();
        self::assertInstanceOf(CreateTableLikeMutation::class, $mutation);
        $mutation->apply($shadowStore, []);

        $definition = $registry->get('members');
        self::assertNotNull($definition);
        self::assertContains('id', $definition->columns);
        self::assertContains('name', $definition->columns);
        self::assertContains('email', $definition->columns);

        self::assertSame([], $shadowStore->get('members'));
    }

    public function testCreateTableLikeWithUnknownSourceThrowsUnknownSchemaException(): void
    {
        $shadowStore = new ShadowStore();
        $registry = new TableDefinitionRegistry();

        $schemaParser = new MySqlSchemaParser();
        $rewriter = new MySqlRewriter($shadowStore, $registry);

        self::expectException(UnknownSchemaException::class);
        self::expectExceptionMessage('Unknown table');

        $rewriter->rewrite('CREATE TABLE members LIKE users');
    }

    public function testRewriteCreateTableAsSelectCreatesMutation(): void
    {
        $shadowStore = new ShadowStore();
        $shadowStore->set('users', [['id' => 1, 'name' => 'Alice']]);
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();
        $def = $schemaParser->parse('CREATE TABLE users (id INT PRIMARY KEY, name VARCHAR(255))');
        self::assertNotNull($def);
        $registry->register('users', $def);

        $rewriter = new MySqlRewriter($shadowStore, $registry);

        $plan = $rewriter->rewrite('CREATE TABLE active_users AS SELECT id, name FROM users WHERE id > 0');

        self::assertSame(QueryKind::DDL_SIMULATED, $plan->kind());
        self::assertInstanceOf(CreateTableAsSelectMutation::class, $plan->mutation());
    }

    public function testCreateTableAsSelectCreatesTableWithData(): void
    {
        $shadowStore = new ShadowStore();
        $shadowStore->set('users', [
            ['id' => 1, 'name' => 'Alice'],
            ['id' => 2, 'name' => 'Bob'],
        ]);
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();
        $def = $schemaParser->parse('CREATE TABLE users (id INT PRIMARY KEY, name VARCHAR(255))');
        self::assertNotNull($def);
        $registry->register('users', $def);

        $rewriter = new MySqlRewriter($shadowStore, $registry);

        $plan = $rewriter->rewrite('CREATE TABLE active_users AS SELECT id, name FROM users');

        $mutation = $plan->mutation();
        self::assertInstanceOf(CreateTableAsSelectMutation::class, $mutation);

        $mutation->apply($shadowStore, [['id' => 1, 'name' => 'Alice'], ['id' => 2, 'name' => 'Bob']]);

        $definition = $registry->get('active_users');
        self::assertNotNull($definition);
        self::assertContains('id', $definition->columns);
        self::assertContains('name', $definition->columns);

        $rows = $shadowStore->get('active_users');
        self::assertCount(2, $rows);
    }

    public function testRewriteCreateTemporaryTableCreatesMutation(): void
    {
        $shadowStore = new ShadowStore();
        $registry = new TableDefinitionRegistry();

        $schemaParser = new MySqlSchemaParser();
        $rewriter = new MySqlRewriter($shadowStore, $registry);

        $plan = $rewriter->rewrite('CREATE TEMPORARY TABLE temp_users (id INT, name VARCHAR(255))');

        self::assertSame(QueryKind::DDL_SIMULATED, $plan->kind());
        self::assertInstanceOf(CreateTableMutation::class, $plan->mutation());
    }

    public function testCreateTemporaryTableRegistersSchema(): void
    {
        $shadowStore = new ShadowStore();
        $registry = new TableDefinitionRegistry();

        $schemaParser = new MySqlSchemaParser();
        $rewriter = new MySqlRewriter($shadowStore, $registry);

        $plan = $rewriter->rewrite('CREATE TEMPORARY TABLE temp_users (id INT, name VARCHAR(255))');

        $mutation = $plan->mutation();
        self::assertInstanceOf(CreateTableMutation::class, $mutation);
        $mutation->apply($shadowStore, []);

        $definition = $registry->get('temp_users');
        self::assertNotNull($definition);
        self::assertContains('id', $definition->columns);
        self::assertContains('name', $definition->columns);
    }

    public function testReplaceWithEmptyValuesWritesARowOfDefaults(): void
    {
        $shadowStore = new ShadowStore();
        $registry = new TableDefinitionRegistry();
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE users (id INT PRIMARY KEY, name VARCHAR(255))');
        self::assertNotNull($definition);
        $registry->register('users', $definition);
        $rewriter = new MySqlRewriter($shadowStore, $registry);

        $plan = $rewriter->rewrite('REPLACE INTO users VALUE( )');

        self::assertSame(QueryKind::WRITE_SIMULATED, $plan->kind());
        self::assertStringEndsWith('CAST(NULL AS CHAR) AS `name`, 1 AS `__ztd_omitted_id`', $plan->sql());
    }

    public function testReplaceWithMismatchedColumnCountThrowsException(): void
    {
        $shadowStore = new ShadowStore();
        $shadowStore->set('users', [['id' => 1, 'name' => 'Alice']]);
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();
        $def = $schemaParser->parse('CREATE TABLE users (id INT PRIMARY KEY, name VARCHAR(255))');
        self::assertNotNull($def);
        $registry->register('users', $def);

        $rewriter = new MySqlRewriter($shadowStore, $registry);

        self::expectException(InvalidStatementException::class);

        $rewriter->rewrite('REPLACE INTO users (id, name) VALUES (1)');
    }

    public function testRewriteSelectWithUnknownTableThrowsUnknownSchemaException(): void
    {
        $shadowStore = new ShadowStore();
        $shadowStore->set('known', [['id' => 1]]);
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();
        $def = $schemaParser->parse('CREATE TABLE known (id INT)');
        self::assertNotNull($def);
        $registry->register('known', $def);

        $rewriter = new MySqlRewriter($shadowStore, $registry);

        self::expectException(UnknownSchemaException::class);
        $rewriter->rewrite('SELECT * FROM unknown_table');
    }

    public function testRewriteSelectWithJoinAndUnknownTableThrowsUnknownSchemaException(): void
    {
        $shadowStore = new ShadowStore();
        $shadowStore->set('known', [['id' => 1]]);
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();
        $def = $schemaParser->parse('CREATE TABLE known (id INT)');
        self::assertNotNull($def);
        $registry->register('known', $def);

        $rewriter = new MySqlRewriter($shadowStore, $registry);

        self::expectException(UnknownSchemaException::class);
        $rewriter->rewrite('SELECT * FROM known JOIN unknown_table ON known.id = unknown_table.id');
    }

    public function testRewriteSelectWithNoSchemaContextDoesNotThrow(): void
    {
        $shadowStore = new ShadowStore();
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();

        $rewriter = new MySqlRewriter($shadowStore, $registry);

        $plan = $rewriter->rewrite('SELECT * FROM anything');
        self::assertSame(QueryKind::READ, $plan->kind());
        self::assertSame('SELECT * FROM anything', $plan->sql());
    }

    public function testRewriteUpdateEnsuresDmlTableInShadowStore(): void
    {
        $shadowStore = new ShadowStore();
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();
        $def = $schemaParser->parse('CREATE TABLE users (id INT, name VARCHAR(255))');
        self::assertNotNull($def);
        $registry->register('users', $def);

        $rewriter = new MySqlRewriter($shadowStore, $registry);

        $plan = $rewriter->rewrite("UPDATE users SET name = 'Bob' WHERE id = 1");
        self::assertSame(QueryKind::WRITE_SIMULATED, $plan->kind());
        self::assertSame([], $shadowStore->get('users'));
    }

    public function testRewriteDeleteEnsuresDmlTableInShadowStore(): void
    {
        $shadowStore = new ShadowStore();
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();
        $def = $schemaParser->parse('CREATE TABLE users (id INT, name VARCHAR(255))');
        self::assertNotNull($def);
        $registry->register('users', $def);

        $rewriter = new MySqlRewriter($shadowStore, $registry);

        $plan = $rewriter->rewrite('DELETE FROM users WHERE id = 1');
        self::assertSame(QueryKind::WRITE_SIMULATED, $plan->kind());
        self::assertSame([], $shadowStore->get('users'));
    }

    public function testRewriteAlterTableSetDefaultIsSimulated(): void
    {
        $shadowStore = new ShadowStore();
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();
        $def = $schemaParser->parse('CREATE TABLE users (id INT, name VARCHAR(255))');
        self::assertNotNull($def);
        $registry->register('users', $def);

        $rewriter = new MySqlRewriter($shadowStore, $registry);

        $plan = $rewriter->rewrite("ALTER TABLE users ALTER COLUMN name SET DEFAULT 'foo'");
        self::assertInstanceOf(AlterTableMutation::class, $plan->mutation());
    }

    public function testRewriteAlterTableDropDefaultIsSimulated(): void
    {
        $shadowStore = new ShadowStore();
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();
        $def = $schemaParser->parse('CREATE TABLE users (id INT, name VARCHAR(255))');
        self::assertNotNull($def);
        $registry->register('users', $def);

        $rewriter = new MySqlRewriter($shadowStore, $registry);

        $plan = $rewriter->rewrite('ALTER TABLE users ALTER COLUMN name DROP DEFAULT');
        self::assertInstanceOf(AlterTableMutation::class, $plan->mutation());
    }

    public function testRewriteAlterTableWithOrderByThrows(): void
    {
        $shadowStore = new ShadowStore();
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();
        $def = $schemaParser->parse('CREATE TABLE users (id INT, name VARCHAR(255))');
        self::assertNotNull($def);
        $registry->register('users', $def);

        $rewriter = new MySqlRewriter($shadowStore, $registry);

        self::expectException(UnsupportedSqlException::class);
        $rewriter->rewrite('ALTER TABLE users ORDER BY name');
    }

    public function testRewriteAlterTableAddIndexThrows(): void
    {
        $shadowStore = new ShadowStore();
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();
        $def = $schemaParser->parse('CREATE TABLE users (id INT, name VARCHAR(255))');
        self::assertNotNull($def);
        $registry->register('users', $def);

        $rewriter = new MySqlRewriter($shadowStore, $registry);

        self::expectException(UnsupportedSqlException::class);
        $rewriter->rewrite('ALTER TABLE users ADD INDEX idx_name (name)');
    }

    public function testRewriteAlterTableDropIndexThrows(): void
    {
        $shadowStore = new ShadowStore();
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();
        $def = $schemaParser->parse('CREATE TABLE users (id INT, name VARCHAR(255))');
        self::assertNotNull($def);
        $registry->register('users', $def);

        $rewriter = new MySqlRewriter($shadowStore, $registry);

        self::expectException(UnsupportedSqlException::class);
        $rewriter->rewrite('ALTER TABLE users DROP INDEX idx_name');
    }

    public function testRewriteReadWithRegistryButNoShadowStoreDataAddsCtesForKnownTables(): void
    {
        $shadowStore = new ShadowStore();
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();
        $def = $schemaParser->parse('CREATE TABLE users (id INT, name VARCHAR(255))');
        self::assertNotNull($def);
        $registry->register('users', $def);

        $rewriter = new MySqlRewriter($shadowStore, $registry);

        $plan = $rewriter->rewrite('SELECT * FROM users');
        self::assertSame(QueryKind::READ, $plan->kind());
        self::assertStringContainsString('WITH', $plan->sql());
        self::assertStringContainsString('`users`', $plan->sql());
    }

    public function testRewriteInsertWithOnDuplicateKeyUpdateCreatesUpsertMutation(): void
    {
        $shadowStore = new ShadowStore();
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();
        $def = $schemaParser->parse('CREATE TABLE users (id INT PRIMARY KEY, name VARCHAR(255))');
        self::assertNotNull($def);
        $registry->register('users', $def);

        $rewriter = new MySqlRewriter($shadowStore, $registry);

        $plan = $rewriter->rewrite("INSERT INTO users (id, name) VALUES (1, 'Alice') ON DUPLICATE KEY UPDATE name = 'Bob'");
        self::assertSame(QueryKind::WRITE_SIMULATED, $plan->kind());
        self::assertNotNull($plan->mutation());
        self::assertStringContainsString('__ztd_upsert_value_0', $plan->sql());
    }

    public function testRewriteUpsertUsesCandidateKeysForStoredTableContext(): void
    {
        $shadowStore = new ShadowStore();
        $shadowStore->ensure('users');
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();
        $definition = $schemaParser->parse('CREATE TABLE users (id INT PRIMARY KEY, name VARCHAR(255))');
        self::assertNotNull($definition);
        $registry->register('users', $definition);
        $rewriter = new MySqlRewriter($shadowStore, $registry);

        $plan = $rewriter->rewrite(
            "INSERT INTO users (id, name) VALUES (1, 'Alice') ON DUPLICATE KEY UPDATE name = VALUES(name)",
        );

        self::assertStringContainsString('`__ztd_incoming`.`name`', $plan->sql());
        self::assertStringContainsString('__ztd_upsert_value_0', $plan->sql());
    }

    public function testRewriteCreateTableAsSelectTransformsCte(): void
    {
        $shadowStore = new ShadowStore();
        $shadowStore->set('source', [['id' => 1, 'name' => 'Alice']]);
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();
        $def = $schemaParser->parse('CREATE TABLE source (id INT, name VARCHAR(255))');
        self::assertNotNull($def);
        $registry->register('source', $def);

        $rewriter = new MySqlRewriter($shadowStore, $registry);

        $plan = $rewriter->rewrite('CREATE TABLE dest AS SELECT id, name FROM source');
        self::assertSame(QueryKind::DDL_SIMULATED, $plan->kind());
        self::assertNotNull($plan->mutation());
        self::assertStringContainsString('SELECT', $plan->sql());
        self::assertStringNotContainsString('SELECT 1 WHERE FALSE', $plan->sql());
    }

    public function testRewriteReplaceWithoutColumnsWithoutContextIsAnUnknownTable(): void
    {
        $shadowStore = new ShadowStore();
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();

        $rewriter = new MySqlRewriter($shadowStore, $registry);

        self::expectException(UnknownSchemaException::class);
        $rewriter->rewrite("REPLACE INTO users VALUES (1, 'Alice')");
    }

    public function testRewriteReplaceWithColumnsDefined(): void
    {
        $shadowStore = new ShadowStore();
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();
        $def = $schemaParser->parse('CREATE TABLE users (id INT PRIMARY KEY, name VARCHAR(255))');
        self::assertNotNull($def);
        $registry->register('users', $def);

        $rewriter = new MySqlRewriter($shadowStore, $registry);

        $plan = $rewriter->rewrite("REPLACE INTO users (id, name) VALUES (1, 'Alice')");
        self::assertSame(QueryKind::WRITE_SIMULATED, $plan->kind());
        self::assertNotNull($plan->mutation());
        self::assertInstanceOf(ReplaceMutation::class, $plan->mutation());
    }

    public function testRewriteWithStatementSelectUsesClassify(): void
    {
        $shadowStore = new ShadowStore();
        $shadowStore->set('users', [['id' => 1, 'name' => 'Alice']]);
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();
        $def = $schemaParser->parse('CREATE TABLE users (id INT, name VARCHAR(255))');
        self::assertNotNull($def);
        $registry->register('users', $def);

        $rewriter = new MySqlRewriter($shadowStore, $registry);

        $plan = $rewriter->rewrite('WITH cte AS (SELECT 1) SELECT * FROM users');
        self::assertSame(QueryKind::READ, $plan->kind());
    }

    public function testRewriteRefusesWithBeforeInsertAsMySqlDoes(): void
    {
        $registry = new TableDefinitionRegistry();
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE users (id INT PRIMARY KEY, name VARCHAR(255))');
        self::assertNotNull($definition);
        $registry->register('users', $definition);
        $rewriter = new MySqlRewriter(new ShadowStore(), $registry);

        self::expectException(UnsupportedSqlException::class);
        $rewriter->rewrite("WITH source AS (SELECT 1 AS id, 'Alice' AS name) INSERT INTO users SELECT * FROM source");
    }

    public function testRewriteInsertWithSelectReadsTheQueryAsAnInsertSource(): void
    {
        $registry = new TableDefinitionRegistry();
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE users (id INT PRIMARY KEY, name VARCHAR(255))');
        self::assertNotNull($definition);
        $registry->register('users', $definition);
        $rewriter = new MySqlRewriter(new ShadowStore(), $registry);

        $plan = $rewriter->rewrite("INSERT INTO users WITH source AS (SELECT 1 AS id, 'Alice' AS name) SELECT * FROM source");

        self::assertSame(QueryKind::WRITE_SIMULATED, $plan->kind());
        self::assertInstanceOf(InsertMutation::class, $plan->mutation());
        self::assertStringContainsString('WITH source AS', $plan->sql());
    }

    public function testRewriteWithStatementDeleteIgnoresHashCommentsAroundItsCteHeader(): void
    {
        $shadowStore = new ShadowStore();
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();
        $definition = $schemaParser->parse('CREATE TABLE users (id INT PRIMARY KEY, name VARCHAR(255))');
        self::assertNotNull($definition);
        $registry->register('users', $definition);

        $rewriter = new MySqlRewriter($shadowStore, $registry);
        $sql = <<<'SQL'
            WITH RECURSIVE # modifier
            chosen AS (SELECT 1 AS id) # body
            DELETE # target
            FROM users WHERE id IN (SELECT id FROM chosen)
            SQL;

        $plan = $rewriter->rewrite($sql);

        self::assertSame(QueryKind::WRITE_SIMULATED, $plan->kind());
        self::assertInstanceOf(DeleteMutation::class, $plan->mutation());
        self::assertStringContainsString('SELECT', $plan->sql());
    }

    public function testRewriteAlterTableConvertToCharsetThrows(): void
    {
        $shadowStore = new ShadowStore();
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();
        $def = $schemaParser->parse('CREATE TABLE users (id INT, name VARCHAR(255))');
        self::assertNotNull($def);
        $registry->register('users', $def);

        $rewriter = new MySqlRewriter($shadowStore, $registry);

        self::expectException(UnsupportedSqlException::class);
        $rewriter->rewrite('ALTER TABLE users CONVERT TO CHARACTER SET utf8mb4');
    }

    public function testRewriteEmptySqlThrows(): void
    {
        $shadowStore = new ShadowStore();
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();

        $rewriter = new MySqlRewriter($shadowStore, $registry);

        self::expectException(UnsupportedSqlException::class);
        self::expectExceptionMessage('Empty or unparseable');
        $rewriter->rewrite('');
    }

    public function testRewriteMultipleEmptySqlThrows(): void
    {
        $shadowStore = new ShadowStore();
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();

        $rewriter = new MySqlRewriter($shadowStore, $registry);

        self::expectException(UnsupportedSqlException::class);
        $rewriter->rewriteMultiple('');
    }

    public function testBuildTableContextMergesShadowDataAndRegistryDefinitions(): void
    {
        $shadowStore = new ShadowStore();
        $shadowStore->set('users', [['id' => 1, 'name' => 'Alice']]);
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();
        $usersDef = $schemaParser->parse('CREATE TABLE users (id INT, name VARCHAR(255))');
        self::assertNotNull($usersDef);
        $registry->register('users', $usersDef);
        $ordersDef = $schemaParser->parse('CREATE TABLE orders (id INT, user_id INT)');
        self::assertNotNull($ordersDef);
        $registry->register('orders', $ordersDef);

        $rewriter = new MySqlRewriter($shadowStore, $registry);

        $plan = $rewriter->rewrite('SELECT * FROM users JOIN orders ON users.id = orders.user_id');
        self::assertSame(QueryKind::READ, $plan->kind());
        self::assertStringContainsString('`users` AS', $plan->sql());
        self::assertStringContainsString('`orders` AS', $plan->sql());
    }

    public function testRewriteInsertIgnoreCreatesInsertMutationWithIgnore(): void
    {
        $shadowStore = new ShadowStore();
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();
        $def = $schemaParser->parse('CREATE TABLE users (id INT PRIMARY KEY, name VARCHAR(255))');
        self::assertNotNull($def);
        $registry->register('users', $def);

        $rewriter = new MySqlRewriter($shadowStore, $registry);

        $plan = $rewriter->rewrite("INSERT IGNORE INTO users (id, name) VALUES (1, 'Alice')");
        self::assertSame(QueryKind::WRITE_SIMULATED, $plan->kind());
        self::assertInstanceOf(InsertMutation::class, $plan->mutation());
    }

    public function testRewriteAlterTableAddFulltextIndexThrows(): void
    {
        $shadowStore = new ShadowStore();
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();
        $def = $schemaParser->parse('CREATE TABLE users (id INT, name VARCHAR(255))');
        self::assertNotNull($def);
        $registry->register('users', $def);

        $rewriter = new MySqlRewriter($shadowStore, $registry);

        self::expectException(UnsupportedSqlException::class);
        $rewriter->rewrite('ALTER TABLE users ADD FULLTEXT INDEX ft_name (name)');
    }

    public function testRewriteCreateTableThatAlreadyExistsThrows(): void
    {
        $shadowStore = new ShadowStore();
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();
        $def = $schemaParser->parse('CREATE TABLE users (id INT)');
        self::assertNotNull($def);
        $registry->register('users', $def);

        $rewriter = new MySqlRewriter($shadowStore, $registry);

        self::expectException(\ZtdQuery\Exception\TableAlreadyExistsException::class);
        $rewriter->rewrite('CREATE TABLE users (id INT, name VARCHAR(255))');
    }

    public function testRewriteReplaceWithColumnsSucceeds(): void
    {
        $shadowStore = new ShadowStore();
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();
        $def = $schemaParser->parse('CREATE TABLE users (id INT, name VARCHAR(255))');
        self::assertNotNull($def);
        $registry->register('users', $def);

        $rewriter = new MySqlRewriter($shadowStore, $registry);

        $plan = $rewriter->rewrite("REPLACE INTO users (id, name) VALUES (1, 'Alice')");
        self::assertSame(QueryKind::WRITE_SIMULATED, $plan->kind());
        self::assertInstanceOf(ReplaceMutation::class, $plan->mutation());
    }

    public function testRewriteSelectWithUnknownTableThrows(): void
    {
        $shadowStore = new ShadowStore();
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();
        $def = $schemaParser->parse('CREATE TABLE known_table (id INT)');
        self::assertNotNull($def);
        $registry->register('known_table', $def);

        $rewriter = new MySqlRewriter($shadowStore, $registry);

        self::expectException(UnknownSchemaException::class);
        $rewriter->rewrite('SELECT * FROM unknown_table');
    }

    public function testRewriteSelectWithJoinedUnknownTableThrows(): void
    {
        $shadowStore = new ShadowStore();
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();
        $def = $schemaParser->parse('CREATE TABLE users (id INT)');
        self::assertNotNull($def);
        $registry->register('users', $def);

        $rewriter = new MySqlRewriter($shadowStore, $registry);

        self::expectException(UnknownSchemaException::class);
        $rewriter->rewrite('SELECT * FROM users JOIN unknown_orders ON users.id = unknown_orders.user_id');
    }

    public function testRewriteSelectNoSchemaContextDoesNotThrow(): void
    {
        $shadowStore = new ShadowStore();
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();

        $rewriter = new MySqlRewriter($shadowStore, $registry);

        $plan = $rewriter->rewrite('SELECT * FROM users');
        self::assertSame(QueryKind::READ, $plan->kind());
        self::assertSame('SELECT * FROM users', $plan->sql());
    }

    public function testRewriteAlterTableSetDefaultKeepsTheNewDefault(): void
    {
        $shadowStore = new ShadowStore();
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();
        $def = $schemaParser->parse('CREATE TABLE users (id INT, name VARCHAR(255) DEFAULT NULL)');
        self::assertNotNull($def);
        $registry->register('users', $def);

        $rewriter = new MySqlRewriter($shadowStore, $registry);

        $plan = $rewriter->rewrite("ALTER TABLE users ALTER COLUMN name SET DEFAULT 'test'");
        self::assertInstanceOf(AlterTableMutation::class, $plan->mutation());
        $plan->mutation()->apply($shadowStore, []);
        self::assertSame("'test'", $registry->get('users')?->columnDefaults['name'] ?? null);
    }

    public function testRewriteAlterTableOrderByThrows(): void
    {
        $shadowStore = new ShadowStore();
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();
        $def = $schemaParser->parse('CREATE TABLE users (id INT, name VARCHAR(255))');
        self::assertNotNull($def);
        $registry->register('users', $def);

        $rewriter = new MySqlRewriter($shadowStore, $registry);

        self::expectException(UnsupportedSqlException::class);
        $rewriter->rewrite('ALTER TABLE users ORDER BY name');
    }

    public function testRewriteAlterTableConvertToThrows(): void
    {
        $shadowStore = new ShadowStore();
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();
        $def = $schemaParser->parse('CREATE TABLE users (id INT, name VARCHAR(255))');
        self::assertNotNull($def);
        $registry->register('users', $def);

        $rewriter = new MySqlRewriter($shadowStore, $registry);

        self::expectException(UnsupportedSqlException::class);
        $rewriter->rewrite('ALTER TABLE users CONVERT TO CHARACTER SET utf8mb4');
    }

    public function testRewriteBuildTableContextWithRowsButNoDefinition(): void
    {
        $shadowStore = new ShadowStore();
        $shadowStore->set('users', [['id' => 1, 'name' => 'Alice'], ['id' => 2, 'name' => 'Bob', 'extra' => 'data']]);
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();

        $rewriter = new MySqlRewriter($shadowStore, $registry);

        $plan = $rewriter->rewrite('SELECT * FROM users');
        self::assertSame(QueryKind::READ, $plan->kind());
        self::assertStringContainsString('`users` AS', $plan->sql());
        self::assertStringContainsString('AS `id`', $plan->sql());
        self::assertStringContainsString('AS `name`', $plan->sql());
        self::assertStringContainsString('AS `extra`', $plan->sql());
    }

    public function testRewriteBuildTableContextWithDefinitionButNoRows(): void
    {
        $shadowStore = new ShadowStore();
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();
        $def = $schemaParser->parse('CREATE TABLE users (id INT, name VARCHAR(255))');
        self::assertNotNull($def);
        $registry->register('users', $def);

        $rewriter = new MySqlRewriter($shadowStore, $registry);

        $plan = $rewriter->rewrite('SELECT * FROM users');
        self::assertSame(QueryKind::READ, $plan->kind());
        self::assertStringContainsString('`users` AS', $plan->sql());
        self::assertStringContainsString('WHERE 0', $plan->sql());
    }

    public function testRewriteMultipleStatements(): void
    {
        $shadowStore = new ShadowStore();
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();
        $def = $schemaParser->parse('CREATE TABLE t (id INT)');
        self::assertNotNull($def);
        $registry->register('t', $def);

        $rewriter = new MySqlRewriter($shadowStore, $registry);

        self::expectException(UnsupportedSqlException::class);
        $rewriter->rewrite('SELECT 1; SELECT 2');
    }

    public function testRewriteEmptyStatementThrows(): void
    {
        $shadowStore = new ShadowStore();
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();

        $rewriter = new MySqlRewriter($shadowStore, $registry);

        self::expectException(UnsupportedSqlException::class);
        $rewriter->rewrite('');
    }

    public function testRewriteAlterTableRenameIndexThrows(): void
    {
        $shadowStore = new ShadowStore();
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();
        $def = $schemaParser->parse('CREATE TABLE t (id INT, name VARCHAR(255))');
        self::assertNotNull($def);
        $registry->register('t', $def);

        $rewriter = new MySqlRewriter($shadowStore, $registry);

        self::expectException(UnsupportedSqlException::class);
        $rewriter->rewrite('ALTER TABLE t RENAME INDEX idx_old TO idx_new');
    }

    public function testRewriteReplaceWithoutColumnsButWithShadowDataSucceeds(): void
    {
        $shadowStore = new ShadowStore();
        $shadowStore->set('users', [['id' => 1, 'name' => 'Alice']]);
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();

        $rewriter = new MySqlRewriter($shadowStore, $registry);

        $plan = $rewriter->rewrite("REPLACE INTO users VALUES (1, 'Bob')");
        self::assertSame(QueryKind::WRITE_SIMULATED, $plan->kind());
        self::assertInstanceOf(ReplaceMutation::class, $plan->mutation());
    }

    public function testRewriteReplaceWithoutColumnsButWithDefinitionSucceeds(): void
    {
        $shadowStore = new ShadowStore();
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();
        $def = $schemaParser->parse('CREATE TABLE users (id INT, name VARCHAR(255))');
        self::assertNotNull($def);
        $registry->register('users', $def);

        $rewriter = new MySqlRewriter($shadowStore, $registry);

        $plan = $rewriter->rewrite("REPLACE INTO users VALUES (1, 'Bob')");
        self::assertSame(QueryKind::WRITE_SIMULATED, $plan->kind());
        self::assertInstanceOf(ReplaceMutation::class, $plan->mutation());
    }

    public function testRewriteAlterTableAddPartitionThrows(): void
    {
        $shadowStore = new ShadowStore();
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();
        $def = $schemaParser->parse('CREATE TABLE users (id INT, name VARCHAR(255))');
        self::assertNotNull($def);
        $registry->register('users', $def);
        $rewriter = new MySqlRewriter($shadowStore, $registry);
        self::expectException(UnsupportedSqlException::class);
        $rewriter->rewrite('ALTER TABLE users ADD PARTITION (PARTITION p1 VALUES LESS THAN (100))');
    }

    public function testRewriteAlterTableDropPartitionThrows(): void
    {
        $shadowStore = new ShadowStore();
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();
        $def = $schemaParser->parse('CREATE TABLE users (id INT, name VARCHAR(255))');
        self::assertNotNull($def);
        $registry->register('users', $def);
        $rewriter = new MySqlRewriter($shadowStore, $registry);
        self::expectException(UnsupportedSqlException::class);
        $rewriter->rewrite('ALTER TABLE users DROP PARTITION p1');
    }

    public function testRewriteAlterTableCoalescePartitionThrows(): void
    {
        $shadowStore = new ShadowStore();
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();
        $def = $schemaParser->parse('CREATE TABLE users (id INT, name VARCHAR(255))');
        self::assertNotNull($def);
        $registry->register('users', $def);
        $rewriter = new MySqlRewriter($shadowStore, $registry);
        self::expectException(UnsupportedSqlException::class);
        $rewriter->rewrite('ALTER TABLE users COALESCE PARTITION 2');
    }

    public function testRewriteAlterTableAnalyzePartitionThrows(): void
    {
        $shadowStore = new ShadowStore();
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();
        $def = $schemaParser->parse('CREATE TABLE users (id INT, name VARCHAR(255))');
        self::assertNotNull($def);
        $registry->register('users', $def);
        $rewriter = new MySqlRewriter($shadowStore, $registry);
        self::expectException(UnsupportedSqlException::class);
        $rewriter->rewrite('ALTER TABLE users ANALYZE PARTITION p1');
    }

    public function testRewriteAlterTableCheckPartitionThrows(): void
    {
        $shadowStore = new ShadowStore();
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();
        $def = $schemaParser->parse('CREATE TABLE users (id INT, name VARCHAR(255))');
        self::assertNotNull($def);
        $registry->register('users', $def);
        $rewriter = new MySqlRewriter($shadowStore, $registry);
        self::expectException(UnsupportedSqlException::class);
        $rewriter->rewrite('ALTER TABLE users CHECK PARTITION p1');
    }

    public function testRewriteAlterTableOptimizePartitionThrows(): void
    {
        $shadowStore = new ShadowStore();
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();
        $def = $schemaParser->parse('CREATE TABLE users (id INT, name VARCHAR(255))');
        self::assertNotNull($def);
        $registry->register('users', $def);
        $rewriter = new MySqlRewriter($shadowStore, $registry);
        self::expectException(UnsupportedSqlException::class);
        $rewriter->rewrite('ALTER TABLE users OPTIMIZE PARTITION p1');
    }

    public function testRewriteAlterTableRebuildPartitionThrows(): void
    {
        $shadowStore = new ShadowStore();
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();
        $def = $schemaParser->parse('CREATE TABLE users (id INT, name VARCHAR(255))');
        self::assertNotNull($def);
        $registry->register('users', $def);
        $rewriter = new MySqlRewriter($shadowStore, $registry);
        self::expectException(UnsupportedSqlException::class);
        $rewriter->rewrite('ALTER TABLE users REBUILD PARTITION p1');
    }

    public function testRewriteAlterTableRepairPartitionThrows(): void
    {
        $shadowStore = new ShadowStore();
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();
        $def = $schemaParser->parse('CREATE TABLE users (id INT, name VARCHAR(255))');
        self::assertNotNull($def);
        $registry->register('users', $def);
        $rewriter = new MySqlRewriter($shadowStore, $registry);
        self::expectException(UnsupportedSqlException::class);
        $rewriter->rewrite('ALTER TABLE users REPAIR PARTITION p1');
    }

    public function testRewriteAlterTableAddSpatialIndexThrows(): void
    {
        $shadowStore = new ShadowStore();
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();
        $def = $schemaParser->parse('CREATE TABLE users (id INT, name VARCHAR(255))');
        self::assertNotNull($def);
        $registry->register('users', $def);
        $rewriter = new MySqlRewriter($shadowStore, $registry);
        self::expectException(UnsupportedSqlException::class);
        $rewriter->rewrite('ALTER TABLE users ADD SPATIAL INDEX sp_name (name)');
    }

    public function testRewriteAlterTableAddCheckConstraintIsSimulated(): void
    {
        $shadowStore = new ShadowStore();
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();
        $def = $schemaParser->parse('CREATE TABLE users (id INT, name VARCHAR(255))');
        self::assertNotNull($def);
        $registry->register('users', $def);
        $rewriter = new MySqlRewriter($shadowStore, $registry);
        $plan = $rewriter->rewrite('ALTER TABLE users ADD CONSTRAINT ck_name CHECK (id > 0)');
        self::assertInstanceOf(AlterTableMutation::class, $plan->mutation());
    }

    public function testRewriteAlterTableDropConstraintIsSimulated(): void
    {
        $shadowStore = new ShadowStore();
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();
        $def = $schemaParser->parse('CREATE TABLE users (id INT, name VARCHAR(255), CONSTRAINT ck_name CHECK (id > 0))');
        self::assertNotNull($def);
        $registry->register('users', $def);
        $rewriter = new MySqlRewriter($shadowStore, $registry);
        $plan = $rewriter->rewrite('ALTER TABLE users DROP CONSTRAINT ck_name');
        self::assertInstanceOf(AlterTableMutation::class, $plan->mutation());
    }

    public function testRewriteAlterTableAddKeyThrows(): void
    {
        $shadowStore = new ShadowStore();
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();
        $def = $schemaParser->parse('CREATE TABLE users (id INT, name VARCHAR(255))');
        self::assertNotNull($def);
        $registry->register('users', $def);
        $rewriter = new MySqlRewriter($shadowStore, $registry);
        self::expectException(UnsupportedSqlException::class);
        $rewriter->rewrite('ALTER TABLE users ADD KEY idx_name (name)');
    }

    public function testRewriteAlterTableDropKeyThrows(): void
    {
        $shadowStore = new ShadowStore();
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();
        $def = $schemaParser->parse('CREATE TABLE users (id INT, name VARCHAR(255))');
        self::assertNotNull($def);
        $registry->register('users', $def);
        $rewriter = new MySqlRewriter($shadowStore, $registry);
        self::expectException(UnsupportedSqlException::class);
        $rewriter->rewrite('ALTER TABLE users DROP KEY idx_name');
    }

    public function testRewriteAlterTableRenameKeyThrows(): void
    {
        $shadowStore = new ShadowStore();
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();
        $def = $schemaParser->parse('CREATE TABLE users (id INT, name VARCHAR(255))');
        self::assertNotNull($def);
        $registry->register('users', $def);
        $rewriter = new MySqlRewriter($shadowStore, $registry);
        self::expectException(UnsupportedSqlException::class);
        $rewriter->rewrite('ALTER TABLE users RENAME KEY old_idx TO new_idx');
    }

    public function testRewriteAlterTableEngineThrows(): void
    {
        $shadowStore = new ShadowStore();
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();
        $def = $schemaParser->parse('CREATE TABLE users (id INT, name VARCHAR(255))');
        self::assertNotNull($def);
        $registry->register('users', $def);
        $rewriter = new MySqlRewriter($shadowStore, $registry);
        self::expectException(UnsupportedSqlException::class);
        $rewriter->rewrite('ALTER TABLE users ENGINE = InnoDB');
    }

    public function testRewriteSelectWithUnknownTableThrowsWhenSchemaContextExists(): void
    {
        $schemaParser = new MySqlSchemaParser();
        $shadowStore = new ShadowStore();
        $registry = new TableDefinitionRegistry();
        $def = $schemaParser->parse('CREATE TABLE users (id INT, name VARCHAR(255))');
        self::assertNotNull($def);
        $registry->register('users', $def);

        $rewriter = new MySqlRewriter($shadowStore, $registry);

        self::expectException(UnknownSchemaException::class);
        $rewriter->rewrite('SELECT * FROM unknown_table');
    }

    public function testRewriteSelectWithUnknownJoinTableThrowsWhenSchemaContextExists(): void
    {
        $schemaParser = new MySqlSchemaParser();
        $shadowStore = new ShadowStore();
        $registry = new TableDefinitionRegistry();
        $def = $schemaParser->parse('CREATE TABLE users (id INT, name VARCHAR(255))');
        self::assertNotNull($def);
        $registry->register('users', $def);

        $rewriter = new MySqlRewriter($shadowStore, $registry);

        self::expectException(UnknownSchemaException::class);
        $rewriter->rewrite('SELECT * FROM users JOIN unknown_table ON users.id = unknown_table.user_id');
    }

    public function testBuildTableContextIncludesRegistryDefinitionsNotInStore(): void
    {
        $schemaParser = new MySqlSchemaParser();
        $shadowStore = new ShadowStore();
        $registry = new TableDefinitionRegistry();
        $def = $schemaParser->parse('CREATE TABLE users (id INT, name VARCHAR(255))');
        self::assertNotNull($def);
        $registry->register('users', $def);

        $rewriter = new MySqlRewriter($shadowStore, $registry);

        $plan = $rewriter->rewrite("INSERT INTO users (id, name) VALUES (1, 'Alice')");
        self::assertSame(QueryKind::WRITE_SIMULATED, $plan->kind());
        self::assertNotNull($plan->mutation());
    }

    public function testRewriteReplaceIntoATableOfASessionThatKnowsNoRelationIsAnUnknownTable(): void
    {
        $schemaParser = new MySqlSchemaParser();
        $shadowStore = new ShadowStore();
        $registry = new TableDefinitionRegistry();

        $rewriter = new MySqlRewriter($shadowStore, $registry);

        self::expectException(UnknownSchemaException::class);
        $rewriter->rewrite("REPLACE INTO users VALUES (1, 'Bob')");
    }

    public function testRewriteReplaceWithColumnsExplicitDoesNotThrow(): void
    {
        $shadowStore = new ShadowStore();
        $schemaParser = new MySqlSchemaParser();
        $registry = new TableDefinitionRegistry();
        $def = $schemaParser->parse('CREATE TABLE users (id INT, name VARCHAR(255))');
        self::assertNotNull($def);
        $registry->register('users', $def);
        $rewriter = new MySqlRewriter($shadowStore, $registry);
        $plan = $rewriter->rewrite("REPLACE INTO users (id, name) VALUES (1, 'Bob')");
        self::assertSame(QueryKind::WRITE_SIMULATED, $plan->kind());
    }

    public function testRewriteReplaceWithStoreDataDoesNotThrow(): void
    {
        $schemaParser = new MySqlSchemaParser();
        $shadowStore = new ShadowStore();
        $shadowStore->set('users', [['id' => 1, 'name' => 'Alice']]);
        $registry = new TableDefinitionRegistry();

        $rewriter = new MySqlRewriter($shadowStore, $registry);

        $plan = $rewriter->rewrite("REPLACE INTO users VALUES (1, 'Bob')");
        self::assertSame(QueryKind::WRITE_SIMULATED, $plan->kind());
    }

    public function testBuildTableContextColumnsFromStoreRowKeys(): void
    {
        $schemaParser = new MySqlSchemaParser();
        $shadowStore = new ShadowStore();
        $shadowStore->set('users', [['id' => 1, 'name' => 'Alice']]);
        $registry = new TableDefinitionRegistry();

        $rewriter = new MySqlRewriter($shadowStore, $registry);

        $plan = $rewriter->rewrite("UPDATE users SET name = 'Bob' WHERE id = 1");
        self::assertSame(QueryKind::WRITE_SIMULATED, $plan->kind());
        $sql = $plan->sql();
        self::assertStringContainsString('AS `id`', $sql);
        self::assertStringContainsString('AS `name`', $sql);
    }

    public function testRewriteDeleteEnsuresDmlTablesArePresentInStore(): void
    {
        $schemaParser = new MySqlSchemaParser();
        $shadowStore = new ShadowStore();
        $registry = new TableDefinitionRegistry();
        $def = $schemaParser->parse('CREATE TABLE users (id INT PRIMARY KEY, name VARCHAR(255))');
        self::assertNotNull($def);
        $registry->register('users', $def);

        $rewriter = new MySqlRewriter($shadowStore, $registry);

        $plan = $rewriter->rewrite('DELETE FROM users WHERE id = 1');
        self::assertSame(QueryKind::WRITE_SIMULATED, $plan->kind());
        self::assertNotNull($plan->mutation());
    }

    public function testRewriteReplaceWithoutColumnsIntoASessionThatKnowsNoRelationIsAnUnknownTable(): void
    {
        $schemaParser = new MySqlSchemaParser();
        $shadowStore = new ShadowStore();
        $registry = new TableDefinitionRegistry();

        $rewriter = new MySqlRewriter($shadowStore, $registry);

        self::expectException(UnknownSchemaException::class);
        $rewriter->rewrite("REPLACE INTO t VALUES (1, 'Alice')");
    }

    public function testRewriteReplaceWithColumnsIntoASessionThatKnowsNoRelationIsAnUnknownTable(): void
    {
        $rewriter = new MySqlRewriter(new ShadowStore(), new TableDefinitionRegistry());

        $this->expectException(UnknownSchemaException::class);
        $this->expectExceptionMessage('Unknown table: t');

        $rewriter->rewrite("REPLACE INTO t (id, name) VALUES (1, 'Alice')");
    }

    public function testRewriteReplaceWithStoreContextDoesNotThrow(): void
    {
        $schemaParser = new MySqlSchemaParser();
        $shadowStore = new ShadowStore();
        $shadowStore->set('t', [['id' => 1, 'name' => 'old']]);
        $registry = new TableDefinitionRegistry();

        $rewriter = new MySqlRewriter($shadowStore, $registry);

        $plan = $rewriter->rewrite("REPLACE INTO t VALUES (1, 'Alice')");
        self::assertSame(QueryKind::WRITE_SIMULATED, $plan->kind());
    }

    public function testRewriteAlterTableOrderByThrowsUnsupported(): void
    {
        $schemaParser = new MySqlSchemaParser();
        $shadowStore = new ShadowStore();
        $registry = new TableDefinitionRegistry();
        $def = $schemaParser->parse('CREATE TABLE t (id INT, val INT)');
        self::assertNotNull($def);
        $registry->register('t', $def);

        $rewriter = new MySqlRewriter($shadowStore, $registry);

        self::expectException(UnsupportedSqlException::class);
        $rewriter->rewrite('ALTER TABLE t ORDER BY id');
    }

    public function testRewriteAlterTableAddIndexThrowsUnsupported(): void
    {
        $schemaParser = new MySqlSchemaParser();
        $shadowStore = new ShadowStore();
        $registry = new TableDefinitionRegistry();
        $def = $schemaParser->parse('CREATE TABLE t (id INT, val INT)');
        self::assertNotNull($def);
        $registry->register('t', $def);

        $rewriter = new MySqlRewriter($shadowStore, $registry);

        self::expectException(UnsupportedSqlException::class);
        $rewriter->rewrite('ALTER TABLE t ADD INDEX idx_val (val)');
    }

    public function testRewriteAlterTableDropIndexThrowsUnsupported(): void
    {
        $schemaParser = new MySqlSchemaParser();
        $shadowStore = new ShadowStore();
        $registry = new TableDefinitionRegistry();
        $def = $schemaParser->parse('CREATE TABLE t (id INT, val INT)');
        self::assertNotNull($def);
        $registry->register('t', $def);

        $rewriter = new MySqlRewriter($shadowStore, $registry);

        self::expectException(UnsupportedSqlException::class);
        $rewriter->rewrite('ALTER TABLE t DROP INDEX idx_val');
    }

    public function testRewriteAlterTableRenameIndexThrowsUnsupported(): void
    {
        $schemaParser = new MySqlSchemaParser();
        $shadowStore = new ShadowStore();
        $registry = new TableDefinitionRegistry();
        $def = $schemaParser->parse('CREATE TABLE t (id INT, val INT)');
        self::assertNotNull($def);
        $registry->register('t', $def);

        $rewriter = new MySqlRewriter($shadowStore, $registry);

        self::expectException(UnsupportedSqlException::class);
        $rewriter->rewrite('ALTER TABLE t RENAME INDEX idx_old TO idx_new');
    }

    public function testRewriteSelectWithJoinDetectsUnknownJoinTable(): void
    {
        $schemaParser = new MySqlSchemaParser();
        $shadowStore = new ShadowStore();
        $registry = new TableDefinitionRegistry();
        $def = $schemaParser->parse('CREATE TABLE users (id INT)');
        self::assertNotNull($def);
        $registry->register('users', $def);

        $rewriter = new MySqlRewriter($shadowStore, $registry);

        self::expectException(UnknownSchemaException::class);
        $rewriter->rewrite('SELECT * FROM users JOIN orders ON users.id = orders.user_id');
    }

    public function testRewriteSelectNoSchemaContextDoesNotCheckUnknownTables(): void
    {
        $schemaParser = new MySqlSchemaParser();
        $shadowStore = new ShadowStore();
        $registry = new TableDefinitionRegistry();

        $rewriter = new MySqlRewriter($shadowStore, $registry);

        $plan = $rewriter->rewrite('SELECT * FROM nonexistent');
        self::assertSame(QueryKind::READ, $plan->kind());
        self::assertSame('SELECT * FROM nonexistent', $plan->sql());
    }

    public function testRewriteBuildTableContextMergesExtraColumnKeysFromRows(): void
    {
        $schemaParser = new MySqlSchemaParser();
        $shadowStore = new ShadowStore();
        $shadowStore->set('t', [
            ['id' => 1, 'name' => 'a'],
            ['id' => 2, 'name' => 'b', 'extra' => 'val'],
        ]);
        $registry = new TableDefinitionRegistry();

        $rewriter = new MySqlRewriter($shadowStore, $registry);

        $plan = $rewriter->rewrite('SELECT * FROM t');
        self::assertStringContainsString('AS `extra`', $plan->sql());
        self::assertStringContainsString('AS `id`', $plan->sql());
        self::assertStringContainsString('AS `name`', $plan->sql());
    }

    public function testRewriteCreateTableAsSelectTransformsSelectPart(): void
    {
        $schemaParser = new MySqlSchemaParser();
        $shadowStore = new ShadowStore();
        $shadowStore->set('src', [['id' => 1, 'name' => 'Alice']]);
        $registry = new TableDefinitionRegistry();
        $def = $schemaParser->parse('CREATE TABLE src (id INT, name VARCHAR(255))');
        self::assertNotNull($def);
        $registry->register('src', $def);

        $rewriter = new MySqlRewriter($shadowStore, $registry);

        $plan = $rewriter->rewrite('CREATE TABLE dest AS SELECT id, name FROM src');
        self::assertSame(QueryKind::DDL_SIMULATED, $plan->kind());
        self::assertNotNull($plan->mutation());
        self::assertStringContainsString('WITH `src` AS', $plan->sql());
    }

    public function testRewriteTruncateReturnsFalseSelect(): void
    {
        $schemaParser = new MySqlSchemaParser();
        $shadowStore = new ShadowStore();
        $registry = new TableDefinitionRegistry();
        $def = $schemaParser->parse('CREATE TABLE t (id INT)');
        self::assertNotNull($def);
        $registry->register('t', $def);

        $rewriter = new MySqlRewriter($shadowStore, $registry);

        $plan = $rewriter->rewrite('TRUNCATE TABLE t');
        self::assertSame(QueryKind::WRITE_SIMULATED, $plan->kind());
        self::assertSame('SELECT 1 FROM DUAL WHERE FALSE', $plan->sql());
        self::assertNotNull($plan->mutation());
        self::assertInstanceOf(TruncateMutation::class, $plan->mutation());
    }

    public function testUpdateDoesNotPromoteMaterializedUnknownTable(): void
    {
        $store = new ShadowStore();
        $store->insert('late_table', [['id' => 1, 'name' => 'Alice']]);
        $registry = new TableDefinitionRegistry();
        $schemaParser = new MySqlSchemaParser();
        $rewriter = new MySqlRewriter($store, $registry);


        try {
            $rewriter->rewrite("UPDATE late_table SET name = 'Bob' WHERE id = 1");
            self::fail('Expected an unknown schema exception.');
        } catch (UnknownSchemaException) {
            self::assertSame(ShadowTableState::Materialized, $store->state('late_table'));
        }
    }

    public function testSplitStatements(): void
    {
        $store = new ShadowStore();
        $registry = new TableDefinitionRegistry();
        $schemaParser = new MySqlSchemaParser();
        $rewriter = new MySqlRewriter($store, $registry);

        self::assertSame(['SELECT 1', "SELECT ';'"], $rewriter->splitStatements("SELECT 1; SELECT ';'"));
    }

    public function testTransactionStatement(): void
    {
        $store = new ShadowStore();
        $registry = new TableDefinitionRegistry();
        $schemaParser = new MySqlSchemaParser();
        $rewriter = new MySqlRewriter($store, $registry);

        self::assertNotNull($rewriter->transactionStatement('BEGIN'));
        self::assertNull($rewriter->transactionStatement('SELECT 1'));
    }

    public function testEmptyResultSelect(): void
    {
        $store = new ShadowStore();
        $registry = new TableDefinitionRegistry();
        $schemaParser = new MySqlSchemaParser();
        $rewriter = new MySqlRewriter($store, $registry);

        self::assertSame('SELECT 1 FROM DUAL WHERE FALSE', $rewriter->emptyResultSelect());
    }

    public function testCommitRewriteState(): void
    {
        $store = new ShadowStore();
        $registry = new TableDefinitionRegistry();
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE users (id INT AUTO_INCREMENT PRIMARY KEY, name TEXT)');
        self::assertNotNull($definition);
        $registry->register('users', $definition);
        $schemaParser = new MySqlSchemaParser();
        $rewriter = new MySqlRewriter($store, $registry);

        $first = $rewriter->rewrite("INSERT INTO users (name) VALUES ('a')");
        $rewriter->commitRewriteState();
        $second = $rewriter->rewrite("INSERT INTO users (name) VALUES ('b')");
        self::assertStringContainsString('CAST(1 AS SIGNED) AS `id`', $first->sql());
        self::assertStringContainsString('CAST(2 AS SIGNED) AS `id`', $second->sql());
    }

    public function testCommitRewriteStateMovesTheCounterPastTheKeysTheStatementReservedAndHeld(): void
    {
        $registry = new TableDefinitionRegistry();
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE users (id INT AUTO_INCREMENT PRIMARY KEY, name TEXT)');
        self::assertNotNull($definition);
        $registry->register('users', $definition);
        $rewriter = new MySqlRewriter(new ShadowStore(), $registry);

        $rewriter->rewrite("INSERT INTO users (id, name) SELECT NULL, 'a' UNION ALL SELECT NULL, 'b'");
        $rewriter->commitRewriteState(new GeneratedKeys('users', 'id', 0, [[1, true], [2, true]]));
        $reserved = $rewriter->rewrite("INSERT INTO users (name) VALUES ('c')")->sql();
        $rewriter->commitRewriteState(new GeneratedKeys('users', 'id', 1, [[9, false]]));
        $given = $rewriter->rewrite("INSERT INTO users (name) VALUES ('d')")->sql();

        self::assertStringContainsString('CAST(4 AS SIGNED) AS `id`', $reserved);
        self::assertStringContainsString('CAST(10 AS SIGNED) AS `id`', $given);
    }

    public function testSelectReturnsReadKind(): void
    {
        $store = new ShadowStore();
        $registry = new TableDefinitionRegistry();
        $schemaParser = new MySqlSchemaParser();
        $definition = $schemaParser->parse('CREATE TABLE users (id INT NOT NULL AUTO_INCREMENT, name VARCHAR(255) NOT NULL, email VARCHAR(255) NOT NULL, PRIMARY KEY (id))');
        self::assertNotNull($definition);
        $registry->register('users', $definition);
        $rewriter = new MySqlRewriter($store, $registry);

        $plan = $rewriter->rewrite('SELECT id, name, email FROM users WHERE id = 1');
        self::assertSame(QueryKind::READ, $plan->kind());
    }

    public function testInsertReturnsWriteSimulatedWithMutation(): void
    {
        $store = new ShadowStore();
        $registry = new TableDefinitionRegistry();
        $schemaParser = new MySqlSchemaParser();
        $definition = $schemaParser->parse('CREATE TABLE users (id INT NOT NULL AUTO_INCREMENT, name VARCHAR(255) NOT NULL, email VARCHAR(255) NOT NULL, PRIMARY KEY (id))');
        self::assertNotNull($definition);
        $registry->register('users', $definition);
        $rewriter = new MySqlRewriter($store, $registry);

        $plan = $rewriter->rewrite("INSERT INTO users (id, name, email) VALUES (1, 'Alice', 'alice@example.com')");
        self::assertSame(QueryKind::WRITE_SIMULATED, $plan->kind());
        self::assertNotNull($plan->mutation());
        self::assertInstanceOf(InsertMutation::class, $plan->mutation());
        self::assertSame('users', $plan->mutation()->tableName());
    }

    public function testUpdateReturnsWriteSimulatedWithMutation(): void
    {
        $store = new ShadowStore();
        $store->set('users', [['id' => 1, 'name' => 'Alice', 'email' => 'alice@example.com']]);
        $registry = new TableDefinitionRegistry();
        $schemaParser = new MySqlSchemaParser();
        $definition = $schemaParser->parse('CREATE TABLE users (id INT NOT NULL AUTO_INCREMENT, name VARCHAR(255) NOT NULL, email VARCHAR(255) NOT NULL, PRIMARY KEY (id))');
        self::assertNotNull($definition);
        $registry->register('users', $definition);
        $rewriter = new MySqlRewriter($store, $registry);

        $plan = $rewriter->rewrite("UPDATE users SET name = 'Bob' WHERE id = 1");
        self::assertSame(QueryKind::WRITE_SIMULATED, $plan->kind());
        self::assertNotNull($plan->mutation());
        self::assertInstanceOf(UpdateMutation::class, $plan->mutation());
        self::assertSame('users', $plan->mutation()->tableName());
    }

    public function testDeleteReturnsWriteSimulatedWithMutation(): void
    {
        $store = new ShadowStore();
        $store->set('users', [['id' => 1, 'name' => 'Alice', 'email' => 'alice@example.com']]);
        $registry = new TableDefinitionRegistry();
        $schemaParser = new MySqlSchemaParser();
        $definition = $schemaParser->parse('CREATE TABLE users (id INT NOT NULL AUTO_INCREMENT, name VARCHAR(255) NOT NULL, email VARCHAR(255) NOT NULL, PRIMARY KEY (id))');
        self::assertNotNull($definition);
        $registry->register('users', $definition);
        $rewriter = new MySqlRewriter($store, $registry);

        $plan = $rewriter->rewrite('DELETE FROM users WHERE id = 1');
        self::assertSame(QueryKind::WRITE_SIMULATED, $plan->kind());
        self::assertNotNull($plan->mutation());
        self::assertInstanceOf(DeleteMutation::class, $plan->mutation());
        self::assertSame('users', $plan->mutation()->tableName());
    }

    public function testCreateTableReturnsDdlSimulated(): void
    {
        $store = new ShadowStore();
        $registry = new TableDefinitionRegistry();
        $schemaParser = new MySqlSchemaParser();
        $definition = $schemaParser->parse('CREATE TABLE users (id INT NOT NULL AUTO_INCREMENT, name VARCHAR(255) NOT NULL, email VARCHAR(255) NOT NULL, PRIMARY KEY (id))');
        self::assertNotNull($definition);
        $registry->register('users', $definition);
        $rewriter = new MySqlRewriter($store, $registry);

        $plan = $rewriter->rewrite('CREATE TABLE orders (id INT PRIMARY KEY, amount DECIMAL(10,2))');
        self::assertSame(QueryKind::DDL_SIMULATED, $plan->kind());
    }

    public function testDropTableReturnsDdlSimulated(): void
    {
        $store = new ShadowStore();
        $registry = new TableDefinitionRegistry();
        $schemaParser = new MySqlSchemaParser();
        $definition = $schemaParser->parse('CREATE TABLE users (id INT NOT NULL AUTO_INCREMENT, name VARCHAR(255) NOT NULL, email VARCHAR(255) NOT NULL, PRIMARY KEY (id))');
        self::assertNotNull($definition);
        $registry->register('users', $definition);
        $rewriter = new MySqlRewriter($store, $registry);

        $plan = $rewriter->rewrite('DROP TABLE IF EXISTS orders');
        self::assertSame(QueryKind::DDL_SIMULATED, $plan->kind());
    }

    public function testUnsupportedSqlThrowsException(): void
    {
        $store = new ShadowStore();
        $registry = new TableDefinitionRegistry();
        $schemaParser = new MySqlSchemaParser();
        $definition = $schemaParser->parse('CREATE TABLE users (id INT NOT NULL AUTO_INCREMENT, name VARCHAR(255) NOT NULL, email VARCHAR(255) NOT NULL, PRIMARY KEY (id))');
        self::assertNotNull($definition);
        $registry->register('users', $definition);
        $rewriter = new MySqlRewriter($store, $registry);

        $this->expectException(UnsupportedSqlException::class);
        $rewriter->rewrite('CREATE DATABASE test_db');
    }

    public function testEmptyInputThrowsException(): void
    {
        $store = new ShadowStore();
        $registry = new TableDefinitionRegistry();
        $schemaParser = new MySqlSchemaParser();
        $definition = $schemaParser->parse('CREATE TABLE users (id INT NOT NULL AUTO_INCREMENT, name VARCHAR(255) NOT NULL, email VARCHAR(255) NOT NULL, PRIMARY KEY (id))');
        self::assertNotNull($definition);
        $registry->register('users', $definition);
        $rewriter = new MySqlRewriter($store, $registry);

        $this->expectException(UnsupportedSqlException::class);
        $rewriter->rewrite('');
    }

    public function testRewriteIsDeterministic(): void
    {
        $store = new ShadowStore();
        $store->set('users', [['id' => 1, 'name' => 'Alice', 'email' => 'alice@example.com']]);
        $registry = new TableDefinitionRegistry();
        $schemaParser = new MySqlSchemaParser();
        $definition = $schemaParser->parse('CREATE TABLE users (id INT NOT NULL AUTO_INCREMENT, name VARCHAR(255) NOT NULL, email VARCHAR(255) NOT NULL, PRIMARY KEY (id))');
        self::assertNotNull($definition);
        $registry->register('users', $definition);
        $rewriter = new MySqlRewriter($store, $registry);

        $plan1 = $rewriter->rewrite('SELECT id, name, email FROM users WHERE id = 1');
        $plan2 = $rewriter->rewrite('SELECT id, name, email FROM users WHERE id = 1');
        self::assertSame($plan1->sql(), $plan2->sql());
        self::assertSame($plan1->kind(), $plan2->kind());
    }

    public function testReadPlanHasNoMutation(): void
    {
        $store = new ShadowStore();
        $registry = new TableDefinitionRegistry();
        $schemaParser = new MySqlSchemaParser();
        $definition = $schemaParser->parse('CREATE TABLE users (id INT NOT NULL AUTO_INCREMENT, name VARCHAR(255) NOT NULL, email VARCHAR(255) NOT NULL, PRIMARY KEY (id))');
        self::assertNotNull($definition);
        $registry->register('users', $definition);
        $rewriter = new MySqlRewriter($store, $registry);

        $plan = $rewriter->rewrite('SELECT id, name, email FROM users WHERE id = 1');
        self::assertSame(QueryKind::READ, $plan->kind());
        self::assertNull($plan->mutation());
    }

    public function testWritePlanHasNonNullMutation(): void
    {
        $store = new ShadowStore();
        $registry = new TableDefinitionRegistry();
        $schemaParser = new MySqlSchemaParser();
        $definition = $schemaParser->parse('CREATE TABLE users (id INT NOT NULL AUTO_INCREMENT, name VARCHAR(255) NOT NULL, email VARCHAR(255) NOT NULL, PRIMARY KEY (id))');
        self::assertNotNull($definition);
        $registry->register('users', $definition);
        $rewriter = new MySqlRewriter($store, $registry);

        $plan = $rewriter->rewrite("INSERT INTO users (id, name, email) VALUES (1, 'Alice', 'alice@example.com')");
        self::assertSame(QueryKind::WRITE_SIMULATED, $plan->kind());
        self::assertNotNull($plan->mutation());
        self::assertInstanceOf(InsertMutation::class, $plan->mutation());
    }

    public function testRewriteOutputIsNonEmpty(): void
    {
        $store = new ShadowStore();
        $registry = new TableDefinitionRegistry();
        $schemaParser = new MySqlSchemaParser();
        $definition = $schemaParser->parse('CREATE TABLE users (id INT NOT NULL AUTO_INCREMENT, name VARCHAR(255) NOT NULL, email VARCHAR(255) NOT NULL, PRIMARY KEY (id))');
        self::assertNotNull($definition);
        $registry->register('users', $definition);
        $rewriter = new MySqlRewriter($store, $registry);

        $plan = $rewriter->rewrite('SELECT id, name, email FROM users WHERE id = 1');
        self::assertNotEmpty($plan->sql());
        self::assertStringContainsString('SELECT', strtoupper($plan->sql()));
    }

    public function testInsertRewriteOutputContainsSelect(): void
    {
        $store = new ShadowStore();
        $registry = new TableDefinitionRegistry();
        $schemaParser = new MySqlSchemaParser();
        $definition = $schemaParser->parse('CREATE TABLE users (id INT NOT NULL AUTO_INCREMENT, name VARCHAR(255) NOT NULL, email VARCHAR(255) NOT NULL, PRIMARY KEY (id))');
        self::assertNotNull($definition);
        $registry->register('users', $definition);
        $rewriter = new MySqlRewriter($store, $registry);

        $plan = $rewriter->rewrite("INSERT INTO users (id, name, email) VALUES (1, 'Alice', 'alice@example.com')");
        self::assertSame(QueryKind::WRITE_SIMULATED, $plan->kind());
        self::assertMatchesRegularExpression('/^(?:WITH\b|SELECT\b)/i', $plan->sql(), 'INSERT rewrite must produce a result-select query starting with SELECT or WITH...SELECT');
    }

    public function testCheckQueryAsksAboutTheConstraintsInTheOrderOfTheirNamesIgnoringCase(): void
    {
        $registry = new TableDefinitionRegistry();
        $registry->register('t', new \ZtdQuery\Schema\TableDefinition(['qty'], ['qty' => 'INT'], [], [], []));
        $store = new ShadowStore();
        $store->set('t', [['qty' => 20]]);
        $rewriter = new MySqlRewriter($store, $registry);

        $query = $rewriter->checkQuery('t', [3 => new \ZtdQuery\Schema\CheckConstraint('b', 'qty > 0'), 7 => new \ZtdQuery\Schema\CheckConstraint('A', 'qty < 9')]);

        self::assertStringContainsString('CASE MIN(CASE WHEN NOT (qty < 9) THEN 0 WHEN NOT (qty > 0) THEN 1 END) WHEN 0 THEN 7 WHEN 1 THEN 3 END', $query);
        self::assertStringContainsString('20', $query);
    }

    public function testFailingRowQueryIsNullAsTheRefusalDoesNotDescribeTheRow(): void
    {
        self::assertNull((new MySqlRewriter(new ShadowStore(), new TableDefinitionRegistry()))->failingRowQuery('t', ['id']));
    }

    public function testCheckViolationRefusesTheWriteWithError3819(): void
    {
        $rewriter = new MySqlRewriter(new ShadowStore(), new TableDefinitionRegistry());

        $refusal = $rewriter->checkViolation('INSERT INTO t VALUES (-1)', 't', new \ZtdQuery\Schema\CheckConstraint('t_chk_1', 'qty > 0'), false);

        self::assertInstanceOf(\ZtdQuery\Exception\Constraint\CheckViolationException::class, $refusal);
        self::assertSame("Check constraint 't_chk_1' is violated.", $refusal->getMessage());
        self::assertSame('HY000', $refusal->getSqlState());
        self::assertSame(3819, $refusal->getDriverErrorCode());
    }

    public function testCheckViolationNamesTheConstraintAnIgnoringStatementBreaks(): void
    {
        $rewriter = new MySqlRewriter(new ShadowStore(), new TableDefinitionRegistry());

        $refusal = $rewriter->checkViolation('INSERT IGNORE INTO t VALUES (-1)', 't', new \ZtdQuery\Schema\CheckConstraint('t_chk_1', 'qty > 0'), false);

        self::assertSame("Check constraint 't_chk_1' is violated.", $refusal->getMessage());
    }

    public function testRefusalWordsARefusalAsMySqlWordsTheSameError(): void
    {
        $rewriter = new MySqlRewriter(new ShadowStore(), new TableDefinitionRegistry());

        $error = $rewriter->refusal(new \ZtdQuery\Exception\NotNullViolationException('INSERT INTO t VALUES (NULL)', 't', 'id'));

        self::assertEquals(new \ZtdQuery\Exception\Database\DatabaseError('23000', 1048, "Column 'id' cannot be null"), $error);
    }

    public function testRaisedRefusalIsNullForEveryMessage(): void
    {
        $rewriter = new MySqlRewriter(new ShadowStore(), new TableDefinitionRegistry());

        self::assertNull($rewriter->raisedRefusal("Unknown column 'x' in 'field list'"));
    }

    public function testInsertIdOfAnswersTheFirstKeyAStatementGeneratedAndZeroAfterAnUpdate(): void
    {
        $rewriter = new MySqlRewriter(new ShadowStore(), new TableDefinitionRegistry());
        $table = new \ZtdQuery\Schema\TableDefinition(['id'], [], ['id'], [], [], identityStrategies: ['id' => \ZtdQuery\Schema\Key\IdentityGenerationStrategy::Sequence]);
        $inserted = new \ZtdQuery\Shadow\Mutation\MutationImpact(new InsertMutation('t'), [], [], [['id' => 1], ['id' => 2]]);
        $updated = new \ZtdQuery\Shadow\Mutation\MutationImpact(new UpdateMutation('t', ['id']), [['id' => 1]], [], [['id' => 1]]);

        self::assertSame('1', $rewriter->insertIdOf(1, $inserted, $table));
        self::assertSame('0', $rewriter->insertIdOf(null, $updated, $table));
    }
}
