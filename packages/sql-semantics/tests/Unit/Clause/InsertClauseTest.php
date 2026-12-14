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
use SqlSemantics\Clause\InsertClause;
use SqlSemantics\Clause\InsertSourceKind;
use SqlSemantics\QualifiedName;
use SqlSemantics\Span;

#[CoversClass(InsertClause::class)]
#[UsesClass(TableReference::class)]
#[UsesClass(QualifiedName::class)]
#[UsesClass(Span::class)]
#[Small]
final class InsertClauseTest extends TestCase
{
    public function testSpanReturnsClauseSpan(): void
    {
        $target = new TableReference(new Span(12, 17), new QualifiedName(null, 'users'), null, TableResolutionKind::Undeclared);
        $clause = new InsertClause(new Span(0, 35), false, false, $target, ['id'], InsertSourceKind::Values);

        self::assertSame(0, $clause->span()->start);
        self::assertSame(35, $clause->span()->end);
    }

    public function testKindDistinguishesInsertAndReplace(): void
    {
        $target = new TableReference(new Span(12, 17), new QualifiedName(null, 'users'), null, TableResolutionKind::Undeclared);
        $insert = new InsertClause(new Span(0, 35), false, false, $target, ['id'], InsertSourceKind::Values);
        $replace = new InsertClause(new Span(0, 35), true, false, $target, ['id'], InsertSourceKind::Values);

        self::assertSame(WriteKind::Insert, $insert->kind());
        self::assertSame(WriteKind::Replace, $replace->kind());
    }

    public function testScopeIdReturnsEnclosingScopeIdentifier(): void
    {
        $target = new TableReference(new Span(12, 17), new QualifiedName(null, 'users'), null, TableResolutionKind::Undeclared);
        $clause = new InsertClause(new Span(0, 35), false, true, $target, ['id'], InsertSourceKind::DefaultValues, scopeId: 2);

        self::assertSame(2, $clause->scopeId());
        self::assertTrue($clause->ignore);
    }
}
