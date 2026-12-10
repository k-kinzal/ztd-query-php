<?php

declare(strict_types=1);

namespace Tests\Unit\Overlay;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Overlay\Binding\ColumnReference;
use SqlSemantics\Overlay\Binding\ColumnResolutionKind;
use SqlSemantics\Overlay\Binding\TableReference;
use SqlSemantics\Overlay\Binding\TableResolutionKind;
use SqlSemantics\Overlay\Diagnostic\Diagnostic;
use SqlSemantics\Overlay\Diagnostic\DiagnosticCode;
use SqlSemantics\Overlay\Diagnostic\DiagnosticSeverity;
use SqlSemantics\Overlay\Nullability;
use SqlSemantics\Overlay\Overlay;
use SqlSemantics\Overlay\QualifiedName;
use SqlSemantics\Overlay\Span;
use SqlSemantics\Overlay\StatementKind;
use SqlSemantics\Overlay\TypeHint;

#[CoversClass(Overlay::class)]
#[Small]
final class OverlayTest extends TestCase
{
    public function testHasErrorsDetectsErrorSeverityDiagnostics(): void
    {
        $warn = new Diagnostic(DiagnosticCode::DuplicateAlias, 'dup', null, DiagnosticSeverity::Warning);
        $err = new Diagnostic(DiagnosticCode::UnknownColumn, 'missing', new Span(7, 9), DiagnosticSeverity::Error);

        self::assertFalse((new Overlay(StatementKind::Select, new Span(0, 10), [], [], [], [], [], [], [], null, [$warn]))->hasErrors());
        self::assertTrue((new Overlay(StatementKind::Select, new Span(0, 10), [], [], [], [], [], [], [], null, [$warn, $err]))->hasErrors());
    }

    public function testTableReferencesInFiltersBySpan(): void
    {
        $base = new TableReference(new Span(14, 19), new QualifiedName(null, 'users'), null, TableResolutionKind::Declared);
        $other = new TableReference(new Span(25, 30), new QualifiedName(null, 'items'), null, TableResolutionKind::Declared);
        $overlay = new Overlay(StatementKind::Select, new Span(0, 30), [], [], [], [$base, $other]);

        self::assertSame([$base], $overlay->tableReferencesIn(new Span(10, 20)));
    }

    public function testColumnReferencesInFiltersBySpan(): void
    {
        $col = new ColumnReference(new Span(7, 9), null, 'id', ColumnResolutionKind::Declared, null, null, TypeHint::unknown(), Nullability::NonNull);
        $other = new ColumnReference(new Span(20, 24), null, 'name', ColumnResolutionKind::Declared, null, null, TypeHint::unknown(), Nullability::Nullable);
        $overlay = new Overlay(StatementKind::Select, new Span(0, 30), [], [], [], [], [$col, $other]);

        self::assertSame([$col], $overlay->columnReferencesIn(new Span(0, 10)));
    }

    public function testExternalTableReferencesExcludesCommonTables(): void
    {
        $base = new TableReference(new Span(14, 19), new QualifiedName(null, 'users'), null, TableResolutionKind::Declared);
        $cte = new TableReference(new Span(25, 26), new QualifiedName(null, 'c'), null, TableResolutionKind::CommonTable);
        $overlay = new Overlay(StatementKind::Select, new Span(0, 30), [], [], [], [$base, $cte]);

        self::assertSame([$base], $overlay->externalTableReferences());
    }
}
