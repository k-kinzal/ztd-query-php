<?php

declare(strict_types=1);

namespace Tests\Unit\Overlay\Binding;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Overlay\Binding\ParameterKind;
use SqlSemantics\Overlay\Binding\ParameterReference;
use SqlSemantics\Overlay\Span;

#[CoversClass(ParameterReference::class)]
#[Small]
final class ParameterReferenceTest extends TestCase
{
    public function testExposesParameterMetadata(): void
    {
        $param = new ParameterReference(new Span(10, 12), ParameterKind::Numbered, '$1', 1, null);

        self::assertSame(ParameterKind::Numbered, $param->kind);
        self::assertSame('$1', $param->raw);
        self::assertSame(1, $param->position);
    }
}
