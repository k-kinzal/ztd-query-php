<?php

declare(strict_types=1);

namespace Tests\Unit\Platform\Sqlite\Schema;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SqlFixture\Platform\Sqlite\Schema\TableDefinition as Subject;
use SqlSemantics\Platform\Sqlite\Semantics;
use SqlSemantics\Span;

#[CoversClass(Subject::class)]
#[\PHPUnit\Framework\Attributes\UsesClass(\SqlFixture\Platform\Sqlite\Schema\ColumnParser::class)]
#[\PHPUnit\Framework\Attributes\UsesClass(\SqlFixture\Platform\Sqlite\Schema\DefaultExpression::class)]
#[\PHPUnit\Framework\Attributes\UsesClass(\SqlFixture\Platform\Sqlite\Schema\TypeDeclaration::class)]
#[\PHPUnit\Framework\Attributes\UsesClass(\SqlFixture\Schema\ColumnDefinition::class)]
#[\PHPUnit\Framework\Attributes\UsesClass(\SqlFixture\Schema\SchemaParseException::class)]
#[\PHPUnit\Framework\Attributes\UsesClass(\SqlFixture\Schema\TypeShape::class)]
#[\PHPUnit\Framework\Attributes\UsesClass(\SqlFixture\Schema\Exception\MissingColumnDefinitionsException::class)]
final class TableDefinitionTest extends TestCase
{
    public function testExtractTableNameDropsTheSchema(): void
    {
        $statement = (new Semantics())->analyze('CREATE TABLE main.users (id INT)');

        self::assertSame('users', (new Subject())->extractTableName($statement->declarations()[0]));
    }

    public function testExtractColumnsPreservesDefinitionOrder(): void
    {
        $statement = (new Semantics())->analyze('CREATE TABLE t (b TEXT NOT NULL, a INT)');
        $columns = (new Subject())->extractColumns($statement, $statement->declarations()[0]);

        self::assertSame(['b', 'a'], array_keys($columns));
        self::assertFalse($columns['b']->nullable);
    }

    public function testExtractColumnsRejectsATableWhoseColumnsComeFromAQuery(): void
    {
        $statement = (new Semantics())->analyze('CREATE TABLE copy AS SELECT 1 AS a');

        $this->expectException(\SqlFixture\Schema\Exception\MissingColumnDefinitionsException::class);
        (new Subject())->extractColumns($statement, $statement->declarations()[0]);
    }

    public function testDefinitionWithinFindsTheNodeOfTheColumnCoveringTheSpan(): void
    {
        $sql = 'CREATE TABLE t (id INT DEFAULT 1)';
        $tree = (new Semantics())->analyze($sql)->tree();
        $start = (int) strpos($sql, 'id');

        self::assertSame('id INT', trim((string) (new Subject())->definitionWithin($tree, new Span($start, $start + 16))?->toString()));
        self::assertNull((new Subject())->definitionWithin($tree, new Span(0, 6)));
    }

    public function testExtractPrimaryKeysSpellsTheKeyAsItsColumns(): void
    {
        $statement = (new Semantics())->analyze('CREATE TABLE t (Id INT, Code TEXT, PRIMARY KEY (id, CODE))');

        self::assertSame(['Id', 'Code'], (new Subject())->extractPrimaryKeys($statement->declarations()[0]));
    }
}
