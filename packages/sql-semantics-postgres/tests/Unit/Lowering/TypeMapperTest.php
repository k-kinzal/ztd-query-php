<?php

declare(strict_types=1);

namespace Tests\Unit\Lowering;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SqlParser\PostgreSql\PostgreSqlParser;
use SqlSemantics\Platform\PostgreSql\Lowering\TypeMapper;
use SqlSemantics\TypeCategory;
use SqlSemantics\TypeHint;

#[CoversClass(TypeMapper::class)]
final class TypeMapperTest extends TestCase
{
    #[DataProvider('providerTypes')]
    public function testFromDeclaredTypeClassifiesPgTypes(string $declared, TypeCategory $expected): void
    {
        self::assertSame($expected, TypeMapper::fromDeclaredType($declared)->category);
    }

    public function testTypeTextExtractsTypeNameFromAst(): void
    {
        $tree = (new PostgreSqlParser('pg-17.2'))->parse('SELECT 1::bigint');
        $typename = $tree->find('Typename')[0];

        self::assertSame('bigint', TypeMapper::typeText($typename));
    }

    #[DataProvider('providerWrittenTypes')]
    public function testTypeTextSpellsTheTypeWithOneSpaceBetweenWords(string $written, string $expected): void
    {
        $tree = (new PostgreSqlParser('pg-17.2'))->parse("CREATE TABLE t (c $written)");
        $typename = $tree->find('Typename')[0];

        self::assertSame($expected, TypeMapper::typeText($typename));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function providerWrittenTypes(): iterable
    {
        yield 'modifiers' => ['numeric( 10 , 2 )', 'numeric(10,2)'];
        yield 'modifier after a space' => ['varchar (50)', 'varchar(50)'];
        yield 'array' => ['int [ ]', 'int[]'];
        yield 'sized array' => ['int[3]', 'int[3]'];
        yield 'words' => ["timestamp  with\ntime /* c */ zone", 'timestamp with time zone'];
        yield 'words with modifier' => ['character varying(5)', 'character varying(5)'];
        yield 'qualified' => ['public . my_domain', 'public.my_domain'];
        yield 'quoted' => ['"MyType"', '"MyType"'];
        yield 'words after a modifier' => ['timestamp(3) with time zone', 'timestamp(3) with time zone'];
        yield 'words after a spaced modifier' => ['time (6) without time zone', 'time(6) without time zone'];
        yield 'array of a type with a modifier' => ['character varying(10)[]', 'character varying(10)[]'];
    }

    public function testFromConstNodeClassifiesLiterals(): void
    {
        $parser = new PostgreSqlParser('pg-17.2');

        self::assertSame(TypeCategory::Integer, TypeMapper::fromConstNode($parser->parse('SELECT 42')->find('AexprConst')[0])->category);
        self::assertSame(TypeCategory::Numeric, TypeMapper::fromConstNode($parser->parse('SELECT 3.14')->find('AexprConst')[0])->category);
        self::assertSame(TypeCategory::Text, TypeMapper::fromConstNode($parser->parse("SELECT 'hi'")->find('AexprConst')[0])->category);
        self::assertSame(TypeCategory::Boolean, TypeMapper::fromConstNode($parser->parse('SELECT true')->find('AexprConst')[0])->category);
        self::assertSame(TypeCategory::Null, TypeMapper::fromConstNode($parser->parse('SELECT NULL')->find('AexprConst')[0])->category);
    }

    public function testSystemColumnTypeClassifiesSystemColumns(): void
    {
        self::assertSame(TypeCategory::Integer, TypeMapper::systemColumnType('tableoid')->category);
        self::assertSame(TypeCategory::Text, TypeMapper::systemColumnType('ctid')->category);
    }

    public function testFromFunctionCallTypesFunctionsWithAFixedResult(): void
    {
        $text = new TypeHint(TypeCategory::Text, 'text');
        self::assertSame('text', TypeMapper::fromFunctionCall('upper', [$text])->declaredType);
        self::assertSame(TypeCategory::Unknown, TypeMapper::fromFunctionCall('upper', [TypeHint::unknown()])->category);
        self::assertSame(TypeCategory::Unknown, TypeMapper::fromFunctionCall('lower', [$text, $text])->category);
        self::assertSame(TypeCategory::Integer, TypeMapper::fromFunctionCall('length', [])->category);
        self::assertSame(TypeCategory::DateTime, TypeMapper::fromFunctionCall('now', [])->category);
        self::assertSame(TypeCategory::Json, TypeMapper::fromFunctionCall('jsonb_agg', [])->category);
        self::assertSame(TypeCategory::Unknown, TypeMapper::fromFunctionCall('substr', [$text])->category);
    }

    public function testClassifyBaseHandlesKnownAndUnknown(): void
    {
        self::assertSame(TypeCategory::Json, TypeMapper::classifyBase('jsonb'));
        self::assertSame(TypeCategory::Unknown, TypeMapper::classifyBase('custom_enum'));
    }

    public function testIsSerialTypeDetectsSerialTypes(): void
    {
        self::assertTrue(TypeMapper::isSerialType('SERIAL'));
        self::assertTrue(TypeMapper::isSerialType('bigserial'));
        self::assertTrue(TypeMapper::isSerialType('smallserial'));
        self::assertFalse(TypeMapper::isSerialType('INTEGER'));
        self::assertFalse(TypeMapper::isSerialType(null));
    }

    /**
     * @return iterable<string, array{string, TypeCategory}>
     */
    public static function providerTypes(): iterable
    {
        yield 'int' => ['INTEGER', TypeCategory::Integer];
        yield 'bigserial' => ['BIGSERIAL', TypeCategory::Integer];
        yield 'numeric' => ['NUMERIC(10, 2)', TypeCategory::Numeric];
        yield 'double' => ['DOUBLE PRECISION', TypeCategory::Float];
        yield 'varchar' => ['VARCHAR(255)', TypeCategory::Text];
        yield 'bytea' => ['BYTEA', TypeCategory::Blob];
        yield 'bool' => ['BOOLEAN', TypeCategory::Boolean];
        yield 'date' => ['DATE', TypeCategory::DateTime];
        yield 'timestamptz' => ['TIMESTAMP WITH TIME ZONE', TypeCategory::DateTime];
        yield 'jsonb' => ['JSONB', TypeCategory::Json];
        yield 'uuid' => ['UUID', TypeCategory::Text];
    }
}
