<?php

declare(strict_types=1);

namespace Tests\Unit\Rewrite\Projection;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Binding\TableReference;
use SqlSemantics\Clause\Assignment;
use SqlSemantics\Clause\DeleteClause;
use SqlSemantics\Clause\UpdateClause;
use ZtdQuery\Platform\MySql\Rewrite\Analysis\SessionCatalog;
use ZtdQuery\Platform\MySql\Rewrite\Context\TableContextBuilder;
use ZtdQuery\Platform\MySql\Rewrite\Projection\WriteTargets;
use ZtdQuery\Platform\MySql\Rewrite\Shadow\ShadowRelations;
use ZtdQuery\Platform\MySql\Schema\MySqlSchemaParser;
use ZtdQuery\Platform\MySql\Sql\Analysis\MySqlStatementAnalyzer;
use ZtdQuery\Schema\TableDefinitionRegistry;
use ZtdQuery\Schema\ViewDefinitionSet;
use ZtdQuery\Shadow\ShadowStore;

#[CoversClass(WriteTargets::class)]
final class WriteTargetsTest extends TestCase
{
    public function testTable(): void
    {
        $statement = (new MySqlStatementAnalyzer())->analyze('UPDATE USERS u SET u.name = 1');
        self::assertNotNull($statement);
        $update = $statement->writeClauses()[0] ?? null;
        self::assertInstanceOf(UpdateClause::class, $update);
        $target = $update->targets[0] ?? null;
        self::assertInstanceOf(TableReference::class, $target);
        $targets = new WriteTargets(new ShadowRelations(['Users' => ['rows' => [], 'columns' => ['id'], 'columnTypes' => []]]));

        self::assertSame('Users', $targets->table($target));
    }

    public function testTableKeepsTheNameOfARelationTheShadowDoesNotHold(): void
    {
        $statement = (new MySqlStatementAnalyzer())->analyze('UPDATE other SET name = 1');
        self::assertNotNull($statement);
        $update = $statement->writeClauses()[0] ?? null;
        self::assertInstanceOf(UpdateClause::class, $update);
        $target = $update->targets[0] ?? null;
        self::assertInstanceOf(TableReference::class, $target);
        $targets = new WriteTargets(new ShadowRelations([]));

        self::assertSame('other', $targets->table($target));
    }

    public function testQualifier(): void
    {
        $statement = (new MySqlStatementAnalyzer())->analyze('UPDATE users u JOIN orders ON orders.user_id = u.id SET u.name = 1, orders.total = 2');
        self::assertNotNull($statement);
        $update = $statement->writeClauses()[0] ?? null;
        self::assertInstanceOf(UpdateClause::class, $update);
        $aliased = $update->targets[0] ?? null;
        self::assertInstanceOf(TableReference::class, $aliased);
        $named = $update->targets[1] ?? null;
        self::assertInstanceOf(TableReference::class, $named);
        $targets = new WriteTargets(new ShadowRelations([]));

        self::assertSame('`u`', $targets->qualifier($aliased));
        self::assertSame('`orders`', $targets->qualifier($named));
    }

    public function testColumns(): void
    {
        $statement = (new MySqlStatementAnalyzer())->analyze('UPDATE users SET name = 1');
        self::assertNotNull($statement);
        $update = $statement->writeClauses()[0] ?? null;
        self::assertInstanceOf(UpdateClause::class, $update);
        $target = $update->targets[0] ?? null;
        self::assertInstanceOf(TableReference::class, $target);

        self::assertSame(['id', 'Name'], (new WriteTargets(new ShadowRelations(['users' => ['rows' => [], 'columns' => ['id', 'Name'], 'columnTypes' => []]])))->columns($target));
        self::assertSame([], (new WriteTargets(new ShadowRelations([])))->columns($target));
    }

    public function testPrimaryKeys(): void
    {
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE users (tenant INT, id INT, name VARCHAR(20), PRIMARY KEY (tenant, id))');
        self::assertNotNull($definition);
        $statement = (new MySqlStatementAnalyzer())->analyze('UPDATE users SET name = 1');
        self::assertNotNull($statement);
        $update = $statement->writeClauses()[0] ?? null;
        self::assertInstanceOf(UpdateClause::class, $update);
        $target = $update->targets[0] ?? null;
        self::assertInstanceOf(TableReference::class, $target);

        self::assertSame(['tenant', 'id'], (new WriteTargets(new ShadowRelations(['users' => TableContextBuilder::contextFromDefinition($definition, [])])))->primaryKeys($target));
        self::assertSame([], (new WriteTargets(new ShadowRelations(['users' => ['viewSql' => 'SELECT 1 AS id']])))->primaryKeys($target));
    }

    public function testColumn(): void
    {
        $statement = (new MySqlStatementAnalyzer())->analyze('UPDATE users SET NAME = 1');
        self::assertNotNull($statement);
        $update = $statement->writeClauses()[0] ?? null;
        self::assertInstanceOf(UpdateClause::class, $update);
        $target = $update->targets[0] ?? null;
        self::assertInstanceOf(TableReference::class, $target);
        $targets = new WriteTargets(new ShadowRelations(['users' => ['rows' => [], 'columns' => ['id', 'Name'], 'columnTypes' => []]]));

        self::assertSame('Name', $targets->column($target, 'NAME'));
        self::assertSame('missing', $targets->column($target, 'missing'));
    }

    public function testOf(): void
    {
        $analyzer = new MySqlStatementAnalyzer();
        $registry = new TableDefinitionRegistry();
        $users = (new MySqlSchemaParser())->parse('CREATE TABLE users (id INT, name VARCHAR(20), total INT)');
        self::assertNotNull($users);
        $registry->register('users', $users);
        $orders = (new MySqlSchemaParser())->parse('CREATE TABLE orders (oid INT, user_id INT, total INT)');
        self::assertNotNull($orders);
        $registry->register('orders', $orders);
        $context = (new SessionCatalog($analyzer, $registry, new ShadowStore(), new ViewDefinitionSet()))->context();
        $statement = $analyzer->analyze('UPDATE users u JOIN orders o ON o.user_id = u.id SET u.total = 1, user_id = 2, NAME = 3, o.total = 4', $context);
        self::assertNotNull($statement);
        $update = $statement->writeClauses()[0] ?? null;
        self::assertInstanceOf(UpdateClause::class, $update);
        $targets = new WriteTargets(new ShadowRelations([
            'users' => TableContextBuilder::contextFromDefinition($users, []),
            'orders' => TableContextBuilder::contextFromDefinition($orders, []),
        ]));
        $distinct = $targets->distinct($update->targets);

        self::assertSame(
            ['u', 'o', 'u', 'o'],
            array_map(static fn (Assignment $assignment): ?string => $targets->of($assignment, $distinct)?->alias, $update->assignments),
        );
    }

    public function testOfIsNullForAColumnNoTargetIsKnownToHave(): void
    {
        $statement = (new MySqlStatementAnalyzer())->analyze('UPDATE users SET missing = 1');
        self::assertNotNull($statement);
        $update = $statement->writeClauses()[0] ?? null;
        self::assertInstanceOf(UpdateClause::class, $update);
        $assignment = $update->assignments[0] ?? null;
        self::assertInstanceOf(Assignment::class, $assignment);
        $targets = new WriteTargets(new ShadowRelations(['users' => ['rows' => [], 'columns' => ['id'], 'columnTypes' => []]]));
        $distinct = $targets->distinct($update->targets);

        self::assertNull($targets->of($assignment, $distinct));
        self::assertNull($targets->of($assignment, []));
    }

    public function testOfFallsBackToTheOnlyTargetWhenItsColumnsAreNotKnown(): void
    {
        $statement = (new MySqlStatementAnalyzer())->analyze('UPDATE users SET missing = 1');
        self::assertNotNull($statement);
        $update = $statement->writeClauses()[0] ?? null;
        self::assertInstanceOf(UpdateClause::class, $update);
        $assignment = $update->assignments[0] ?? null;
        self::assertInstanceOf(Assignment::class, $assignment);
        $targets = new WriteTargets(new ShadowRelations(['users' => ['rows' => [], 'columns' => [], 'columnTypes' => []]]));

        self::assertSame($update->targets[0] ?? null, $targets->of($assignment, $targets->distinct($update->targets)));
    }

    public function testOfFindsNoTargetForAQualifierNoTargetHas(): void
    {
        $statement = (new MySqlStatementAnalyzer())->analyze('UPDATE users u SET x.name = 1');
        self::assertNotNull($statement);
        $update = $statement->writeClauses()[0] ?? null;
        self::assertInstanceOf(UpdateClause::class, $update);
        $assignment = $update->assignments[0] ?? null;
        self::assertInstanceOf(Assignment::class, $assignment);
        $targets = new WriteTargets(new ShadowRelations(['users' => ['rows' => [], 'columns' => ['name'], 'columnTypes' => []]]));

        self::assertNull($targets->of($assignment, $targets->distinct($update->targets)));
    }

    public function testDistinct(): void
    {
        $statement = (new MySqlStatementAnalyzer())->analyze('UPDATE users u JOIN users v ON v.id = u.id JOIN other ON other.id = u.id JOIN users U2 ON 1 SET u.name = 1, v.name = 2, other.name = 3, U2.name = 4, u.id = 5');
        self::assertNotNull($statement);
        $update = $statement->writeClauses()[0] ?? null;
        self::assertInstanceOf(UpdateClause::class, $update);
        $targets = new WriteTargets(new ShadowRelations(['users' => ['rows' => [], 'columns' => ['id', 'name'], 'columnTypes' => []]]));

        self::assertSame(
            ['u', 'v', 'U2'],
            array_map(static fn (TableReference $target): ?string => $target->alias, $targets->distinct($update->targets)),
        );
    }

    public function testScanOrderIsTheClusteredIndexOfTheTarget(): void
    {
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE users (id INT, k INT NOT NULL, UNIQUE KEY uk (k))');
        self::assertNotNull($definition);
        $statement = (new MySqlStatementAnalyzer())->analyze('UPDATE users AS u SET u.id = 1');
        self::assertNotNull($statement);
        $update = $statement->writeClauses()[0] ?? null;
        self::assertInstanceOf(UpdateClause::class, $update);
        $target = $update->targets[0] ?? null;
        self::assertInstanceOf(TableReference::class, $target);

        self::assertSame(' ORDER BY `u`.`k`', (new WriteTargets(new ShadowRelations(['users' => TableContextBuilder::contextFromDefinition($definition, [])])))->scanOrder($target));
        self::assertSame('', (new WriteTargets(new ShadowRelations(['users' => ['viewSql' => 'SELECT 1 AS id']])))->scanOrder($target));
        self::assertSame('', (new WriteTargets(new ShadowRelations([])))->scanOrder($target));
        self::assertSame('', (new WriteTargets(new ShadowRelations(['users' => ['rows' => [], 'columns' => ['id'], 'columnTypes' => []]])))->scanOrder($target));
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function providerReadsOneTable(): iterable
    {
        yield 'one table' => ['UPDATE users SET name = 1', true];
        yield 'an aliased table' => ['UPDATE users AS u SET u.name = 1 WHERE u.id = 1 LIMIT 1', true];
        yield 'a subquery in the condition' => ['UPDATE users SET name = 1 WHERE id IN (SELECT id FROM other)', true];
        yield 'a join' => ['UPDATE users JOIN other ON other.id = users.id SET users.name = 1', false];
        yield 'a derived table' => ['UPDATE users, (SELECT 1 AS id) AS d SET users.name = 1 WHERE users.id = d.id', false];
        yield 'DELETE from one table' => ['DELETE FROM users WHERE id > 1 LIMIT 2', true];
        yield 'DELETE through a join' => ['DELETE users FROM users JOIN other ON other.id = users.id', false];
    }

    #[DataProvider('providerReadsOneTable')]
    public function testReadsOneTable(string $sql, bool $expected): void
    {
        $statement = (new MySqlStatementAnalyzer())->analyze($sql);
        self::assertNotNull($statement);
        $write = $statement->writeClauses()[0] ?? null;
        self::assertTrue($write instanceof UpdateClause || $write instanceof DeleteClause);

        self::assertSame($expected, WriteTargets::readsOneTable($statement, $write->fromSpan, $write->scopeId));
        self::assertFalse(WriteTargets::readsOneTable($statement, null, $write->scopeId));
    }
}
