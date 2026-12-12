<?php

declare(strict_types=1);

namespace Tests\Unit\Rewrite\Shadow;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Binding\ColumnReference;
use SqlSemantics\Binding\TableReference;
use SqlSemantics\Span;
use ZtdQuery\Exception\UnsupportedSqlException;
use ZtdQuery\Platform\MySql\Rewrite\Analysis\SessionCatalog;
use ZtdQuery\Platform\MySql\Rewrite\Context\TableContextBuilder;
use ZtdQuery\Platform\MySql\Rewrite\Shadow\ShadowEdits;
use ZtdQuery\Platform\MySql\Rewrite\Shadow\ShadowRelations;
use ZtdQuery\Platform\MySql\Schema\MySqlSchemaParser;
use ZtdQuery\Platform\MySql\Sql\Analysis\MySqlStatementAnalyzer;
use ZtdQuery\Platform\MySql\Sql\Analysis\SourceText;
use ZtdQuery\Platform\MySql\Sql\Analysis\StatementTokens;
use ZtdQuery\Schema\TableDefinitionRegistry;
use ZtdQuery\Schema\ViewDefinitionSet;
use ZtdQuery\Shadow\ShadowStore;

#[CoversClass(ShadowEdits::class)]
final class ShadowEditsTest extends TestCase
{
    public function testApply(): void
    {
        $analyzer = new MySqlStatementAnalyzer(null, null, 'app');
        $registry = new TableDefinitionRegistry();
        $definition = (new MySqlSchemaParser())->parse("CREATE TABLE users (id INT PRIMARY KEY, name VARCHAR(20), size ENUM('s','l'))");
        self::assertNotNull($definition);
        $registry->register('users', $definition);
        $context = (new SessionCatalog($analyzer, $registry, new ShadowStore(), new ViewDefinitionSet()))->context();
        $statement = $analyzer->analyze('SELECT app.users.id, MATCH (app.users.name) AGAINST (?) FROM app.users USE INDEX (PRIMARY) ORDER BY app.users.size', $context);
        self::assertNotNull($statement);
        $edits = new ShadowEdits(new ShadowRelations(['users' => TableContextBuilder::contextFromDefinition($definition, [])]), $analyzer->decoder());

        self::assertSame(
            "SELECT users.id, (CASE WHEN LOCATE(LOWER(NULLIF(TRIM(CAST((:__ztd_p1) AS CHAR)), '')), LOWER(CONCAT_WS(' ', COALESCE(CAST((users.name) AS CHAR), ''))))"
            . " > 0 THEN 1.0 ELSE 0.0 END) FROM users  ORDER BY FIELD(users.size, X'73', X'6c')",
            $edits->apply($statement, SourceText::of($statement))->slice($statement->span()),
        );
    }

    public function testApplyLeavesRelationsTheShadowDoesNotHold(): void
    {
        $analyzer = new MySqlStatementAnalyzer();
        $statement = $analyzer->analyze('SELECT app.users.id FROM app.users USE INDEX (PRIMARY) WHERE id = ?');
        self::assertNotNull($statement);

        self::assertSame(
            'SELECT app.users.id FROM app.users USE INDEX (PRIMARY) WHERE id = :__ztd_p1',
            (new ShadowEdits(new ShadowRelations([]), $analyzer->decoder()))->apply($statement, SourceText::of($statement))->slice($statement->span()),
        );
    }

    public function testApplyRejectsAPartitionSelectionTheShadowCannotRead(): void
    {
        $analyzer = new MySqlStatementAnalyzer();
        $statement = $analyzer->analyze('SELECT * FROM users PARTITION (p0)');
        self::assertNotNull($statement);
        $edits = new ShadowEdits(new ShadowRelations(['users' => ['rows' => [], 'columns' => ['id'], 'columnTypes' => []]]), $analyzer->decoder());

        $this->expectException(UnsupportedSqlException::class);
        $edits->apply($statement, SourceText::of($statement));
    }

    public function testShadowedReferences(): void
    {
        $analyzer = new MySqlStatementAnalyzer();
        $statement = $analyzer->analyze('WITH c AS (SELECT 1) SELECT * FROM users JOIN orders ON 1 JOIN c ON 1 WHERE EXISTS (SELECT 1 FROM USERS u2)');
        self::assertNotNull($statement);
        $edits = new ShadowEdits(new ShadowRelations([
            'users' => ['rows' => [], 'columns' => ['id'], 'columnTypes' => []],
            'c' => ['rows' => [], 'columns' => ['id'], 'columnTypes' => []],
        ]), $analyzer->decoder());

        self::assertSame(
            ['users', 'USERS'],
            array_map(static fn (TableReference $reference): string => $reference->name->name, $edits->shadowedReferences($statement)),
        );
    }

    public function testUnqualifiedTable(): void
    {
        $analyzer = new MySqlStatementAnalyzer();
        $statement = $analyzer->analyze('SELECT * FROM app.users JOIN users u ON 1');
        self::assertNotNull($statement);
        $edits = new ShadowEdits(new ShadowRelations([]), $analyzer->decoder());
        $tokens = new StatementTokens($statement);

        self::assertEquals(
            [[new Span(14, 18), ''], null],
            array_map(static fn (TableReference $reference): ?array => $edits->unqualifiedTable($reference, $tokens), $statement->tableReferences()),
        );
    }

    public function testUnqualifiedColumn(): void
    {
        $analyzer = new MySqlStatementAnalyzer(null, null, 'app');
        $registry = new TableDefinitionRegistry();
        $users = (new MySqlSchemaParser())->parse('CREATE TABLE users (id INT PRIMARY KEY)');
        self::assertNotNull($users);
        $registry->register('users', $users);
        $orders = (new MySqlSchemaParser())->parse('CREATE TABLE orders (oid INT PRIMARY KEY)');
        self::assertNotNull($orders);
        $registry->register('orders', $orders);
        $context = (new SessionCatalog($analyzer, $registry, new ShadowStore(), new ViewDefinitionSet()))->context();
        $statement = $analyzer->analyze('SELECT app.users.id, users.id, oid, app.orders.oid FROM users, orders', $context);
        self::assertNotNull($statement);
        $edits = new ShadowEdits(new ShadowRelations(['users' => TableContextBuilder::contextFromDefinition($users, [])]), $analyzer->decoder());
        $tokens = new StatementTokens($statement);

        self::assertEquals(
            [[new Span(7, 11), ''], null, null, null],
            array_map(static fn (ColumnReference $column): ?array => $edits->unqualifiedColumn($column, $tokens), $statement->columnReferences()),
        );
    }

    public function testDroppedIndexHints(): void
    {
        $analyzer = new MySqlStatementAnalyzer();
        $statement = $analyzer->analyze('SELECT * FROM users USE INDEX (PRIMARY) JOIN other FORCE INDEX (k) ON 1 JOIN users u IGNORE INDEX FOR ORDER BY (k) ON 1');
        self::assertNotNull($statement);
        $edits = new ShadowEdits(new ShadowRelations(['users' => ['rows' => [], 'columns' => ['id'], 'columnTypes' => []]]), $analyzer->decoder());

        self::assertEquals(
            [[new Span(20, 39), ''], [new Span(85, 114), '']],
            $edits->droppedIndexHints($edits->shadowedReferences($statement), $statement, new StatementTokens($statement)),
        );
    }
}
