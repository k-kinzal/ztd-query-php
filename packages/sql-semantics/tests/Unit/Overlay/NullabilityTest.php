<?php

declare(strict_types=1);

namespace Tests\Unit\Overlay;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Overlay\Nullability;

#[CoversClass(Nullability::class)]
#[Small]
final class NullabilityTest extends TestCase
{
    public function testWidenFollowsThreeValuedLattice(): void
    {
        self::assertSame(Nullability::Nullable, Nullability::NonNull->widen(Nullability::Nullable));
        self::assertSame(Nullability::Nullable, Nullability::Nullable->widen(Nullability::NonNull));
        self::assertSame(Nullability::Unknown, Nullability::NonNull->widen(Nullability::Unknown));
        self::assertSame(Nullability::NonNull, Nullability::NonNull->widen(Nullability::NonNull));
    }
}
