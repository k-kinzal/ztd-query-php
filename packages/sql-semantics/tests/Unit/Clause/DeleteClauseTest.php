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
use SqlSemantics\Clause\DeleteClause;
use SqlSemantics\QualifiedName;
use SqlSemantics\Span;

#[CoversClass(DeleteClause::class)]
#[UsesClass(TableReference::class)]
#[UsesClass(QualifiedName::class)]
#[UsesClass(Span::class)]
#[Small]
final class DeleteClauseTest extends TestCase
{
    public function testSpanReturnsClauseSpan(): void
    {
        $target = new TableReference(new Span(12, 17), new QualifiedName(null, 'users'), null, TableResolutionKind::Undeclared);
        $clause = new DeleteClause(new Span(0, 28), [$target]);

        self::assertSame(0, $clause->span()->start);
        self::assertSame(28, $clause->span()->end);
    }

    public function testKindReturnsDeleteWriteKind(): void
    {
        $target = new TableReference(new Span(12, 17), new QualifiedName(null, 'users'), null, TableResolutionKind::Undeclared);
        $clause = new DeleteClause(new Span(0, 28), [$target]);

        self::assertSame(WriteKind::Delete, $clause->kind());
    }

    public function testScopeIdReturnsEnclosingScopeIdentifier(): void
    {
        $target = new TableReference(new Span(12, 17), new QualifiedName(null, 'users'), null, TableResolutionKind::Undeclared);
        $clause = new DeleteClause(new Span(0, 28), [$target], scopeId: 4);

        self::assertSame(4, $clause->scopeId());
    }
}
