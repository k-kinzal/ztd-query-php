<?php

declare(strict_types=1);

namespace Tests\Unit\Platform\MySql\Schema;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SqlFixture\Platform\MySql\Schema\TableDefinition as Subject;
use SqlSemantics\Platform\MySql\Semantics;
use SqlSemantics\Span;

#[CoversClass(Subject::class)]
#[\PHPUnit\Framework\Attributes\UsesClass(\SqlFixture\Platform\MySql\Schema\ColumnParser::class)]
#[\PHPUnit\Framework\Attributes\UsesClass(\SqlFixture\Platform\MySql\Schema\DefaultExpression::class)]
#[\PHPUnit\Framework\Attributes\UsesClass(\SqlFixture\Platform\MySql\Schema\TypeParameters::class)]
#[\PHPUnit\Framework\Attributes\UsesClass(\SqlFixture\Schema\ColumnDefinition::class)]
#[\PHPUnit\Framework\Attributes\UsesClass(\SqlFixture\Schema\SchemaParseException::class)]
#[\PHPUnit\Framework\Attributes\UsesClass(\SqlFixture\Schema\TypeShape::class)]
#[\PHPUnit\Framework\Attributes\UsesClass(\SqlFixture\Schema\Exception\MissingColumnDefinitionsException::class)]
final class TableDefinitionTest extends TestCase
{
    public function testExtractTableNameDropsTheDatabase(): void
    {
        $statement = (new Semantics())->analyze('CREATE TABLE shop.users (id INT)');

        self::assertSame('users', (new Subject())->extractTableName($statement->declarations()[0]));
    }

    public function testExtractColumnsPreservesDefinitions(): void
    {
        $statement = (new Semantics())->analyze('CREATE TABLE users (id INT NOT NULL PRIMARY KEY, amount DECIMAL(8, 2) UNSIGNED DEFAULT 12.5)');
        $columns = (new Subject())->extractColumns($statement, $statement->declarations()[0]);

        self::assertSame(['id', 'amount'], array_keys($columns));
        self::assertSame(8, $columns['amount']->precision);
        self::assertSame(12.5, $columns['amount']->default);
    }

    public function testExtractColumnsSkipsColumnsTheQueryOfACreateTableAsSelectSupplies(): void
    {
        $statement = (new Semantics())->analyze('CREATE TABLE copy (id INT) AS SELECT 1 AS id, 2 AS extra');

        self::assertSame(['id'], array_keys((new Subject())->extractColumns($statement, $statement->declarations()[0])));
    }

    public function testExtractColumnsRejectsATableWithoutColumnDefinitions(): void
    {
        $statement = (new Semantics())->analyze('CREATE TABLE copy LIKE original');

        $this->expectException(\SqlFixture\Schema\Exception\MissingColumnDefinitionsException::class);
        $this->expectExceptionMessage('No columns found in table: copy');

        (new Subject())->extractColumns($statement, $statement->declarations()[0]);
    }

    public function testTypeWithinFindsTheTypeOfTheColumnAndNotOfItsExpressions(): void
    {
        $sql = 'CREATE TABLE t (a VARCHAR(9) DEFAULT (CAST(1 AS CHAR)), b INT)';
        $tree = (new Semantics())->analyze($sql)->tree();

        self::assertSame(' VARCHAR(9)', (new Subject())->typeWithin($tree, new Span(16, 55))?->toString());
        self::assertSame(' INT', (new Subject())->typeWithin($tree, new Span(57, 62))?->toString());
        self::assertNull((new Subject())->typeWithin($tree, new Span(0, 15)));
    }

    public function testExtractPrimaryKeysSpellsKeyColumnsAsTheirColumns(): void
    {
        $statement = (new Semantics())->analyze('CREATE TABLE users (Id INT, tenant INT, PRIMARY KEY (tenant, ID))');

        self::assertSame(['tenant', 'Id'], (new Subject())->extractPrimaryKeys($statement->declarations()[0]));
    }

    public function testDecodedIdentifiersPreserveEmbeddedBackticks(): void
    {
        $statement = (new Semantics())->analyze('CREATE TABLE `user``data` (`user``id` INT, PRIMARY KEY (`user``id`))');
        $table = $statement->declarations()[0];
        $definition = new Subject();

        self::assertSame('user`data', $definition->extractTableName($table));
        self::assertSame(['user`id'], array_keys($definition->extractColumns($statement, $table)));
        self::assertSame(['user`id'], $definition->extractPrimaryKeys($table));
    }
}
