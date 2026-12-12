<?php

declare(strict_types=1);

namespace Tests\Unit\Rewrite\Shadow;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Binding\ColumnReference;
use SqlSemantics\Span;
use ZtdQuery\Platform\MySql\Rewrite\Analysis\SessionCatalog;
use ZtdQuery\Platform\MySql\Rewrite\Context\TableContextBuilder;
use ZtdQuery\Platform\MySql\Rewrite\Shadow\MemberOrdering;
use ZtdQuery\Platform\MySql\Rewrite\Shadow\ShadowRelations;
use ZtdQuery\Platform\MySql\Schema\MySqlSchemaParser;
use ZtdQuery\Platform\MySql\Sql\Analysis\MySqlStatementAnalyzer;
use ZtdQuery\Platform\MySql\Sql\Analysis\SourceText;
use ZtdQuery\Platform\MySql\Sql\Analysis\StatementTokens;
use ZtdQuery\Schema\TableDefinitionRegistry;
use ZtdQuery\Schema\ViewDefinitionSet;
use ZtdQuery\Shadow\ShadowStore;

#[CoversClass(MemberOrdering::class)]
final class MemberOrderingTest extends TestCase
{
    public function testEdits(): void
    {
        $analyzer = new MySqlStatementAnalyzer();
        $registry = new TableDefinitionRegistry();
        $definition = (new MySqlSchemaParser())->parse("CREATE TABLE items (id INT PRIMARY KEY, size ENUM('small','large'), tags SET('a','b','c'))");
        self::assertNotNull($definition);
        $registry->register('items', $definition);
        $context = (new SessionCatalog($analyzer, $registry, new ShadowStore(), new ViewDefinitionSet()))->context();
        $statement = $analyzer->analyze("SELECT size AS s FROM items i WHERE size = 'small' ORDER BY i.size DESC, tags, s, id, size + 0", $context);
        self::assertNotNull($statement);
        $source = SourceText::of($statement);

        $edits = (new MemberOrdering(new ShadowRelations(['items' => TableContextBuilder::contextFromDefinition($definition, [])])))->edits($statement, $source, new StatementTokens($statement));

        self::assertSame(
            "SELECT size AS s FROM items i WHERE size = 'small' ORDER BY FIELD(i.size, X'736d616c6c', X'6c61726765') DESC,"
            . " (IF(FIND_IN_SET(X'61', tags) > 0, 1, 0) + IF(FIND_IN_SET(X'62', tags) > 0, 2, 0) + IF(FIND_IN_SET(X'63', tags) > 0, 4, 0)),"
            . " FIELD(s, X'736d616c6c', X'6c61726765'), id, size + 0",
            $source->withEdits($edits)->slice($statement->span()),
        );
    }

    public function testEditsLeaveColumnsOfRelationsTheShadowDoesNotHold(): void
    {
        $analyzer = new MySqlStatementAnalyzer();
        $registry = new TableDefinitionRegistry();
        $definition = (new MySqlSchemaParser())->parse("CREATE TABLE items (id INT PRIMARY KEY, size ENUM('small','large'))");
        self::assertNotNull($definition);
        $registry->register('items', $definition);
        $context = (new SessionCatalog($analyzer, $registry, new ShadowStore(), new ViewDefinitionSet()))->context();
        $statement = $analyzer->analyze('SELECT size FROM items ORDER BY size', $context);
        self::assertNotNull($statement);

        self::assertSame([], (new MemberOrdering(new ShadowRelations([])))->edits($statement, SourceText::of($statement), new StatementTokens($statement)));
    }

    public function testEditsOrderAColumnOfADerivedTableByItsMembers(): void
    {
        $analyzer = new MySqlStatementAnalyzer();
        $registry = new TableDefinitionRegistry();
        $definition = (new MySqlSchemaParser())->parse("CREATE TABLE items (id INT PRIMARY KEY, size ENUM('small','large'))");
        self::assertNotNull($definition);
        $registry->register('items', $definition);
        $context = (new SessionCatalog($analyzer, $registry, new ShadowStore(), new ViewDefinitionSet()))->context();
        $statement = $analyzer->analyze('SELECT size FROM (SELECT size FROM items) AS d ORDER BY size', $context);
        self::assertNotNull($statement);
        $source = SourceText::of($statement);

        $edits = (new MemberOrdering(new ShadowRelations(['items' => TableContextBuilder::contextFromDefinition($definition, [])])))->edits($statement, $source, new StatementTokens($statement));

        self::assertSame(
            "SELECT size FROM (SELECT size FROM items) AS d ORDER BY FIELD(size, X'736d616c6c', X'6c61726765')",
            $source->withEdits($edits)->slice($statement->span()),
        );
    }

    public function testColumnAt(): void
    {
        $analyzer = new MySqlStatementAnalyzer();
        $registry = new TableDefinitionRegistry();
        $definition = (new MySqlSchemaParser())->parse("CREATE TABLE items (id INT PRIMARY KEY, size ENUM('small','large'))");
        self::assertNotNull($definition);
        $registry->register('items', $definition);
        $context = (new SessionCatalog($analyzer, $registry, new ShadowStore(), new ViewDefinitionSet()))->context();
        $statement = $analyzer->analyze('SELECT id FROM items ORDER BY size + 0', $context);
        self::assertNotNull($statement);
        $ordering = new MemberOrdering(new ShadowRelations(['items' => TableContextBuilder::contextFromDefinition($definition, [])]));

        self::assertSame('size', $ordering->columnAt($statement, new Span(30, 34))?->name);
        self::assertNull($ordering->columnAt($statement, new Span(30, 38)));
        self::assertNull((new MemberOrdering(new ShadowRelations([])))->columnAt($statement, new Span(30, 34)));
    }

    public function testIsSet(): void
    {
        $analyzer = new MySqlStatementAnalyzer();
        $registry = new TableDefinitionRegistry();
        $definition = (new MySqlSchemaParser())->parse("CREATE TABLE items (size ENUM('a','b'), tags SET('a','b'))");
        self::assertNotNull($definition);
        $registry->register('items', $definition);
        $context = (new SessionCatalog($analyzer, $registry, new ShadowStore(), new ViewDefinitionSet()))->context();
        $statement = $analyzer->analyze('SELECT size, tags FROM items', $context);
        self::assertNotNull($statement);
        $ordering = new MemberOrdering(new ShadowRelations([]));

        self::assertSame(
            [false, true],
            array_map(static fn (ColumnReference $column): bool => $ordering->isSet($column), $statement->columnReferences()),
        );
    }

    public function testPosition(): void
    {
        self::assertSame("FIELD(`size`, X'736d616c6c', X'69742773')", (new MemberOrdering(new ShadowRelations([])))->position('`size`', ['small', "it's"]));
    }

    public function testBits(): void
    {
        self::assertSame(
            "(IF(FIND_IN_SET(X'61', t.tags) > 0, 1, 0) + IF(FIND_IN_SET(X'62', t.tags) > 0, 2, 0) + IF(FIND_IN_SET(X'63', t.tags) > 0, 4, 0))",
            (new MemberOrdering(new ShadowRelations([])))->bits('t.tags', ['a', 'b', 'c']),
        );
    }

    public function testLiteral(): void
    {
        self::assertSame("X'612762'", MemberOrdering::literal("a'b"));
        self::assertSame("X''", MemberOrdering::literal(''));
    }
}
