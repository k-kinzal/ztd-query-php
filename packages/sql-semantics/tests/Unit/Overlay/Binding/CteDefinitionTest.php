<?php

declare(strict_types=1);

namespace Tests\Unit\Overlay\Binding;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Overlay\Binding\CteDefinition;
use SqlSemantics\Overlay\Binding\RowShape;
use SqlSemantics\Overlay\Span;

#[CoversClass(CteDefinition::class)]
#[Small]
final class CteDefinitionTest extends TestCase
{
    public function testExposesCteDefinitionMetadata(): void
    {
        $shape = new RowShape([], false);
        $cte = new CteDefinition(new Span(5, 25), new Span(12, 24), 'c', true, ['id'], $shape);

        self::assertSame('c', $cte->name);
        self::assertTrue($cte->recursive);
        self::assertSame(['id'], $cte->columnAliases);
        self::assertSame($shape, $cte->shape);
    }
}
