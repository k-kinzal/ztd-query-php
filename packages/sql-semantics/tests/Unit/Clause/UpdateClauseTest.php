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
use SqlSemantics\Clause\UpdateClause;
use SqlSemantics\QualifiedName;
use SqlSemantics\Span;

#[CoversClass(UpdateClause::class)]
#[UsesClass(TableReference::class)]
#[UsesClass(QualifiedName::class)]
#[UsesClass(Span::class)]
#[Small]
final class UpdateClauseTest extends TestCase
{
    public function testSpanReturnsClauseSpan(): void
    {
        $target = new TableReference(new Span(7, 12), new QualifiedName(null, 'users'), null, TableResolutionKind::Undeclared);
        $clause = new UpdateClause(new Span(0, 30), [$target], []);

        self::assertSame(0, $clause->span()->start);
        self::assertSame(30, $clause->span()->end);
    }

    public function testKindReturnsUpdateWriteKind(): void
    {
        $target = new TableReference(new Span(7, 12), new QualifiedName(null, 'users'), null, TableResolutionKind::Undeclared);
        $clause = new UpdateClause(new Span(0, 30), [$target], []);

        self::assertSame(WriteKind::Update, $clause->kind());
    }

    public function testScopeIdReturnsEnclosingScopeIdentifier(): void
    {
        $target = new TableReference(new Span(7, 12), new QualifiedName(null, 'users'), null, TableResolutionKind::Undeclared);
        $clause = new UpdateClause(new Span(0, 30), [$target], [], scopeId: 3);

        self::assertSame(3, $clause->scopeId());
    }
}
