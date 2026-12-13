<?php

declare(strict_types=1);

namespace Tests\Unit\Rewrite\Analysis;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use ZtdQuery\Exception\RemovedTableException;
use ZtdQuery\Platform\MySql\Rewrite\Analysis\RemovedTables;
use ZtdQuery\Platform\MySql\Rewrite\Analysis\SessionCatalog;
use ZtdQuery\Platform\MySql\Rewrite\Shadow\ShadowRelations;
use ZtdQuery\Platform\MySql\Schema\MySqlSchemaParser;
use ZtdQuery\Platform\MySql\Sql\Analysis\MySqlStatementAnalyzer;
use ZtdQuery\Platform\MySql\Sql\Analysis\TableDeclarations;
use ZtdQuery\Schema\TableDefinitionRegistry;
use ZtdQuery\Schema\ViewDefinitionSet;
use ZtdQuery\Shadow\ShadowStore;

#[CoversClass(RemovedTables::class)]
#[UsesClass(MySqlStatementAnalyzer::class)]
#[UsesClass(MySqlSchemaParser::class)]
#[UsesClass(SessionCatalog::class)]
#[UsesClass(TableDeclarations::class)]
#[UsesClass(ShadowRelations::class)]
final class RemovedTablesTest extends TestCase
{
    #[TestWith(['SELECT * FROM users', 'users'])]
    #[TestWith(['SELECT * FROM USERS', 'USERS'])]
    #[TestWith(['SELECT * FROM app.users', 'users'])]
    #[TestWith(['SELECT o.id FROM orders o JOIN users u ON u.id = o.id', 'users'])]
    #[TestWith(['SELECT * FROM orders WHERE id IN (SELECT id FROM users)', 'users'])]
    #[TestWith(['INSERT INTO users (id) VALUES (1)', 'users'])]
    #[TestWith(['UPDATE users SET id = 2', 'users'])]
    public function testAssertNoneNamedRefusesADroppedTable(string $sql, string $table): void
    {
        $registry = new TableDefinitionRegistry();
        $users = (new MySqlSchemaParser())->parse('CREATE TABLE users (id INT PRIMARY KEY)');
        $orders = (new MySqlSchemaParser())->parse('CREATE TABLE orders (id INT PRIMARY KEY)');
        self::assertNotNull($users);
        self::assertNotNull($orders);
        $registry->register('users', $users);
        $registry->register('orders', $orders);
        $registry->markRemoved('users');
        $store = new ShadowStore();
        $analyzer = new MySqlStatementAnalyzer(null, null, 'app');
        $statement = $analyzer->analyze($sql, (new SessionCatalog($analyzer, $registry, $store, new ViewDefinitionSet()))->context());
        self::assertNotNull($statement);

        $this->expectExceptionObject(new RemovedTableException($sql, $table, sprintf("Table 'app.%s' doesn't exist", $table), '42S02', 1146));

        (new RemovedTables($registry, $store, new ViewDefinitionSet(), 'app'))->assertNoneNamed($statement, $sql);
    }

    #[TestWith(['SELECT * FROM orders'])]
    #[TestWith(['WITH users AS (SELECT 1 AS id) SELECT * FROM users'])]
    #[TestWith(['SELECT * FROM other.users'])]
    #[TestWith(['SELECT * FROM (SELECT 1 AS id) AS users'])]
    public function testAssertNoneNamedAcceptsWhatIsNotTheDroppedTable(string $sql): void
    {
        $registry = new TableDefinitionRegistry();
        $users = (new MySqlSchemaParser())->parse('CREATE TABLE users (id INT PRIMARY KEY)');
        $orders = (new MySqlSchemaParser())->parse('CREATE TABLE orders (id INT PRIMARY KEY)');
        self::assertNotNull($users);
        self::assertNotNull($orders);
        $registry->register('users', $users);
        $registry->register('orders', $orders);
        $registry->markRemoved('users');
        $store = new ShadowStore();
        $analyzer = new MySqlStatementAnalyzer(null, null, 'app');
        $statement = $analyzer->analyze($sql, (new SessionCatalog($analyzer, $registry, $store, new ViewDefinitionSet()))->context());
        self::assertNotNull($statement);

        (new RemovedTables($registry, $store, new ViewDefinitionSet(), 'app'))->assertNoneNamed($statement, $sql);

        self::assertTrue($registry->isRemoved('users'));
    }

    public function testNamesIsFalseForATableCreatedAgain(): void
    {
        $registry = new TableDefinitionRegistry();
        $users = (new MySqlSchemaParser())->parse('CREATE TABLE users (id INT PRIMARY KEY)');
        self::assertNotNull($users);
        $registry->register('users', $users);
        $registry->markRemoved('users');
        $registry->register('users', $users);
        $store = new ShadowStore();
        $analyzer = new MySqlStatementAnalyzer(null, null, 'app');
        $statement = $analyzer->analyze('SELECT * FROM users', (new SessionCatalog($analyzer, $registry, $store, new ViewDefinitionSet()))->context());
        self::assertNotNull($statement);

        self::assertFalse((new RemovedTables($registry, $store, new ViewDefinitionSet(), 'app'))->names($statement->tableReferences()[0]));
    }

    public function testNamesIsTrueForAnyDatabaseWithoutACurrentOne(): void
    {
        $registry = new TableDefinitionRegistry();
        $users = (new MySqlSchemaParser())->parse('CREATE TABLE users (id INT PRIMARY KEY)');
        self::assertNotNull($users);
        $registry->register('users', $users);
        $registry->markRemoved('users');
        $store = new ShadowStore();
        $analyzer = new MySqlStatementAnalyzer();
        $statement = $analyzer->analyze('SELECT * FROM other.users', (new SessionCatalog($analyzer, $registry, $store, new ViewDefinitionSet()))->context());
        self::assertNotNull($statement);

        self::assertTrue((new RemovedTables($registry, $store, new ViewDefinitionSet(), null))->names($statement->tableReferences()[0]));
    }

    public function testRefusalNamesTheCurrentDatabase(): void
    {
        $refusal = (new RemovedTables(new TableDefinitionRegistry(), new ShadowStore(), new ViewDefinitionSet(), 'app'))->refusal('SELECT * FROM users', 'users');

        self::assertSame("Table 'app.users' doesn't exist", $refusal->getMessage());
        self::assertSame('42S02', $refusal->getSqlState());
        self::assertSame(1146, $refusal->getDriverErrorCode());
    }

    public function testRefusalNamesTheDatabaseTheStatementNames(): void
    {
        $refusal = (new RemovedTables(new TableDefinitionRegistry(), new ShadowStore(), new ViewDefinitionSet(), null))->refusal('SELECT * FROM other.users', 'users', 'other');

        self::assertSame("Table 'other.users' doesn't exist", $refusal->getMessage());
    }

    public function testRefusalWithoutADatabaseIsNoDatabaseSelected(): void
    {
        $refusal = (new RemovedTables(new TableDefinitionRegistry(), new ShadowStore(), new ViewDefinitionSet(), null))->refusal('SELECT * FROM users', 'users');

        self::assertSame('No database selected', $refusal->getMessage());
        self::assertSame('3D000', $refusal->getSqlState());
        self::assertSame(1046, $refusal->getDriverErrorCode());
    }
}
