<?php

declare(strict_types=1);

namespace Tests\Unit\Lowering;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Binding\ColumnReference;
use SqlSemantics\Binding\ColumnResolutionKind;
use SqlSemantics\Binding\CteDefinition;
use SqlSemantics\Binding\Field;
use SqlSemantics\Binding\QueryScopeKind;
use SqlSemantics\Binding\RowShape;
use SqlSemantics\Binding\TableReference;
use SqlSemantics\Binding\TableResolutionKind;
use SqlSemantics\Binding\WithClause;
use SqlSemantics\Binding\WriteKind;
use SqlSemantics\Binding\WriteTarget;
use SqlSemantics\Clause\DeleteClause;
use SqlSemantics\Diagnostic\Diagnostic;
use SqlSemantics\Diagnostic\DiagnosticCode;
use SqlSemantics\Diagnostic\DiagnosticSeverity;
use SqlSemantics\Nullability;
use SqlSemantics\Platform\MySql\Lowering\StatementAnalysisBuilder;
use SqlSemantics\QualifiedName;
use SqlSemantics\Schema\SchemaEffect;
use SqlSemantics\Schema\SchemaEffectKind;
use SqlSemantics\Span;
use SqlSemantics\StatementKind;
use SqlSemantics\TypeHint;

#[CoversClass(StatementAnalysisBuilder::class)]
final class StatementAnalysisBuilderTest extends TestCase
{
    public function testAddCteRecordsCte(): void
    {
        $builder = new StatementAnalysisBuilder(new Span(0, 10));
        $builder->addCte(new CteDefinition(new Span(0, 10), new Span(4, 10), 'c', false, [], new RowShape([new Field('id', new Span(0, 2), TypeHint::unknown(), Nullability::Unknown)], true)));

        self::assertCount(1, $builder->build()->ctes);
    }

    public function testAddTableRecordsTableReference(): void
    {
        $builder = new StatementAnalysisBuilder(new Span(0, 10));
        $builder->addTable(new TableReference(new Span(0, 5), new QualifiedName(null, 'users'), 'u', TableResolutionKind::Declared));

        self::assertCount(1, $builder->build()->tableReferences);
    }

    public function testAddColumnRecordsColumnReference(): void
    {
        $builder = new StatementAnalysisBuilder(new Span(0, 10));
        $builder->addColumn(new ColumnReference(new Span(0, 4), 'u', 'id', ColumnResolutionKind::Declared, null, null, TypeHint::unknown(), Nullability::Unknown));

        self::assertCount(1, $builder->build()->columnReferences);
    }

    public function testAddWriteRecordsWriteTarget(): void
    {
        $builder = new StatementAnalysisBuilder(new Span(0, 10));
        $tableRef = new TableReference(new Span(0, 5), new QualifiedName(null, 'users'), null, TableResolutionKind::Declared, null, null, true);
        $builder->addWrite(new WriteTarget(new Span(0, 5), WriteKind::Insert, $tableRef));

        self::assertCount(1, $builder->build()->writeTargets);
    }

    public function testAddSchemaEffectRecordsEffect(): void
    {
        $builder = new StatementAnalysisBuilder(new Span(0, 10));
        $builder->addSchemaEffect(new SchemaEffect(new Span(0, 10), SchemaEffectKind::DropTable, new QualifiedName(null, 'users')));

        self::assertCount(1, $builder->build()->schemaEffects);
    }

    public function testAddErrorRecordsDiagnostic(): void
    {
        $builder = new StatementAnalysisBuilder(new Span(0, 10));
        $builder->addError(DiagnosticCode::UnknownColumn, 'missing', new Span(0, 3));

        self::assertTrue($builder->build()->hasErrors());
    }

    public function testInsertErrorRecordsTheErrorBeforeTheOneAtThePosition(): void
    {
        $builder = new StatementAnalysisBuilder(new Span(0, 10));
        $builder->addError(DiagnosticCode::UnknownColumn, 'first', new Span(0, 3));
        $builder->addError(DiagnosticCode::NonUpdatableTarget, 'second', new Span(4, 6));

        $builder->insertError(1, DiagnosticCode::InvalidRecursion, 'inserted', new Span(0, 10));

        self::assertSame(['first', 'inserted', 'second'], array_map(static fn (Diagnostic $diagnostic): string => $diagnostic->message, $builder->build()->diagnostics));
        self::assertSame(DiagnosticSeverity::Error, $builder->diagnostics[1]->severity);
    }

    public function testAddParameterRecordsMarker(): void
    {
        $builder = new StatementAnalysisBuilder(new Span(0, 10));
        $builder->addParameter('?', new Span(0, 1));

        self::assertCount(1, $builder->build()->parameters);
    }

    public function testOpenScopeAssignsSequentialScopeIds(): void
    {
        $builder = new StatementAnalysisBuilder(new Span(0, 20));
        $root = $builder->openScope(QueryScopeKind::Root, new Span(0, 20));
        $sub = $builder->openScope(QueryScopeKind::Subquery, new Span(5, 15), $root);

        self::assertSame(1, $root);
        self::assertSame(2, $sub);
        self::assertCount(2, $builder->build()->scopes);
    }

    public function testAddWithClauseRecordsWithClause(): void
    {
        $builder = new StatementAnalysisBuilder(new Span(0, 20));
        $builder->addWithClause(new WithClause(new Span(0, 10), false, [], 1));

        self::assertCount(1, $builder->build()->withClauses);
    }

    public function testAddWriteClauseRecordsWriteClause(): void
    {
        $builder = new StatementAnalysisBuilder(new Span(0, 20));
        $ref = new TableReference(new Span(12, 17), new QualifiedName(null, 'users'), null, TableResolutionKind::Declared);
        $builder->addWriteClause(new DeleteClause(new Span(0, 20), [$ref]));

        self::assertCount(1, $builder->build()->writeClauses);
    }

    public function testBuildReturnsImmutableStatementAnalysisWithKindAndShape(): void
    {
        $builder = new StatementAnalysisBuilder(new Span(0, 10));
        $builder->statementKind = StatementKind::Select;
        $builder->resultShape = new RowShape([new Field('id', new Span(0, 2), TypeHint::unknown(), Nullability::Unknown)], true);
        $analysis = $builder->build();

        self::assertSame(StatementKind::Select, $analysis->kind);
        self::assertNotNull($analysis->shape);
        self::assertCount(1, $analysis->shape->fields);
    }

    public function testMarkWriteTargetMarksOnlyTheGivenReference(): void
    {
        $builder = new StatementAnalysisBuilder(new Span(0, 10));
        $users = new TableReference(new Span(0, 5), new QualifiedName(null, 'users'), 'u', TableResolutionKind::Declared);
        $builder->addTable($users);
        $builder->addTable(new TableReference(new Span(6, 10), new QualifiedName(null, 'orders'), 'o', TableResolutionKind::Declared));

        $marked = $builder->markWriteTarget($users);

        self::assertTrue($marked->writeTarget);
        self::assertSame($marked, $builder->markWriteTarget($marked));
        self::assertSame([true, false], array_map(static fn (TableReference $table): bool => $table->writeTarget, $builder->build()->tableReferences));
    }

    public function testDowngradeUnreadCteDiagnosticsFollowsReadsThroughOtherCtes(): void
    {
        $builder = new StatementAnalysisBuilder(new Span(0, 90));
        $unread = new CteDefinition(new Span(5, 20), new Span(10, 19), 'a', false, [], new RowShape([], false));
        $readThroughC = new CteDefinition(new Span(22, 40), new Span(27, 39), 'b', false, [], new RowShape([], false));
        $read = new CteDefinition(new Span(42, 60), new Span(47, 59), 'c', false, [], new RowShape([], false));
        $builder->addCte($unread);
        $builder->addCte($readThroughC);
        $builder->addCte($read);
        $builder->addTable(new TableReference(new Span(50, 51), new QualifiedName(null, 'b'), null, TableResolutionKind::CommonTable, null, $readThroughC));
        $builder->addTable(new TableReference(new Span(80, 81), new QualifiedName(null, 'c'), null, TableResolutionKind::CommonTable, null, $read));
        $builder->addError(DiagnosticCode::UnknownTable, 'in a', new Span(12, 15));
        $builder->addError(DiagnosticCode::UnknownTable, 'in b', new Span(30, 33));
        $builder->addError(DiagnosticCode::UnknownTable, 'outside', new Span(70, 75));

        $builder->downgradeUnreadCteDiagnostics();

        self::assertSame(
            [DiagnosticSeverity::Warning, DiagnosticSeverity::Error, DiagnosticSeverity::Error],
            array_map(static fn (Diagnostic $diagnostic): DiagnosticSeverity => $diagnostic->severity, $builder->diagnostics),
        );
    }

    public function testInsideUnreadCteAnswersForSpansInsideCtesNotYetRead(): void
    {
        $builder = new StatementAnalysisBuilder(new Span(0, 40));
        $builder->addCte(new CteDefinition(new Span(5, 20), new Span(10, 19), 'a', false, [], new RowShape([], false)));

        self::assertTrue($builder->insideUnreadCte(new Span(12, 15), []));
        self::assertFalse($builder->insideUnreadCte(new Span(12, 15), [5 => true]));
        self::assertFalse($builder->insideUnreadCte(new Span(25, 30), []));
    }
}
