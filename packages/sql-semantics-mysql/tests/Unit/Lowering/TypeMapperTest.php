<?php

declare(strict_types=1);

namespace Tests\Unit\Lowering;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Platform\MySql\Lowering\TypeMapper;
use SqlSemantics\TypeCategory;
use SqlSemantics\TypeHint;

#[CoversClass(TypeMapper::class)]
final class TypeMapperTest extends TestCase
{
    public function testFromDeclaredTypeMapsMysqlTypes(): void
    {
        self::assertSame(TypeCategory::Integer, TypeMapper::fromDeclaredType('BIGINT UNSIGNED')->category);
        self::assertSame(TypeCategory::Numeric, TypeMapper::fromDeclaredType('DECIMAL(10, 2)')->category);
        self::assertSame(TypeCategory::Text, TypeMapper::fromDeclaredType('VARCHAR(255)')->category);
        self::assertSame(TypeCategory::DateTime, TypeMapper::fromDeclaredType('DATETIME')->category);
        self::assertSame(TypeCategory::Json, TypeMapper::fromDeclaredType('JSON')->category);
        self::assertSame(TypeCategory::Unknown, TypeMapper::fromDeclaredType(null)->category);
    }

    public function testFromFunctionNameMapsKnownMysqlFunctions(): void
    {
        self::assertSame(TypeCategory::Integer, TypeMapper::fromFunctionName('COUNT')->category);
        self::assertSame(TypeCategory::Text, TypeMapper::fromFunctionName('CONCAT')->category);
        self::assertSame(TypeCategory::DateTime, TypeMapper::fromFunctionName('NOW')->category);
        self::assertSame(TypeCategory::Json, TypeMapper::fromFunctionName('JSON_OBJECT')->category);
        self::assertSame(TypeCategory::Unknown, TypeMapper::fromFunctionName('CUSTOM_UDF')->category);
    }

    public function testWidenPromotesCompatibleNumericTypes(): void
    {
        $int = new TypeHint(TypeCategory::Integer, 'INT');
        $dec = new TypeHint(TypeCategory::Numeric, 'DECIMAL');
        $text = new TypeHint(TypeCategory::Text, 'VARCHAR');

        self::assertSame(TypeCategory::Numeric, TypeMapper::widen($int, $dec)->category);
        self::assertSame(TypeCategory::Text, TypeMapper::widen($int, $text)->category);
        self::assertSame(TypeCategory::Integer, TypeMapper::widen(TypeHint::unknown(), $int)->category);
    }

    public function testIsSerialTypeDetectsSerialAlias(): void
    {
        self::assertTrue(TypeMapper::isSerialType('SERIAL'));
        self::assertTrue(TypeMapper::isSerialType(' serial '));
        self::assertFalse(TypeMapper::isSerialType('BIGINT UNSIGNED'));
        self::assertFalse(TypeMapper::isSerialType(null));
    }
}
