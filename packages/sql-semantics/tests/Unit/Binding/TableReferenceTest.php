<?php

declare(strict_types=1);

namespace Tests\Unit\Binding;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Binding\TableReference;
use SqlSemantics\Binding\TableResolutionKind;
use SqlSemantics\QualifiedName;
use SqlSemantics\Span;

#[CoversClass(TableReference::class)]
#[UsesClass(QualifiedName::class)]
#[UsesClass(Span::class)]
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
