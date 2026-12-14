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

#[CoversClass(DeclaredTypeParser::class)]
#[UsesClass(TypeCategory::class)]
#[UsesClass(TypeHint::class)]
#[Small]
final class DeclaredTypeParserTest extends TestCase
{
    public function testParseExtractsModifiersAndEnumValues(): void
    {
        $numeric = DeclaredTypeParser::parse('NUMERIC(12, 4) UNSIGNED');
        self::assertSame(TypeCategory::Numeric, $numeric->category);
        self::assertSame(12, $numeric->precision);
        self::assertSame(4, $numeric->scale);
        self::assertTrue($numeric->unsigned);

        $set = DeclaredTypeParser::parse("SET('read', 'write')");
        self::assertSame(TypeCategory::Text, $set->category);
        self::assertSame(['read', 'write'], $set->enumValues);
    }

    public function testExtractEnumValuesDecodesEscapedQuotes(): void
    {
        self::assertSame(['a', "b'c", 'd"e'], DeclaredTypeParser::extractEnumValues("ENUM('a', 'b''c', \"d\"\"e\")", "ENUM('A', 'B''C', \"D\"\"E\")"));
        self::assertSame(['active', "in'active", 'a\\b'], DeclaredTypeParser::extractEnumValues("ENUM('active', 'in\\'active', 'a\\\\b')", "ENUM('ACTIVE', 'IN\\'ACTIVE', 'A\\\\B')"));
        self::assertSame(['a\\b', "c'd"], DeclaredTypeParser::extractEnumValues("ENUM('a\\b', 'c''d')", "ENUM('A\\B', 'C''D')", false));
        self::assertSame([], DeclaredTypeParser::extractEnumValues('VARCHAR(10)', 'VARCHAR(10)'));
    }

    public function testReadQuotedLiteralRespectsBackslashEscapesFlag(): void
    {
        self::assertSame(["a'b\\c", 9], DeclaredTypeParser::readQuotedLiteral("'a\\'b\\\\c'", 0, true));
        self::assertSame(['a\\b', 5], DeclaredTypeParser::readQuotedLiteral("'a\\b'", 0, false));
    }

    public function testExtractNumericParametersDistinguishesLengthAndPrecision(): void
    {
        self::assertSame([255, null, null], DeclaredTypeParser::extractNumericParameters('VARCHAR(255)', TypeCategory::Text));
        self::assertSame([null, 10, null], DeclaredTypeParser::extractNumericParameters('DECIMAL(10)', TypeCategory::Numeric));
        self::assertSame([null, 10, 2], DeclaredTypeParser::extractNumericParameters('DECIMAL(10, 2)', TypeCategory::Numeric));
        self::assertSame([null, null, null], DeclaredTypeParser::extractNumericParameters('TEXT', TypeCategory::Text));
    }
}
