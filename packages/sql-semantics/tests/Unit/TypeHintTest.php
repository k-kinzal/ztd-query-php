<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use SqlSemantics\TypeCategory;
use SqlSemantics\TypeHint;

#[CoversClass(TypeHint::class)]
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
        self::assertSame(TypeCategory::Unknown, TypeHint::fromDeclaredType(null)->category);
    }
}
