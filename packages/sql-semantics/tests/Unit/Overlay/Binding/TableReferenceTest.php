<?php

declare(strict_types=1);

namespace Tests\Unit\Overlay\Binding;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Overlay\Binding\TableReference;
use SqlSemantics\Overlay\Binding\TableResolutionKind;
use SqlSemantics\Overlay\QualifiedName;
use SqlSemantics\Overlay\Span;

#[CoversClass(TableReference::class)]
#[Small]
final class TableReferenceTest extends TestCase
{
    public function testEffectiveNamePrefersAliasOverTableName(): void
    {
        $aliased = new TableReference(new Span(0, 10), new QualifiedName(null, 'users'), 'u', TableResolutionKind::Declared);
        $plain = new TableReference(new Span(0, 5), new QualifiedName(null, 'users'), null, TableResolutionKind::Declared);

        self::assertSame('u', $aliased->effectiveName());
        self::assertSame('users', $plain->effectiveName());
    }
}
