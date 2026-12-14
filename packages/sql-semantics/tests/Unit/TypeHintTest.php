<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\DeclaredTypeParser;
use SqlSemantics\TypeCategory;
use SqlSemantics\TypeHint;

#[CoversClass(TypeHint::class)]
#[UsesClass(DeclaredTypeParser::class)]
#[UsesClass(TypeCategory::class)]
#[Small]
final class TypeHintTest extends TestCase
{
    public function testUnknownReturnsUnknownCategory(): void
    {
        $unknown = TypeHint::unknown();
        self::assertSame(TypeCategory::Unknown, $unknown->category);
        self::assertNull($unknown->declaredType);
    }

    public function testFromDeclaredTypeNormalizesAndClassifies(): void
    {
        $hint = TypeHint::fromDeclaredType('  varchar(255) ');
        self::assertSame(TypeCategory::Text, $hint->category);
        self::assertSame('varchar(255)', $hint->declaredType);
        self::assertSame(255, $hint->length);
        self::assertNull($hint->precision);
        self::assertFalse($hint->unsigned);
        self::assertSame([], $hint->enumValues);
        self::assertSame(TypeCategory::Unknown, TypeHint::fromDeclaredType(null)->category);

        $decimal = TypeHint::fromDeclaredType('DECIMAL(10, 2) UNSIGNED');
        self::assertSame(TypeCategory::Numeric, $decimal->category);
        self::assertNull($decimal->length);
        self::assertSame(10, $decimal->precision);
        self::assertSame(2, $decimal->scale);
        self::assertTrue($decimal->unsigned);

        $enum = TypeHint::fromDeclaredType("ENUM('draft', 'it''s', \"done\")");
        self::assertSame(['draft', "it's", 'done'], $enum->enumValues);
        self::assertNull($enum->length);
    }
}
