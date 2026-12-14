<?php

declare(strict_types=1);

namespace Tests\Unit\Schema;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Schema\UniqueConstraint;
use SqlSemantics\Span;

#[CoversClass(UniqueConstraint::class)]
#[UsesClass(Span::class)]
#[Small]
final class UniqueConstraintTest extends TestCase
{
    public function testExposesUniqueColumnsAndSpan(): void
    {
        $uq = new UniqueConstraint('uq_tenant_email', ['tenant_id', 'email'], new Span(5, 45));

        self::assertSame('uq_tenant_email', $uq->name);
        self::assertSame(['tenant_id', 'email'], $uq->columns);
        self::assertSame(45, $uq->span?->end);
    }
}
