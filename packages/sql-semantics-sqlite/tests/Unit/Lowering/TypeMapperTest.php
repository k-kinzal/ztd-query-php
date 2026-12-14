<?php

declare(strict_types=1);

namespace Tests\Unit\Lowering;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Nullability;
use SqlSemantics\Platform\Sqlite\Contract\GrammarRelease;
use SqlSemantics\Platform\Sqlite\Contract\LanguageProfile;
use SqlSemantics\Platform\Sqlite\Contract\ParameterStyle;
use SqlSemantics\Platform\Sqlite\Lowering\TypeMapper;
use SqlSemantics\Platform\Sqlite\Platform;
use SqlSemantics\TypeCategory;
use SqlSemantics\TypeHint;

#[CoversClass(TypeMapper::class)]
#[UsesClass(GrammarRelease::class)]
#[UsesClass(LanguageProfile::class)]
#[UsesClass(Platform::class)]
final class TypeMapperTest extends TestCase
{
    public function testExtractRawTypeReadsTypeToken(): void
    {
        $platform = Platform::shared();
        $profile = $platform->profile(null, null, ParameterStyle::Native);
        $tree = $platform->parser($profile)->parse('CREATE TABLE t (a VARCHAR(20))');
        $typeNode = $tree->find('typetoken')[0] ?? null;

        self::assertSame('VARCHAR ( 20 )', TypeMapper::extractRawType($typeNode));
        self::assertSame('VARCHAR(20)', TypeMapper::extractRawType($typeNode, 'CREATE TABLE t (a VARCHAR(20))'));
        self::assertNull(TypeMapper::extractRawType(null));
    }

    public function testFromDeclaredTypeAppliesSqliteAffinityRules(): void
    {
        self::assertSame(TypeCategory::Integer, TypeMapper::fromDeclaredType('INT')->category);
        self::assertSame(TypeCategory::Text, TypeMapper::fromDeclaredType('VARCHAR(100)')->category);
        self::assertSame(TypeCategory::Blob, TypeMapper::fromDeclaredType('BLOB')->category);
        self::assertSame(TypeCategory::Float, TypeMapper::fromDeclaredType('DOUBLE PRECISION')->category);
        self::assertSame(TypeCategory::Numeric, TypeMapper::fromDeclaredType('DECIMAL(10,2)')->category);
        self::assertSame(TypeCategory::Unknown, TypeMapper::fromDeclaredType(null)->category);
    }

    public function testForFunctionReturnsKnownSignatures(): void
    {
        [$countType, $countNull] = TypeMapper::forFunction('COUNT', []);
        self::assertSame(TypeCategory::Integer, $countType->category);
        self::assertSame(Nullability::NonNull, $countNull);

        [$upperType] = TypeMapper::forFunction('UPPER', [[new TypeHint(TypeCategory::Text), Nullability::NonNull]]);
        self::assertSame(TypeCategory::Text, $upperType->category);
    }

    public function testForCoalescePropagatesFirstNonNullType(): void
    {
        [$type, $null] = TypeMapper::forCoalesce([
            [new TypeHint(TypeCategory::Integer), Nullability::Nullable],
            [new TypeHint(TypeCategory::Text), Nullability::NonNull],
        ]);
        self::assertSame(TypeCategory::Integer, $type->category);
        self::assertSame(Nullability::NonNull, $null);
    }

    public function testDequoteDeclaredTypeRemovesOnlyOuterQuotesAsSqliteDoes(): void
    {
        self::assertSame('my type', TypeMapper::dequoteDeclaredType('"my type"'));
        self::assertSame('TEXT', TypeMapper::dequoteDeclaredType('[TEXT]'));
        self::assertSame("'a\"b'", TypeMapper::dequoteDeclaredType("'a\"b'"));
        self::assertSame('""', TypeMapper::dequoteDeclaredType('""'));
        self::assertSame('INTEGER', TypeMapper::dequoteDeclaredType('INTEGER'));
    }

    public function testDeclaredTypeTextTrimsGeneratedAlwaysAsSqliteDoes(): void
    {
        self::assertNull(TypeMapper::declaredTypeText('GENERATED ALWAYS'));
        self::assertSame('INTEGER', TypeMapper::declaredTypeText('INTEGER GENERATED ALWAYS'));
        self::assertSame('INTEGER GENERATED', TypeMapper::declaredTypeText('INTEGER GENERATED'));
        self::assertSame('my type', TypeMapper::declaredTypeText('"my type"'));
        self::assertSame('text', TypeMapper::declaredTypeText("'text' (5)"));
        self::assertSame('x', TypeMapper::declaredTypeText('"x" "real"'));
        self::assertNull(TypeMapper::declaredTypeText('""'));
    }

    public function testLeadingQuotedStringKeepsOnlyTheQuotedStringATypeStartsWith(): void
    {
        self::assertSame("a'b", TypeMapper::leadingQuotedString("'a''b' x"));
        self::assertSame('"', TypeMapper::leadingQuotedString('""""'));
        self::assertSame('a]b', TypeMapper::leadingQuotedString('[a]]b] (3)'));
        self::assertSame('', TypeMapper::leadingQuotedString('""'));
        self::assertSame('INTEGER', TypeMapper::leadingQuotedString('INTEGER'));
    }
}
