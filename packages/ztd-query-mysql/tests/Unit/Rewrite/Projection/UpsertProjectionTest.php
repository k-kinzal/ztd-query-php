<?php

declare(strict_types=1);

namespace Tests\Unit\Rewrite\Projection;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Binding\ColumnReference;
use SqlSemantics\Clause\Assignment;
use SqlSemantics\Clause\InsertClause;
use SqlSemantics\Clause\UpsertClause;
use SqlSemantics\Span;
use ZtdQuery\Platform\MySql\Rewrite\Analysis\SessionCatalog;
use ZtdQuery\Platform\MySql\Rewrite\Projection\UpsertProjection;
use ZtdQuery\Platform\MySql\Rewrite\Projection\WriteSelect;
use ZtdQuery\Platform\MySql\Schema\MySqlColumnTypeMapper;
use ZtdQuery\Platform\MySql\Schema\MySqlSchemaParser;
use ZtdQuery\Platform\MySql\Sql\Analysis\MySqlStatementAnalyzer;
use ZtdQuery\Platform\MySql\Sql\Analysis\SourceText;
use ZtdQuery\Platform\MySql\Sql\Analysis\StatementTokens;
use ZtdQuery\Platform\MySql\Sql\Value\ColumnStorage;
use ZtdQuery\Platform\MySql\Sql\Value\MySqlCastRenderer;
use ZtdQuery\Schema\TableDefinitionRegistry;
use ZtdQuery\Schema\ViewDefinitionSet;
use ZtdQuery\Shadow\ShadowStore;

#[CoversClass(UpsertProjection::class)]
final class UpsertProjectionTest extends TestCase
{
    public function testOf(): void
    {
        $analyzer = new MySqlStatementAnalyzer();
        $registry = new TableDefinitionRegistry();
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE users (id INT PRIMARY KEY, name VARCHAR(20), age INT, UNIQUE KEY (name))');
        self::assertNotNull($definition);
        $registry->register('users', $definition);
        $context = (new SessionCatalog($analyzer, $registry, new ShadowStore(), new ViewDefinitionSet()))->context();
        $statement = $analyzer->analyze("INSERT INTO users (id, name) VALUES (1, 'a') ON DUPLICATE KEY UPDATE age = age + 1, name = CONCAT(VALUES(name), age), id = DEFAULT", $context);
        self::assertNotNull($statement);
        $insert = $statement->writeClauses()[0] ?? null;
        self::assertInstanceOf(InsertClause::class, $insert);
        self::assertInstanceOf(UpsertClause::class, $insert->upsert);
        $incoming = new WriteSelect('SELECT 1 AS `id`', ['`s` AS (SELECT 1)']);
        $projection = new UpsertProjection($statement, SourceText::of($statement), new StatementTokens($statement));

        $select = $projection->of($incoming, $insert, $insert->upsert, 'users', ['id', 'name', 'age'], [['id'], ['name']]);

        $existing = ' FROM `users` AS `__ztd_existing` WHERE ((`__ztd_existing`.`id` = `__ztd_incoming`.`id`) OR (`__ztd_existing`.`name` = `__ztd_incoming`.`name`)) LIMIT 1)';
        self::assertSame(
            'SELECT `__ztd_incoming`.`id` AS `id`, `__ztd_incoming`.`name` AS `name`, `__ztd_incoming`.`age` AS `age`,'
            . ' (SELECT (`__ztd_existing`.`age` + 1)' . $existing . ' AS `__ztd_upsert_value_0`,'
            . ' (SELECT (CONCAT(`__ztd_incoming`.`name`, ((`__ztd_existing`.`age` + 1))))' . $existing . ' AS `__ztd_upsert_value_1`,'
            . ' (SELECT DEFAULT(`__ztd_existing`.`id`)' . $existing . ' AS `__ztd_upsert_value_2`'
            . ' FROM (SELECT 1 AS `id`) AS `__ztd_incoming`',
            $select->select,
        );
        self::assertSame(['`s` AS (SELECT 1)'], $select->ctes);
    }

    public function testOfPassesOnTheCarriedColumnsOfTheIncomingRows(): void
    {
        $analyzer = new MySqlStatementAnalyzer();
        $registry = new TableDefinitionRegistry();
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE users (id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(20))');
        self::assertNotNull($definition);
        $registry->register('users', $definition);
        $context = (new SessionCatalog($analyzer, $registry, new ShadowStore(), new ViewDefinitionSet()))->context();
        $statement = $analyzer->analyze("INSERT INTO users (name) VALUES ('a') ON DUPLICATE KEY UPDATE name = 'b'", $context);
        self::assertNotNull($statement);
        $insert = $statement->writeClauses()[0] ?? null;
        self::assertInstanceOf(InsertClause::class, $insert);
        self::assertInstanceOf(UpsertClause::class, $insert->upsert);
        $projection = new UpsertProjection($statement, SourceText::of($statement), new StatementTokens($statement));

        $select = $projection->of(new WriteSelect('SELECT 1 AS `id`'), $insert, $insert->upsert, 'users', ['id', 'name'], [['id']], [], ['__ztd_generated']);

        self::assertStringStartsWith('SELECT `__ztd_incoming`.`id` AS `id`, `__ztd_incoming`.`name` AS `name`, `__ztd_incoming`.`__ztd_generated` AS `__ztd_generated`, (SELECT ', $select->select);
    }

    public function testOfConvertsEachValueToTheTypeOfItsColumn(): void
    {
        $analyzer = new MySqlStatementAnalyzer();
        $registry = new TableDefinitionRegistry();
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE years (id INT PRIMARY KEY, y YEAR, n INT)');
        self::assertNotNull($definition);
        $registry->register('years', $definition);
        $context = (new SessionCatalog($analyzer, $registry, new ShadowStore(), new ViewDefinitionSet()))->context();
        $statement = $analyzer->analyze('INSERT INTO years (id, y) VALUES (1, 0) ON DUPLICATE KEY UPDATE Y = VALUES(y), n = y + 1', $context);
        self::assertNotNull($statement);
        $insert = $statement->writeClauses()[0] ?? null;
        self::assertInstanceOf(InsertClause::class, $insert);
        self::assertInstanceOf(UpsertClause::class, $insert->upsert);
        $projection = new UpsertProjection($statement, SourceText::of($statement), new StatementTokens($statement));

        $select = $projection->of(new WriteSelect('SELECT 1 AS `id`'), $insert, $insert->upsert, 'years', ['id', 'y', 'n'], [['id']], $definition->typedColumns);

        $existing = ' FROM `years` AS `__ztd_existing` WHERE ((`__ztd_existing`.`id` = `__ztd_incoming`.`id`)) LIMIT 1)';
        $incoming = '(CAST(CAST(`__ztd_incoming`.`y` AS UNSIGNED) AS YEAR))';
        $year = (new ColumnStorage(new MySqlCastRenderer()))->assign($incoming, 'y', (new MySqlColumnTypeMapper())->map('YEAR'));
        self::assertSame(
            'SELECT `__ztd_incoming`.`id` AS `id`, `__ztd_incoming`.`y` AS `y`, `__ztd_incoming`.`n` AS `n`,'
            . ' (SELECT ' . $year . $existing . ' AS `__ztd_upsert_value_0`,'
            . ' (SELECT ' . (new ColumnStorage(new MySqlCastRenderer()))->assign('((CAST(CAST(' . $year . ' AS UNSIGNED) AS YEAR)) + 1)', 'n', (new MySqlColumnTypeMapper())->map('INT')) . $existing . ' AS `__ztd_upsert_value_1`'
            . ' FROM (SELECT 1 AS `id`) AS `__ztd_incoming`',
            $select->select,
        );
    }

    public function testIncoming(): void
    {
        $statement = (new MySqlStatementAnalyzer())->analyze('INSERT INTO years (y) VALUES (1) ON DUPLICATE KEY UPDATE y = 2');
        self::assertNotNull($statement);
        $projection = new UpsertProjection($statement, SourceText::of($statement), new StatementTokens($statement));
        $types = ['y' => new \ZtdQuery\Schema\ColumnDeclaration(\ZtdQuery\Schema\ColumnTypeFamily::INTEGER, 'YEAR'), 'n' => new \ZtdQuery\Schema\ColumnDeclaration(\ZtdQuery\Schema\ColumnTypeFamily::INTEGER, 'INT')];

        self::assertSame('CAST(CAST(`__ztd_incoming`.`Y` AS UNSIGNED) AS YEAR)', $projection->incoming('Y', $types));
        self::assertSame('`__ztd_incoming`.`n`', $projection->incoming('n', $types));
        self::assertSame('`__ztd_incoming`.`x`', $projection->incoming('x', $types));
    }

    public function testTypeOf(): void
    {
        $statement = (new MySqlStatementAnalyzer())->analyze('INSERT INTO years (y) VALUES (1) ON DUPLICATE KEY UPDATE y = 2');
        self::assertNotNull($statement);
        $projection = new UpsertProjection($statement, SourceText::of($statement), new StatementTokens($statement));
        $year = new \ZtdQuery\Schema\ColumnDeclaration(\ZtdQuery\Schema\ColumnTypeFamily::INTEGER, 'YEAR');

        self::assertSame($year, $projection->typeOf('Y', ['y' => $year]));
        self::assertNull($projection->typeOf('n', ['y' => $year]));
    }

    public function testOfReturnsTheIncomingRowsWhenNoKeyCanCollide(): void
    {
        $statement = (new MySqlStatementAnalyzer())->analyze('INSERT INTO logs (msg) VALUES (1) ON DUPLICATE KEY UPDATE msg = 2');
        self::assertNotNull($statement);
        $insert = $statement->writeClauses()[0] ?? null;
        self::assertInstanceOf(InsertClause::class, $insert);
        self::assertInstanceOf(UpsertClause::class, $insert->upsert);
        $incoming = new WriteSelect('SELECT 1 AS `msg`');
        $projection = new UpsertProjection($statement, SourceText::of($statement), new StatementTokens($statement));

        self::assertSame($incoming, $projection->of($incoming, $insert, $insert->upsert, 'logs', ['msg'], []));
    }

    public function testBound(): void
    {
        $analyzer = new MySqlStatementAnalyzer();
        $registry = new TableDefinitionRegistry();
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE users (id INT PRIMARY KEY, age INT)');
        self::assertNotNull($definition);
        $registry->register('users', $definition);
        $context = (new SessionCatalog($analyzer, $registry, new ShadowStore(), new ViewDefinitionSet()))->context();
        $statement = $analyzer->analyze('INSERT INTO users VALUES (1, 2) AS new ON DUPLICATE KEY UPDATE age = new.age + users.age + id + ? + (SELECT MAX(age) FROM users)', $context);
        self::assertNotNull($statement);
        $insert = $statement->writeClauses()[0] ?? null;
        self::assertInstanceOf(InsertClause::class, $insert);
        self::assertInstanceOf(UpsertClause::class, $insert->upsert);
        $assignment = $insert->upsert->assignments[0] ?? null;
        self::assertInstanceOf(Assignment::class, $assignment);
        $projection = new UpsertProjection($statement, SourceText::of($statement), new StatementTokens($statement));

        self::assertSame(
            '(`__ztd_incoming`.`age` + `__ztd_existing`.`age` + (9) + :__ztd_p1 + (SELECT MAX(age) FROM users))',
            $projection->bound($assignment->valueSpan, $insert, $insert->upsert, ['id' => '9']),
        );
    }

    public function testEdit(): void
    {
        $analyzer = new MySqlStatementAnalyzer();
        $registry = new TableDefinitionRegistry();
        $users = (new MySqlSchemaParser())->parse('CREATE TABLE users (id INT PRIMARY KEY, age INT)');
        self::assertNotNull($users);
        $registry->register('users', $users);
        $context = (new SessionCatalog($analyzer, $registry, new ShadowStore(), new ViewDefinitionSet()))->context();
        $statement = $analyzer->analyze('INSERT INTO users VALUES (1, 2) AS new (n, g) ON DUPLICATE KEY UPDATE age = g + new.n + users.age + id', $context);
        self::assertNotNull($statement);
        $insert = $statement->writeClauses()[0] ?? null;
        self::assertInstanceOf(InsertClause::class, $insert);
        self::assertInstanceOf(UpsertClause::class, $insert->upsert);
        $upsert = $insert->upsert;
        $assignment = $upsert->assignments[0] ?? null;
        self::assertInstanceOf(Assignment::class, $assignment);
        $projection = new UpsertProjection($statement, SourceText::of($statement), new StatementTokens($statement));

        self::assertSame(
            ['`__ztd_incoming`.`age`', '`__ztd_incoming`.`id`', '`__ztd_existing`.`age`', '(id + 1)'],
            array_map(
                static fn (ColumnReference $column): ?string => $projection->edit($column, $insert, $upsert, ['id' => 'id + 1']),
                $statement->columnReferencesIn($assignment->valueSpan),
            ),
        );
    }

    public function testEditLeavesAColumnOfAnotherTable(): void
    {
        $analyzer = new MySqlStatementAnalyzer();
        $registry = new TableDefinitionRegistry();
        $users = (new MySqlSchemaParser())->parse('CREATE TABLE users (id INT PRIMARY KEY, age INT)');
        self::assertNotNull($users);
        $registry->register('users', $users);
        $context = (new SessionCatalog($analyzer, $registry, new ShadowStore(), new ViewDefinitionSet()))->context();
        $statement = $analyzer->analyze('INSERT INTO users SELECT s.id, s.age FROM users AS s ON DUPLICATE KEY UPDATE age = s.age', $context);
        self::assertNotNull($statement);
        $insert = $statement->writeClauses()[0] ?? null;
        self::assertInstanceOf(InsertClause::class, $insert);
        self::assertInstanceOf(UpsertClause::class, $insert->upsert);
        $assignment = $insert->upsert->assignments[0] ?? null;
        self::assertInstanceOf(Assignment::class, $assignment);
        $column = $statement->columnReferencesIn($assignment->valueSpan)[0] ?? null;
        self::assertInstanceOf(ColumnReference::class, $column);
        $projection = new UpsertProjection($statement, SourceText::of($statement), new StatementTokens($statement));

        self::assertNull($projection->edit($column, $insert, $insert->upsert, []));
    }

    public function testIsAliasColumn(): void
    {
        $statement = (new MySqlStatementAnalyzer())->analyze('INSERT INTO users VALUES (1, 2) AS new (n, g) ON DUPLICATE KEY UPDATE age = g');
        self::assertNotNull($statement);
        $insert = $statement->writeClauses()[0] ?? null;
        self::assertInstanceOf(InsertClause::class, $insert);
        self::assertInstanceOf(UpsertClause::class, $insert->upsert);
        $projection = new UpsertProjection($statement, SourceText::of($statement), new StatementTokens($statement));

        self::assertTrue($projection->isAliasColumn('G', $insert->upsert));
        self::assertFalse($projection->isAliasColumn('age', $insert->upsert));
    }

    public function testInside(): void
    {
        $statement = (new MySqlStatementAnalyzer())->analyze('INSERT INTO users VALUES (1)');
        self::assertNotNull($statement);
        $projection = new UpsertProjection($statement, SourceText::of($statement), new StatementTokens($statement));

        self::assertTrue($projection->inside(new Span(3, 5), [new Span(10, 12), new Span(2, 5)]));
        self::assertFalse($projection->inside(new Span(3, 6), [new Span(2, 5)]));
        self::assertFalse($projection->inside(new Span(3, 5), []));
    }

    public function testConflict(): void
    {
        $statement = (new MySqlStatementAnalyzer())->analyze('INSERT INTO users VALUES (1)');
        self::assertNotNull($statement);
        $projection = new UpsertProjection($statement, SourceText::of($statement), new StatementTokens($statement));

        self::assertSame(
            '((`__ztd_existing`.`a` = `__ztd_incoming`.`a` AND `__ztd_existing`.`b` = `__ztd_incoming`.`b`) OR (`__ztd_existing`.`c` = `__ztd_incoming`.`c`))',
            $projection->conflict([['a', 'b'], [], ['c']]),
        );
        self::assertSame('FALSE', $projection->conflict([[]]));
    }

    public function testDeclaredName(): void
    {
        $statement = (new MySqlStatementAnalyzer())->analyze('INSERT INTO years (y) VALUES (1) ON DUPLICATE KEY UPDATE y = 2');
        self::assertNotNull($statement);
        $projection = new UpsertProjection($statement, SourceText::of($statement), new StatementTokens($statement));
        $type = (new MySqlColumnTypeMapper())->map('INT');

        self::assertSame('Year', $projection->declaredName('YEAR', ['Year' => $type]));
        self::assertSame('other', $projection->declaredName('other', ['Year' => $type]));
    }
}
