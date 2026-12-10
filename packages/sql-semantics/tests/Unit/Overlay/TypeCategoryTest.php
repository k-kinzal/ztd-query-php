<?php

declare(strict_types=1);

namespace Tests\Unit\Overlay;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Overlay\TypeCategory;

#[CoversClass(TypeCategory::class)]
#[Small]
final class TypeCategoryTest extends TestCase
{
    public function testFromUpperTypeClassifiesCommonSqlTypes(): void
    {
        self::assertSame(TypeCategory::Integer, TypeCategory::fromUpperType('BIGINT'));
        self::assertSame(TypeCategory::Boolean, TypeCategory::fromUpperType('BOOLEAN'));
        self::assertSame(TypeCategory::Text, TypeCategory::fromUpperType('VARCHAR(255)'));
        self::assertSame(TypeCategory::Blob, TypeCategory::fromUpperType('BYTEA'));
        self::assertSame(TypeCategory::Float, TypeCategory::fromUpperType('DOUBLE PRECISION'));
        self::assertSame(TypeCategory::Numeric, TypeCategory::fromUpperType('DECIMAL(10,2)'));
        self::assertSame(TypeCategory::DateTime, TypeCategory::fromUpperType('TIMESTAMP'));
        self::assertSame(TypeCategory::Json, TypeCategory::fromUpperType('JSONB'));
        self::assertSame(TypeCategory::Unknown, TypeCategory::fromUpperType('GEOMETRY'));
    }
}
