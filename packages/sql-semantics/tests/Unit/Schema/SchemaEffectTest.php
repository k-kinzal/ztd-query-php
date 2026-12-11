<?php

declare(strict_types=1);

namespace Tests\Unit\Schema;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use SqlSemantics\QualifiedName;
use SqlSemantics\Schema\SchemaEffect;
use SqlSemantics\Schema\SchemaEffectKind;
use SqlSemantics\Span;

#[CoversClass(SchemaEffect::class)]
#[Small]
final class SchemaEffectTest extends TestCase
{
    public function testExposesEffectDetails(): void
    {
        $effect = new SchemaEffect(new Span(0, 15), SchemaEffectKind::DropTable, new QualifiedName(null, 'users'), null, true);

        self::assertSame(SchemaEffectKind::DropTable, $effect->kind);
        self::assertTrue($effect->conditional);
    }
}
