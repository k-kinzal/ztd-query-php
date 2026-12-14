<?php

declare(strict_types=1);

namespace Tests\Unit\Fixture\Validation;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SqlFixture\Fixture\Validation\OverrideValidator as Subject;
use SqlFixture\Schema\ColumnDefinition;
use SqlFixture\Schema\TableSchema;

#[CoversClass(Subject::class)]
#[\PHPUnit\Framework\Attributes\UsesClass(\SqlFixture\Fixture\Exception\InvalidOverrideException::class)]
#[\PHPUnit\Framework\Attributes\UsesClass(ColumnDefinition::class)]
#[\PHPUnit\Framework\Attributes\UsesClass(TableSchema::class)]
#[\PHPUnit\Framework\Attributes\UsesClass(\SqlFixture\Fixture\Exception\UnknownOverrideColumnException::class)]
#[\PHPUnit\Framework\Attributes\UsesClass(\SqlFixture\Fixture\Exception\NullOverrideException::class)]
#[\PHPUnit\Framework\Attributes\UsesClass(\SqlFixture\Fixture\Exception\GeneratedColumnOverrideException::class)]
final class OverrideValidatorTest extends TestCase
{
    public function testAssertOverridesFitSchemaAcceptsNullableAndExplicitKeys(): void
    {
        $schema = new TableSchema('a', ['id' => new ColumnDefinition('id', 'INT', autoIncrement: true), 'name' => new ColumnDefinition('name', 'TEXT', nullable: true)], ['id']);
        (new Subject())->assertOverridesFitSchema($schema, ['id' => 10, 'name' => null]);
        self::assertSame(['id', 'name'], array_keys($schema->columns));
    }

    public function testAssertOverridesFitSchemaReadsAnIntegerKeyAsTheColumnNameItSpells(): void
    {
        $schema = (new \SqlFixture\Platform\Sqlite\SqliteSchemaParser())->parse('CREATE TABLE a ("0" INT, "12" TEXT)');
        (new Subject())->assertOverridesFitSchema($schema, ['0' => 1, 12 => null]);
        self::assertSame(['0', '12'], $schema->getColumnNames());
    }
}
