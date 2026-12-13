<?php

declare(strict_types=1);

namespace Tests\Unit\Platform\MySql\Schema;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SqlFixture\Platform\MySql\Schema\ColumnParser as Subject;
use SqlSemantics\Platform\MySql\Semantics;

#[CoversClass(Subject::class)]
#[\PHPUnit\Framework\Attributes\UsesClass(\SqlFixture\Platform\MySql\Schema\DefaultExpression::class)]
#[\PHPUnit\Framework\Attributes\UsesClass(\SqlFixture\Platform\MySql\Schema\TypeParameters::class)]
#[\PHPUnit\Framework\Attributes\UsesClass(\SqlFixture\Schema\ColumnDefinition::class)]
#[\PHPUnit\Framework\Attributes\UsesClass(\SqlFixture\Schema\TypeShape::class)]
final class ColumnParserTest extends TestCase
{
    public function testParseColumnDefinitionPreservesFlagsAndDimensions(): void
    {
        $statement = (new Semantics())->analyze('CREATE TABLE users (id INT NOT NULL PRIMARY KEY, amount DECIMAL(8, 2) UNSIGNED DEFAULT 12.5)');
        $column = (new Subject())->parseColumnDefinition($statement->declarations()[0]->columns[1], $statement->tree()->find('type')[1]);

        self::assertSame('amount', $column->name);
        self::assertSame('DECIMAL', $column->type);
        self::assertTrue($column->unsigned);
        self::assertTrue($column->nullable);
        self::assertSame(8, $column->precision);
        self::assertSame(2, $column->scale);
        self::assertSame(12.5, $column->default);
        self::assertNull($column->enumValues);
    }

    public function testParseColumnDefinitionReadsSerialAsAnUnsignedAutoIncrementedBigint(): void
    {
        $statement = (new Semantics())->analyze('CREATE TABLE t (id SERIAL)');
        $column = (new Subject())->parseColumnDefinition($statement->declarations()[0]->columns[0], $statement->tree()->find('type')[0]);

        self::assertSame('BIGINT', $column->type);
        self::assertTrue($column->unsigned);
        self::assertTrue($column->autoIncrement);
        self::assertFalse($column->nullable);
    }

    public function testParseColumnDefinitionDecodesEnumMembers(): void
    {
        $statement = (new Semantics())->analyze("CREATE TABLE t (state ENUM('open', 'it''s') NOT NULL DEFAULT 'open')");
        $column = (new Subject())->parseColumnDefinition($statement->declarations()[0]->columns[0], $statement->tree()->find('type')[0]);

        self::assertSame(['open', "it's"], $column->enumValues);
        self::assertSame('open', $column->default);
        self::assertFalse($column->nullable);
    }
}
