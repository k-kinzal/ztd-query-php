<?php

declare(strict_types=1);

namespace Tests\Unit\Rewrite\Shadow;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use ZtdQuery\Platform\MySql\Rewrite\Shadow\ShadowCtes;
use ZtdQuery\Platform\MySql\Rewrite\Shadow\ShadowRelations;
use ZtdQuery\Platform\MySql\Sql\Analysis\MySqlStatementAnalyzer;
use ZtdQuery\Platform\MySql\Sql\Analysis\SourceText;

#[CoversClass(ShadowCtes::class)]
final class ShadowCtesTest extends TestCase
{
    public function testEdits(): void
    {
        $analyzer = new MySqlStatementAnalyzer();
        $statement = $analyzer->analyze('SELECT id FROM app.users');
        self::assertNotNull($statement);
        $ctes = new ShadowCtes(new ShadowRelations(['users' => ['rows' => [], 'columns' => ['id'], 'columnTypes' => []]]), $analyzer);

        self::assertSame('SELECT id FROM users', $ctes->edits()->apply($statement, SourceText::of($statement))->slice($statement->span()));
    }

    public function testFor(): void
    {
        $analyzer = new MySqlStatementAnalyzer();
        $statement = $analyzer->analyze('SELECT * FROM nested JOIN USERS ON 1');
        self::assertNotNull($statement);
        $ctes = new ShadowCtes(new ShadowRelations([
            'Users' => ['rows' => [['id' => 1, 'name' => 'A']], 'columns' => ['id', 'name'], 'columnTypes' => []],
            'active' => ['viewSql' => 'SELECT id FROM app.users WHERE id > 0'],
            'nested' => ['viewSql' => 'SELECT id FROM active'],
        ]), $analyzer);

        self::assertSame(
            [
                "`Users` AS (SELECT CAST(1 AS SIGNED) AS `id`, CAST('A' AS CHAR) AS `name`)",
                '`active` AS (SELECT id FROM users WHERE id > 0)',
                '`nested` AS (SELECT id FROM active)',
            ],
            $ctes->for($statement),
        );
    }

    public function testForLeavesRelationsTheStatementDeclares(): void
    {
        $analyzer = new MySqlStatementAnalyzer();
        $statement = $analyzer->analyze('WITH users AS (SELECT 5 AS id) SELECT * FROM users, orders');
        self::assertNotNull($statement);
        $ctes = new ShadowCtes(new ShadowRelations([
            'users' => ['rows' => [['id' => 1]], 'columns' => ['id'], 'columnTypes' => []],
            'orders' => ['rows' => [['oid' => 2]], 'columns' => ['oid'], 'columnTypes' => []],
        ]), $analyzer);

        self::assertSame(['`orders` AS (SELECT CAST(2 AS SIGNED) AS `oid`)'], $ctes->for($statement, ['USERS']));
    }

    public function testForLeavesOutATableOfNoKnownColumn(): void
    {
        $analyzer = new MySqlStatementAnalyzer();
        $statement = $analyzer->analyze('SELECT * FROM logs');
        self::assertNotNull($statement);
        $ctes = new ShadowCtes(new ShadowRelations(['logs' => ['rows' => [], 'columns' => [], 'columnTypes' => []]]), $analyzer);

        self::assertSame([], $ctes->for($statement));
    }

    public function testResolve(): void
    {
        $analyzer = new MySqlStatementAnalyzer();
        $ctes = new ShadowCtes(new ShadowRelations([
            'users' => ['rows' => [['id' => 1]], 'columns' => ['id'], 'columnTypes' => []],
            'active' => ['viewSql' => 'SELECT id FROM users'],
            'nested' => ['viewSql' => 'SELECT id FROM active'],
        ]), $analyzer);
        $definitions = ['users' => null];

        $ctes->resolve('NESTED', $definitions);

        self::assertSame(
            ['users' => null, 'active' => '`active` AS (SELECT id FROM users)', 'nested' => '`nested` AS (SELECT id FROM active)'],
            $definitions,
        );
    }

    public function testReferencedNames(): void
    {
        $analyzer = new MySqlStatementAnalyzer();
        $statement = $analyzer->analyze('SELECT * FROM orders, Users WHERE EXISTS (SELECT 1 FROM active)');
        self::assertNotNull($statement);
        $ctes = new ShadowCtes(new ShadowRelations([
            'users' => ['rows' => [], 'columns' => ['id'], 'columnTypes' => []],
            'active' => ['viewSql' => 'SELECT id FROM users'],
        ]), $analyzer);

        self::assertSame(['Users', 'active'], $ctes->referencedNames($statement));
    }

    public function testDefinition(): void
    {
        $ctes = new ShadowCtes(new ShadowRelations([
            'Users' => ['rows' => [['id' => 1]], 'columns' => ['id'], 'columnTypes' => []],
            'active' => ['viewSql' => 'SELECT id FROM users'],
            'loose' => ['rows' => [['a' => 1], ['b' => 'x']], 'columns' => [], 'columnTypes' => []],
        ]), new MySqlStatementAnalyzer());
        $pending = [];

        self::assertSame('`Users` AS (SELECT CAST(1 AS SIGNED) AS `id`)', $ctes->definition('users', $pending));
        self::assertSame("`loose` AS (SELECT CAST(1 AS SIGNED) AS `a`, NULL AS `b` UNION ALL SELECT NULL AS `a`, CAST('x' AS CHAR) AS `b`)", $ctes->definition('loose', $pending));
        self::assertSame([], $pending);
        self::assertSame('`active` AS (SELECT id FROM users)', $ctes->definition('active', $pending));
        self::assertSame(['users'], $pending);
    }

    public function testDefinitionOfNoRelation(): void
    {
        $ctes = new ShadowCtes(new ShadowRelations(['empty' => ['rows' => [], 'columns' => [], 'columnTypes' => []]]), new MySqlStatementAnalyzer());
        $pending = [];

        self::assertNull($ctes->definition('empty', $pending));
        self::assertNull($ctes->definition('missing', $pending));
        self::assertSame([], $pending);
    }

    public function testViewBody(): void
    {
        $ctes = new ShadowCtes(new ShadowRelations(['users' => ['rows' => [], 'columns' => ['id'], 'columnTypes' => []]]), new MySqlStatementAnalyzer());
        $pending = ['orders'];

        self::assertSame('SELECT id FROM users  JOIN orders ON 1', $ctes->viewBody('SELECT id FROM app.users USE INDEX (PRIMARY) JOIN orders ON 1', $pending));
        self::assertSame(['orders', 'users'], $pending);
    }

    public function testViewBodyKeepsAQueryItCannotAnalyze(): void
    {
        $ctes = new ShadowCtes(new ShadowRelations([]), new MySqlStatementAnalyzer());
        $pending = [];

        self::assertSame('SELECT FROM WHERE', $ctes->viewBody('SELECT FROM WHERE', $pending));
        self::assertSame([], $pending);
    }
}
