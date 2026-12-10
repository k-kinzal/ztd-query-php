<?php

declare(strict_types=1);

namespace Tests\Unit\Overlay\Schema;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Overlay\Schema\SchemaEffectKind;

#[CoversClass(SchemaEffectKind::class)]
#[Small]
final class SchemaEffectKindTest extends TestCase
{
    public function testCasesExposeDdlOperations(): void
    {
        self::assertSame('create_table', SchemaEffectKind::CreateTable->value);
        self::assertSame('alter_table', SchemaEffectKind::AlterTable->value);
    }
}
