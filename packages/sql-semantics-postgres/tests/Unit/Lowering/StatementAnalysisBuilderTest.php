<?php

declare(strict_types=1);

namespace Tests\Unit\Lowering;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Binding\ColumnReference;
use SqlSemantics\Binding\ColumnResolutionKind;
use SqlSemantics\Binding\CteDefinition;
use SqlSemantics\Binding\ParameterKind;
use SqlSemantics\Binding\QueryScopeKind;
use SqlSemantics\Binding\RowShape;
use SqlSemantics\Binding\TableReference;
use SqlSemantics\Binding\TableResolutionKind;
use SqlSemantics\Binding\WithClause;
use SqlSemantics\Binding\WriteKind;
use SqlSemantics\Binding\WriteTarget;
use SqlSemantics\Clause\DeleteClause;
use SqlSemantics\Diagnostic\DiagnosticCode;
use SqlSemantics\Nullability;
use SqlSemantics\Platform\PostgreSql\Lowering\StatementAnalysisBuilder;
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
        $b = new StatementAnalysisBuilder(new Span(0, 10));
        $b->addCte(new CteDefinition(new Span(0, 5), new Span(6, 10), 'c', false, [], new RowShape([], true)));

        self::assertCount(1, $b->build()->ctes);
    }

    public function testAddTableRecordsTable(): void
    {
        $b = new StatementAnalysisBuilder(new Span(0, 10));
        $b->addTable(new TableReference(new Span(0, 5), new QualifiedName(null, 't'), null, TableResolutionKind::Declared));

        self::assertCount(1, $b->build()->tableReferences);
    }

    public function testAddColumnRecordsColumn(): void
    {
        $b = new StatementAnalysisBuilder(new Span(0, 10));
        $b->addColumn(new ColumnReference(new Span(0, 1), null, 'x', ColumnResolutionKind::Declared, null, null, TypeHint::unknown(), Nullability::Unknown));

        self::assertCount(1, $b->build()->columnReferences);
    }

    public function testAddWriteRecordsWriteTarget(): void
    {
        $b = new StatementAnalysisBuilder(new Span(0, 10));
        $table = new TableReference(new Span(0, 1), new QualifiedName(null, 't'), null, TableResolutionKind::Declared);
        $b->addWrite(new WriteTarget(new Span(0, 10), WriteKind::Insert, $table, ['a']));

        self::assertCount(1, $b->build()->writeTargets);
    }

    public function testAddSchemaEffectRecordsEffect(): void
    {
        $b = new StatementAnalysisBuilder(new Span(0, 10));
        $b->addSchemaEffect(new SchemaEffect(new Span(0, 10), SchemaEffectKind::DropTable, new QualifiedName(null, 't')));

        self::assertCount(1, $b->build()->schemaEffects);
    }

    public function testAddErrorRecordsErrorDiagnostic(): void
    {
        $b = new StatementAnalysisBuilder(new Span(0, 10));
        $b->addError(DiagnosticCode::UnknownTable, 'unknown', new Span(0, 1));

        self::assertTrue($b->build()->hasErrors());
    }

    public function testAddParameterClassifiesNumberedAndNamed(): void
    {
        $b = new StatementAnalysisBuilder(new Span(0, 10));
        $b->addParameter('$2', new Span(0, 2));
        $b->addParameter(':uid', new Span(3, 7));
        $params = $b->build()->parameters;

        self::assertCount(2, $params);
        self::assertSame(ParameterKind::Numbered, $params[0]->kind);
        self::assertSame(2, $params[0]->position);
        self::assertSame(ParameterKind::Named, $params[1]->kind);
        self::assertSame('uid', $params[1]->name);
    }

    public function testBuildProducesStatementAnalysisWithKindAndShape(): void
    {
        $b = new StatementAnalysisBuilder(new Span(0, 10));
        $b->statementKind = StatementKind::Select;
        $b->resultShape = new RowShape([], true);
        $analysis = $b->build();

        self::assertSame(StatementKind::Select, $analysis->kind);
        self::assertNotNull($analysis->shape);
    }

    public function testOpenScopeAssignsSequentialScopeIds(): void
    {
        $b = new StatementAnalysisBuilder(new Span(0, 10));
        $rootId = $b->openScope(QueryScopeKind::Root, null, new Span(0, 10));
        $subId = $b->openScope(QueryScopeKind::Subquery, $rootId, new Span(5, 9));

        self::assertSame(1, $rootId);
        self::assertSame(2, $subId);
        self::assertCount(2, $b->build()->scopes);
    }

    public function testAddWithClauseRecordsWithClause(): void
    {
        $b = new StatementAnalysisBuilder(new Span(0, 10));
        $b->addWithClause(new WithClause(new Span(0, 10), false, [], 0));

        self::assertCount(1, $b->build()->withClauses);
    }

    public function testAddWriteClauseRecordsWriteClause(): void
    {
        $b = new StatementAnalysisBuilder(new Span(0, 10));
        $table = new TableReference(new Span(0, 1), new QualifiedName(null, 't'), null, TableResolutionKind::Declared);
        $b->addWriteClause(new DeleteClause(new Span(0, 10), [$table]));

        self::assertCount(1, $b->build()->writeClauses);
    }
}
