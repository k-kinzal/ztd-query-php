<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use SqlSemantics\RelationKind;

#[CoversClass(RelationKind::class)]
#[Small]
final class RelationKindTest extends TestCase
{
    public function testCasesExposeRelationCategories(): void
    {
        self::assertSame('base_table', RelationKind::BaseTable->value);
        self::assertSame('view', RelationKind::View->value);
    }
}
