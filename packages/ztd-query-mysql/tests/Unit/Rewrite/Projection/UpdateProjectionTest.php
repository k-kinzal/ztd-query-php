<?php

declare(strict_types=1);

namespace Tests\Unit\Rewrite\Projection;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Binding\TableReference;
use SqlSemantics\Clause\UpdateClause;
use ZtdQuery\Exception\UnsupportedSqlException;
use ZtdQuery\Platform\MySql\Rewrite\Analysis\SessionCatalog;
use ZtdQuery\Platform\MySql\Rewrite\Context\TableContextBuilder;
use ZtdQuery\Platform\MySql\Rewrite\Projection\UpdateProjection;
use ZtdQuery\Platform\MySql\Rewrite\Shadow\ShadowRelations;
use ZtdQuery\Platform\MySql\Schema\MySqlSchemaParser;
use ZtdQuery\Platform\MySql\Sql\Analysis\MySqlStatementAnalyzer;
use ZtdQuery\Platform\MySql\Sql\Analysis\SourceText;
use ZtdQuery\Schema\TableDefinitionRegistry;
use ZtdQuery\Schema\ViewDefinitionSet;
use ZtdQuery\Shadow\ShadowStore;

#[CoversClass(UpdateProjection::class)]
final class UpdateProjectionTest extends TestCase
{
    public function testOf(): void
    {
        $analyzer = new MySqlStatementAnalyzer();
        $registry = new TableDefinitionRegistry();
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE users (id INT PRIMARY KEY, name VARCHAR(20), age INT DEFAULT 7)');
        self::assertNotNull($definition);
        $registry->register('users', $definition);
        $context = (new SessionCatalog($analyzer, $registry, new ShadowStore(), new ViewDefinitionSet()))->context();
        $sql = 'UPDATE users SET age = age + 1, name = CONCAT(name, age, ?) WHERE id = ? ORDER BY id LIMIT 1';
        $statement = $analyzer->analyze($sql, $context);
        self::assertNotNull($statement);
        $update = $statement->writeClauses()[0] ?? null;
        self::assertInstanceOf(UpdateClause::class, $update);
        $projection = new UpdateProjection(new ShadowRelations(['users' => TableContextBuilder::contextFromDefinition($definition, [])]), $statement, SourceText::of($statement));

        self::assertSame(
            'SELECT CAST(age + 1 AS SIGNED) AS `age`, CAST(CONCAT(name, (CAST(age + 1 AS SIGNED)), :__ztd_p1) AS CHAR) AS `name`, `users`.`id`, `users`.`id` AS `__ztd_original_id`'
            . ' FROM (SELECT * FROM users WHERE id = :__ztd_p2 ORDER BY id LIMIT 1) AS `users`',
            $projection->of($update, $sql)->select,
        );
    }

    public function testOfReadsTheValuesTheRowsHadInAMultiTableUpdate(): void
    {
        $analyzer = new MySqlStatementAnalyzer();
        $registry = new TableDefinitionRegistry();
        $users = (new MySqlSchemaParser())->parse('CREATE TABLE users (id INT PRIMARY KEY, age INT)');
        self::assertNotNull($users);
        $registry->register('users', $users);
        $orders = (new MySqlSchemaParser())->parse('CREATE TABLE orders (oid INT PRIMARY KEY, user_id INT, total INT)');
        self::assertNotNull($orders);
        $registry->register('orders', $orders);
        $context = (new SessionCatalog($analyzer, $registry, new ShadowStore(), new ViewDefinitionSet()))->context();
        $sql = 'UPDATE users u JOIN orders o ON o.user_id = u.id SET u.age = o.total, o.total = u.age';
        $statement = $analyzer->analyze($sql, $context);
        self::assertNotNull($statement);
        $update = $statement->writeClauses()[0] ?? null;
        self::assertInstanceOf(UpdateClause::class, $update);
        $projection = new UpdateProjection(new ShadowRelations([
            'users' => TableContextBuilder::contextFromDefinition($users, []),
            'orders' => TableContextBuilder::contextFromDefinition($orders, []),
        ]), $statement, SourceText::of($statement));

        self::assertSame(
            'SELECT `u`.`id` AS `__ztd_multi_0_value_0`, CAST(o.total AS SIGNED) AS `__ztd_multi_0_value_1`, `u`.`id` AS `__ztd_multi_0_identity_0`,'
            . ' `o`.`oid` AS `__ztd_multi_1_value_0`, `o`.`user_id` AS `__ztd_multi_1_value_1`, CAST(u.age AS SIGNED) AS `__ztd_multi_1_value_2`, `o`.`oid` AS `__ztd_multi_1_identity_0`'
            . ' FROM users u JOIN orders o ON o.user_id = u.id',
            $projection->of($update, $sql)->select,
        );
    }

    public function testOfRejectsAnAssignmentOfNoTarget(): void
    {
        $sql = 'UPDATE users u, other o SET o.name = 1';
        $statement = (new MySqlStatementAnalyzer())->analyze($sql);
        self::assertNotNull($statement);
        $update = $statement->writeClauses()[0] ?? null;
        self::assertInstanceOf(UpdateClause::class, $update);
        $projection = new UpdateProjection(new ShadowRelations(['users' => ['rows' => [], 'columns' => ['id'], 'columnTypes' => []]]), $statement, SourceText::of($statement));

        $this->expectException(UnsupportedSqlException::class);
        $projection->of($update, $sql);
    }

    public function testSingle(): void
    {
        $analyzer = new MySqlStatementAnalyzer();
        $registry = new TableDefinitionRegistry();
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE users (id INT PRIMARY KEY, name VARCHAR(20), age INT DEFAULT 7)');
        self::assertNotNull($definition);
        $registry->register('users', $definition);
        $context = (new SessionCatalog($analyzer, $registry, new ShadowStore(), new ViewDefinitionSet()))->context();
        $sql = 'UPDATE users AS u SET u.age = DEFAULT, u.name = u.age WHERE u.id = 1';
        $statement = $analyzer->analyze($sql, $context);
        self::assertNotNull($statement);
        $update = $statement->writeClauses()[0] ?? null;
        self::assertInstanceOf(UpdateClause::class, $update);
        $target = $update->targets[0] ?? null;
        self::assertInstanceOf(TableReference::class, $target);
        $projection = new UpdateProjection(new ShadowRelations(['users' => TableContextBuilder::contextFromDefinition($definition, [])]), $statement, SourceText::of($statement));

        self::assertSame(
            'SELECT CAST(7 AS SIGNED) AS `age`, CAST((CAST(7 AS SIGNED)) AS CHAR) AS `name`, `u`.`id`, `u`.`id` AS `__ztd_original_id` FROM users AS u WHERE u.id = 1',
            $projection->single($update, $target, $sql)->select,
        );
    }

    public function testSingleStoresAYearAsItsFourDigits(): void
    {
        $analyzer = new MySqlStatementAnalyzer();
        $registry = new TableDefinitionRegistry();
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE years (id INT PRIMARY KEY, y YEAR, n INT)');
        self::assertNotNull($definition);
        $registry->register('years', $definition);
        $context = (new SessionCatalog($analyzer, $registry, new ShadowStore(), new ViewDefinitionSet()))->context();
        $sql = 'UPDATE years SET y = 26, n = y + 1';
        $statement = $analyzer->analyze($sql, $context);
        self::assertNotNull($statement);
        $update = $statement->writeClauses()[0] ?? null;
        self::assertInstanceOf(UpdateClause::class, $update);
        $target = $update->targets[0] ?? null;
        self::assertInstanceOf(TableReference::class, $target);
        $projection = new UpdateProjection(new ShadowRelations(['years' => TableContextBuilder::contextFromDefinition($definition, [])]), $statement, SourceText::of($statement));

        self::assertSame(
            "SELECT LPAD(CAST(CAST(26 AS YEAR) AS CHAR), 4, '0') AS `y`, CAST((CAST(26 AS YEAR)) + 1 AS SIGNED) AS `n`, `years`.`id`, `years`.`id` AS `__ztd_original_id` FROM years",
            $projection->single($update, $target, $sql)->select,
        );
    }

    public function testStored(): void
    {
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE years (id INT PRIMARY KEY, y YEAR)');
        self::assertNotNull($definition);
        $statement = (new MySqlStatementAnalyzer())->analyze('UPDATE years SET y = 26');
        self::assertNotNull($statement);
        $update = $statement->writeClauses()[0] ?? null;
        self::assertInstanceOf(UpdateClause::class, $update);
        $target = $update->targets[0] ?? null;
        self::assertInstanceOf(TableReference::class, $target);
        $projection = new UpdateProjection(new ShadowRelations(['years' => TableContextBuilder::contextFromDefinition($definition, [])]), $statement, SourceText::of($statement));

        self::assertSame("LPAD(CAST(CAST(26 AS YEAR) AS CHAR), 4, '0')", $projection->stored($target, 'y', '26'));
        self::assertSame('CAST(1.6 AS SIGNED)', $projection->stored($target, 'id', '1.6'));
        self::assertSame('1.6', $projection->stored($target, 'nosuch', '1.6'));
    }

    public function testStoredLeavesTheValueOfAView(): void
    {
        $statement = (new MySqlStatementAnalyzer())->analyze('UPDATE v SET y = 26');
        self::assertNotNull($statement);
        $update = $statement->writeClauses()[0] ?? null;
        self::assertInstanceOf(UpdateClause::class, $update);
        $target = $update->targets[0] ?? null;
        self::assertInstanceOf(TableReference::class, $target);
        $projection = new UpdateProjection(new ShadowRelations(['v' => ['rows' => [], 'columns' => ['y'], 'columnTypes' => [], 'viewSql' => 'SELECT 1 AS y']]), $statement, SourceText::of($statement));

        self::assertSame('26', $projection->stored($target, 'y', '26'));
    }

    public function testMultiple(): void
    {
        $analyzer = new MySqlStatementAnalyzer();
        $registry = new TableDefinitionRegistry();
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE users (id INT PRIMARY KEY, age INT)');
        self::assertNotNull($definition);
        $registry->register('users', $definition);
        $context = (new SessionCatalog($analyzer, $registry, new ShadowStore(), new ViewDefinitionSet()))->context();
        $sql = 'UPDATE users SET age = 1, age = age + 2';
        $statement = $analyzer->analyze($sql, $context);
        self::assertNotNull($statement);
        $update = $statement->writeClauses()[0] ?? null;
        self::assertInstanceOf(UpdateClause::class, $update);
        $projection = new UpdateProjection(new ShadowRelations(['users' => TableContextBuilder::contextFromDefinition($definition, [])]), $statement, SourceText::of($statement));

        self::assertSame(
            'SELECT `users`.`id` AS `__ztd_multi_0_value_0`, CAST(age + 2 AS SIGNED) AS `__ztd_multi_0_value_1`, `users`.`id` AS `__ztd_multi_0_identity_0` FROM users',
            $projection->multiple($update, $update->targets, $sql)->select,
        );
    }

    public function testAssignedTargets(): void
    {
        $analyzer = new MySqlStatementAnalyzer();
        $registry = new TableDefinitionRegistry();
        $users = (new MySqlSchemaParser())->parse('CREATE TABLE users (id INT PRIMARY KEY, age INT)');
        self::assertNotNull($users);
        $registry->register('users', $users);
        $orders = (new MySqlSchemaParser())->parse('CREATE TABLE orders (oid INT PRIMARY KEY, user_id INT, total INT)');
        self::assertNotNull($orders);
        $registry->register('orders', $orders);
        $context = (new SessionCatalog($analyzer, $registry, new ShadowStore(), new ViewDefinitionSet()))->context();
        $sql = 'UPDATE users u JOIN orders o ON o.user_id = u.id SET o.total = 1, u.age = 2, o.user_id = 3';
        $statement = $analyzer->analyze($sql, $context);
        self::assertNotNull($statement);
        $update = $statement->writeClauses()[0] ?? null;
        self::assertInstanceOf(UpdateClause::class, $update);
        $projection = new UpdateProjection(new ShadowRelations([
            'users' => TableContextBuilder::contextFromDefinition($users, []),
            'orders' => TableContextBuilder::contextFromDefinition($orders, []),
        ]), $statement, SourceText::of($statement));

        self::assertSame(
            ['u', 'o'],
            array_map(static fn (TableReference $target): ?string => $target->alias, $projection->assignedTargets($update, $sql)),
        );
    }

    public function testAssignedTargetsRejectsAnAssignmentOfNoTarget(): void
    {
        $sql = 'UPDATE users u, other o SET u.id = 1, o.name = 1';
        $statement = (new MySqlStatementAnalyzer())->analyze($sql);
        self::assertNotNull($statement);
        $update = $statement->writeClauses()[0] ?? null;
        self::assertInstanceOf(UpdateClause::class, $update);
        $projection = new UpdateProjection(new ShadowRelations(['users' => ['rows' => [], 'columns' => ['id'], 'columnTypes' => []]]), $statement, SourceText::of($statement));

        $this->expectException(UnsupportedSqlException::class);
        $this->expectExceptionMessage('Cannot resolve the table an UPDATE assignment writes');
        $projection->assignedTargets($update, $sql);
    }

    public function testAssigned(): void
    {
        $analyzer = new MySqlStatementAnalyzer();
        $registry = new TableDefinitionRegistry();
        $users = (new MySqlSchemaParser())->parse('CREATE TABLE users (id INT PRIMARY KEY, age INT DEFAULT 7, NAME VARCHAR(20))');
        self::assertNotNull($users);
        $registry->register('users', $users);
        $orders = (new MySqlSchemaParser())->parse('CREATE TABLE orders (oid INT PRIMARY KEY, age INT)');
        self::assertNotNull($orders);
        $registry->register('orders', $orders);
        $context = (new SessionCatalog($analyzer, $registry, new ShadowStore(), new ViewDefinitionSet()))->context();
        $sql = 'UPDATE users u JOIN orders o ON o.oid = u.id SET u.age = DEFAULT, o.age = 5, u.name = u.age + o.age';
        $statement = $analyzer->analyze($sql, $context);
        self::assertNotNull($statement);
        $update = $statement->writeClauses()[0] ?? null;
        self::assertInstanceOf(UpdateClause::class, $update);
        $target = $update->targets[0] ?? null;
        self::assertInstanceOf(TableReference::class, $target);
        $projection = new UpdateProjection(new ShadowRelations([
            'users' => TableContextBuilder::contextFromDefinition($users, []),
            'orders' => TableContextBuilder::contextFromDefinition($orders, []),
        ]), $statement, SourceText::of($statement));

        self::assertSame(['age' => '7', 'NAME' => '(CAST(7 AS SIGNED)) + o.age'], $projection->assigned($update, $target, true, $sql));
        self::assertSame(['age' => '7', 'NAME' => 'u.age + o.age'], $projection->assigned($update, $target, false, $sql));
    }

    public function testRest(): void
    {
        $statement = (new MySqlStatementAnalyzer())->analyze('UPDATE users u JOIN orders o ON o.user_id = u.id SET u.age = 1 WHERE o.total > ?');
        self::assertNotNull($statement);
        $update = $statement->writeClauses()[0] ?? null;
        self::assertInstanceOf(UpdateClause::class, $update);
        $projection = new UpdateProjection(new ShadowRelations([]), $statement, SourceText::of($statement));

        self::assertSame(' FROM users u JOIN orders o ON o.user_id = u.id WHERE o.total > :__ztd_p1', $projection->rest($update));
    }

    public function testRestOfAStatementWithoutClauses(): void
    {
        $statement = (new MySqlStatementAnalyzer())->analyze('UPDATE users SET age = 1');
        self::assertNotNull($statement);
        $update = $statement->writeClauses()[0] ?? null;
        self::assertInstanceOf(UpdateClause::class, $update);

        self::assertSame(' FROM users', (new UpdateProjection(new ShadowRelations([]), $statement, SourceText::of($statement)))->rest($update));
    }
}
