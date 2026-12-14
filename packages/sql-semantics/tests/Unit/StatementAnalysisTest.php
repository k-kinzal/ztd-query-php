<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Binding\ColumnReference;
use SqlSemantics\Binding\ColumnResolutionKind;
use SqlSemantics\Binding\TableReference;
use SqlSemantics\Binding\TableResolutionKind;
use SqlSemantics\Diagnostic\Diagnostic;
use SqlSemantics\Diagnostic\DiagnosticCode;
use SqlSemantics\Diagnostic\DiagnosticSeverity;
use SqlSemantics\Nullability;
use SqlSemantics\QualifiedName;
use SqlSemantics\Span;
use SqlSemantics\StatementAnalysis;
use SqlSemantics\StatementKind;
use SqlSemantics\TypeHint;

#[CoversClass(StatementAnalysis::class)]
#[UsesClass(TableReference::class)]
#[UsesClass(QualifiedName::class)]
#[UsesClass(Span::class)]
#[UsesClass(ColumnReference::class)]
#[UsesClass(Diagnostic::class)]
#[UsesClass(TypeHint::class)]
#[Small]
final class StatementAnalysisTest extends TestCase
{
    public function testHasErrorsDetectsErrorSeverityDiagnostics(): void
    {
        $warn = new Diagnostic(DiagnosticCode::DuplicateAlias, 'dup', null, DiagnosticSeverity::Warning);
        $err = new Diagnostic(DiagnosticCode::UnknownColumn, 'missing', new Span(7, 9), DiagnosticSeverity::Error);

        self::assertFalse((new StatementAnalysis(StatementKind::Select, new Span(0, 10), [], [], [], [], [], [], [], null, [$warn]))->hasErrors());
        self::assertTrue((new StatementAnalysis(StatementKind::Select, new Span(0, 10), [], [], [], [], [], [], [], null, [$warn, $err]))->hasErrors());
    }

    public function testTableReferencesInFiltersBySpan(): void
    {
        $base = new TableReference(new Span(14, 19), new QualifiedName(null, 'users'), null, TableResolutionKind::Declared);
        $other = new TableReference(new Span(25, 30), new QualifiedName(null, 'items'), null, TableResolutionKind::Declared);
        $analysis = new StatementAnalysis(StatementKind::Select, new Span(0, 30), [], [], [], [$base, $other]);

        self::assertSame([$base], $analysis->tableReferencesIn(new Span(10, 20)));
    }

    public function testColumnReferencesInFiltersBySpan(): void
    {
        $col = new ColumnReference(new Span(7, 9), null, 'id', ColumnResolutionKind::Declared, null, null, TypeHint::unknown(), Nullability::NonNull);
        $other = new ColumnReference(new Span(20, 24), null, 'name', ColumnResolutionKind::Declared, null, null, TypeHint::unknown(), Nullability::Nullable);
        $analysis = new StatementAnalysis(StatementKind::Select, new Span(0, 30), [], [], [], [], [$col, $other]);

        self::assertSame([$col], $analysis->columnReferencesIn(new Span(0, 10)));
    }

    public function testExternalTableReferencesExcludesCommonTables(): void
    {
        $base = new TableReference(new Span(14, 19), new QualifiedName(null, 'users'), null, TableResolutionKind::Declared);
        $cte = new TableReference(new Span(25, 26), new QualifiedName(null, 'c'), null, TableResolutionKind::CommonTable);
        $analysis = new StatementAnalysis(StatementKind::Select, new Span(0, 30), [], [], [], [$base, $cte]);

        self::assertSame([$base], $analysis->externalTableReferences());
    }
}
