<?php

declare(strict_types=1);

namespace Tests\Unit\Rewrite\Projection;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Clause\DeleteClause;
use ZtdQuery\Platform\MySql\Rewrite\Context\TableContextBuilder;
use ZtdQuery\Platform\MySql\Rewrite\Projection\DeleteProjection;
use ZtdQuery\Platform\MySql\Rewrite\Shadow\ShadowRelations;
use ZtdQuery\Platform\MySql\Schema\MySqlSchemaParser;
use ZtdQuery\Platform\MySql\Sql\Analysis\MySqlStatementAnalyzer;
use ZtdQuery\Platform\MySql\Sql\Analysis\SourceText;

#[CoversClass(DeleteProjection::class)]
final class DeleteProjectionTest extends TestCase
{
    public function testOf(): void
    {
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE users (id INT PRIMARY KEY, name VARCHAR(20))');
        self::assertNotNull($definition);
        $statement = (new MySqlStatementAnalyzer())->analyze('DELETE FROM users WHERE id > ? ORDER BY name LIMIT 2');
        self::assertNotNull($statement);
        $delete = $statement->writeClauses()[0] ?? null;
        self::assertInstanceOf(DeleteClause::class, $delete);
        $projection = new DeleteProjection(new ShadowRelations(['users' => TableContextBuilder::contextFromDefinition($definition, [])]), SourceText::of($statement), $statement);

        self::assertSame(
            'SELECT `users`.`id` AS `id`, `users`.`name` AS `name` FROM users WHERE id > :__ztd_p1 ORDER BY name LIMIT 2',
            $projection->of($delete)->select,
        );
        self::assertSame([], $projection->of($delete)->ctes);
    }

    public function testOfSelectsTheRowsOfAnAliasedTarget(): void
    {
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE users (id INT PRIMARY KEY, name VARCHAR(20))');
        self::assertNotNull($definition);
        $statement = (new MySqlStatementAnalyzer())->analyze('DELETE u FROM users u WHERE u.id = 1');
        self::assertNotNull($statement);
        $delete = $statement->writeClauses()[0] ?? null;
        self::assertInstanceOf(DeleteClause::class, $delete);
        $projection = new DeleteProjection(new ShadowRelations(['users' => TableContextBuilder::contextFromDefinition($definition, [])]), SourceText::of($statement), $statement);

        self::assertSame('SELECT `u`.`id` AS `id`, `u`.`name` AS `name` FROM users u WHERE u.id = 1 ORDER BY `u`.`id`', $projection->of($delete)->select);
    }

    public function testOfSelectsTheKeysOfEachTableOfAMultiTableDelete(): void
    {
        $users = (new MySqlSchemaParser())->parse('CREATE TABLE users (id INT PRIMARY KEY, name VARCHAR(20))');
        self::assertNotNull($users);
        $orders = (new MySqlSchemaParser())->parse('CREATE TABLE orders (user_id INT, total INT)');
        self::assertNotNull($orders);
        $statement = (new MySqlStatementAnalyzer())->analyze('DELETE u, o FROM users u JOIN orders o ON o.user_id = u.id WHERE u.id = 1');
        self::assertNotNull($statement);
        $delete = $statement->writeClauses()[0] ?? null;
        self::assertInstanceOf(DeleteClause::class, $delete);
        $projection = new DeleteProjection(new ShadowRelations([
            'users' => TableContextBuilder::contextFromDefinition($users, []),
            'orders' => TableContextBuilder::contextFromDefinition($orders, []),
        ]), SourceText::of($statement), $statement);

        self::assertSame(
            'SELECT `u`.`id` AS `__ztd_multi_0_value_0`, `o`.`user_id` AS `__ztd_multi_1_value_0`, `o`.`total` AS `__ztd_multi_1_value_1`'
            . ' FROM users u JOIN orders o ON o.user_id = u.id WHERE u.id = 1',
            $projection->of($delete)->select,
        );
    }

    public function testOfSelectsEveryColumnOfATableWhoseColumnsAreNotKnown(): void
    {
        $statement = (new MySqlStatementAnalyzer())->analyze('DELETE FROM logs');
        self::assertNotNull($statement);
        $delete = $statement->writeClauses()[0] ?? null;
        self::assertInstanceOf(DeleteClause::class, $delete);
        $projection = new DeleteProjection(new ShadowRelations(['logs' => ['rows' => [], 'columns' => [], 'columnTypes' => []]]), SourceText::of($statement), $statement);

        self::assertSame('SELECT `logs`.* FROM logs', $projection->of($delete)->select);
    }

    public function testOfReadsTheRowsOfOneTableInTheOrderOfItsClusteredIndex(): void
    {
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE users (a INT, b INT, PRIMARY KEY (b, a))');
        self::assertNotNull($definition);
        $statement = (new MySqlStatementAnalyzer())->analyze('DELETE FROM users WHERE a > 1 LIMIT 2');
        self::assertNotNull($statement);
        $delete = $statement->writeClauses()[0] ?? null;
        self::assertInstanceOf(DeleteClause::class, $delete);
        $projection = new DeleteProjection(new ShadowRelations(['users' => TableContextBuilder::contextFromDefinition($definition, [])]), SourceText::of($statement), $statement);

        self::assertSame(
            'SELECT `users`.`a` AS `a`, `users`.`b` AS `b` FROM users WHERE a > 1 ORDER BY `users`.`b`, `users`.`a` LIMIT 2',
            $projection->of($delete)->select,
        );
    }

    public function testOfReadsTheRowsOfAJoinedTargetInTheOrderTheJoinGives(): void
    {
        $users = (new MySqlSchemaParser())->parse('CREATE TABLE users (id INT PRIMARY KEY, name VARCHAR(20))');
        self::assertNotNull($users);
        $orders = (new MySqlSchemaParser())->parse('CREATE TABLE orders (user_id INT, total INT)');
        self::assertNotNull($orders);
        $statement = (new MySqlStatementAnalyzer())->analyze('DELETE u FROM users u JOIN orders o ON o.user_id = u.id');
        self::assertNotNull($statement);
        $delete = $statement->writeClauses()[0] ?? null;
        self::assertInstanceOf(DeleteClause::class, $delete);
        $projection = new DeleteProjection(new ShadowRelations([
            'users' => TableContextBuilder::contextFromDefinition($users, []),
            'orders' => TableContextBuilder::contextFromDefinition($orders, []),
        ]), SourceText::of($statement), $statement);

        self::assertSame('SELECT `u`.`id` AS `id`, `u`.`name` AS `name` FROM users u JOIN orders o ON o.user_id = u.id', $projection->of($delete)->select);
    }
}
