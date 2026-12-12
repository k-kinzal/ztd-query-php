<?php

declare(strict_types=1);

namespace Tests\Unit\Lowering;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Binding\ColumnReference;
use SqlSemantics\Binding\ColumnResolutionKind;
use SqlSemantics\Binding\CteDefinition;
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
use SqlSemantics\Platform\Sqlite\Lowering\StatementAnalysisBuilder;
use SqlSemantics\QualifiedName;
use SqlSemantics\RelationKind;
use SqlSemantics\Schema\SchemaEffect;
use SqlSemantics\Schema\SchemaEffectKind;
use SqlSemantics\Schema\TableDeclaration;
use SqlSemantics\Span;
use SqlSemantics\StatementKind;
use SqlSemantics\TypeHint;

#[CoversClass(StatementAnalysisBuilder::class)]
final class StatementAnalysisBuilderTest extends TestCase
{
    public function testAddCteRecordsCte(): void
    {
        $b = new StatementAnalysisBuilder();
        $b->addCte(new CteDefinition(new Span(0, 1), new Span(5, 10), 'c', false, [], new RowShape([], true)));
        self::assertCount(1, $b->build()->ctes);
    }

    public function testAddTableRecordsTable(): void
    {
        $b = new StatementAnalysisBuilder();
        $b->addTable(new TableReference(new Span(0, 1), new QualifiedName(null, 't'), null, TableResolutionKind::Undeclared));
        self::assertCount(1, $b->build()->tableReferences);
    }

    public function testAddColumnRecordsColumn(): void
    {
        $b = new StatementAnalysisBuilder();
        $b->addColumn(new ColumnReference(new Span(0, 2), null, 'id', ColumnResolutionKind::Undeclared, null, null, TypeHint::unknown(), Nullability::Unknown));
        self::assertCount(1, $b->build()->columnReferences);
    }

    public function testAddWriteRecordsWrite(): void
    {
        $b = new StatementAnalysisBuilder();
        $ref = new TableReference(new Span(0, 1), new QualifiedName(null, 't'), null, TableResolutionKind::Undeclared, null, null, true);
        $b->addWrite(new WriteTarget(new Span(0, 1), WriteKind::Insert, $ref));
        self::assertCount(1, $b->build()->writeTargets);
    }

    public function testAddSchemaEffectRecordsEffect(): void
    {
        $b = new StatementAnalysisBuilder();
        $decl = new TableDeclaration(new QualifiedName(null, 't'), RelationKind::BaseTable, []);
        $b->addSchemaEffect(new SchemaEffect(new Span(0, 10), SchemaEffectKind::CreateTable, $decl->name, $decl));
        self::assertCount(1, $b->build()->schemaEffects);
    }

    public function testAddErrorRecordsDiagnostic(): void
    {
        $b = new StatementAnalysisBuilder();
        $b->addError(DiagnosticCode::UnknownTable, 'missing', new Span(0, 1));
        self::assertTrue($b->build()->hasErrors());
    }

    public function testAddParameterRecordsPositionalAndNamedParams(): void
    {
        $b = new StatementAnalysisBuilder();
        $b->addParameter('?', new Span(0, 1));
        $b->addParameter('?5', new Span(2, 4));
        $b->addParameter(':name', new Span(5, 10));
        $analysis = $b->build();

        self::assertCount(3, $analysis->parameters);
        self::assertSame(1, $analysis->parameters[0]->position);
        self::assertSame(5, $analysis->parameters[1]->position);
        self::assertSame('name', $analysis->parameters[2]->name);
    }

    public function testBuildProducesImmutableStatementAnalysis(): void
    {
        $b = new StatementAnalysisBuilder();
        $b->statementKind = StatementKind::Select;
        self::assertSame(StatementKind::Select, $b->build()->kind);
    }

    public function testOpenScopeAssignsSequentialIdsAndRecordsScope(): void
    {
        $b = new StatementAnalysisBuilder();
        $root = $b->openScope(null, QueryScopeKind::Root, new Span(0, 20));
        $sub = $b->openScope($root, QueryScopeKind::Subquery, new Span(5, 15), 'sub');

        self::assertSame(1, $root);
        self::assertSame(2, $sub);
        self::assertCount(2, $b->build()->scopes);
        self::assertSame(1, $b->build()->scopes[1]->parentId);
        self::assertSame('sub', $b->build()->scopes[1]->label);
    }

    public function testAddWithClauseRecordsWithClause(): void
    {
        $b = new StatementAnalysisBuilder();
        $cte = new CteDefinition(new Span(5, 6), new Span(11, 20), 'c', false, [], new RowShape([], true));
        $b->addWithClause(new WithClause(new Span(0, 25), false, [$cte], 0));

        self::assertCount(1, $b->build()->withClauses);
    }

    public function testAddWriteClauseRecordsWriteClause(): void
    {
        $b = new StatementAnalysisBuilder();
        $ref = new TableReference(new Span(12, 17), new QualifiedName(null, 'users'), null, TableResolutionKind::Declared);
        $b->addWriteClause(new DeleteClause(new Span(0, 17), [$ref]));

        self::assertCount(1, $b->build()->writeClauses);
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

    public function testAddUnconditionalErrorSurvivesTheDowngradeOfUnreadCtes(): void
    {
        $builder = new StatementAnalysisBuilder(new Span(0, 60));
        $builder->addCte(new CteDefinition(new Span(5, 20), new Span(10, 19), 'c', false, [], new RowShape([], false)));
        $builder->addCte(new CteDefinition(new Span(22, 40), new Span(27, 39), 'c', false, [], new RowShape([], false)));
        $builder->addError(DiagnosticCode::UnknownColumn, 'in the body', new Span(30, 33));
        $builder->addUnconditionalError(DiagnosticCode::DuplicateAlias, 'duplicate name', new Span(22, 23));

        $builder->downgradeUnreadCteDiagnostics();

        self::assertSame(
            [DiagnosticSeverity::Warning, DiagnosticSeverity::Error],
            array_map(static fn (Diagnostic $diagnostic): DiagnosticSeverity => $diagnostic->severity, $builder->diagnostics),
        );
        self::assertSame([1 => true], $builder->unconditional);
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
