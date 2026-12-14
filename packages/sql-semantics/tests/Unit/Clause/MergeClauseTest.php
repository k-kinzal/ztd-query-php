<?php

declare(strict_types=1);

namespace Tests\Unit\Clause;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Binding\TableReference;
use SqlSemantics\Binding\TableResolutionKind;
use SqlSemantics\Binding\WriteKind;
use SqlSemantics\Clause\MergeClause;
use SqlSemantics\QualifiedName;
use SqlSemantics\Span;

#[CoversClass(MergeClause::class)]
#[UsesClass(TableReference::class)]
#[UsesClass(QualifiedName::class)]
#[UsesClass(Span::class)]
#[Small]
final class MergeClauseTest extends TestCase
{
    public function testSpanReturnsClauseSpan(): void
    {
        $target = new TableReference(new Span(11, 16), new QualifiedName(null, 'users'), 't', TableResolutionKind::Undeclared);
        $clause = new MergeClause(new Span(0, 80), $target, new Span(23, 30), null, new Span(34, 48), []);

        self::assertSame(0, $clause->span()->start);
        self::assertSame(80, $clause->span()->end);
    }

    public function testKindReturnsMergeWriteKind(): void
    {
        $target = new TableReference(new Span(11, 16), new QualifiedName(null, 'users'), 't', TableResolutionKind::Undeclared);
        $clause = new MergeClause(new Span(0, 80), $target, new Span(23, 30), null, new Span(34, 48), []);

        self::assertSame(WriteKind::Merge, $clause->kind());
    }

    public function testScopeIdReturnsEnclosingScopeIdentifier(): void
    {
        $target = new TableReference(new Span(11, 16), new QualifiedName(null, 'users'), 't', TableResolutionKind::Undeclared);
        $clause = new MergeClause(new Span(0, 80), $target, new Span(23, 30), null, new Span(34, 48), [], scopeId: 5);

        self::assertSame(5, $clause->scopeId());
    }
}
