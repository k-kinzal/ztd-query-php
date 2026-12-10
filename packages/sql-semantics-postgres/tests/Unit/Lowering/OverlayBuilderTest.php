<?php

declare(strict_types=1);

namespace Tests\Unit\Lowering;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Overlay\Binding\ColumnReference;
use SqlSemantics\Overlay\Binding\ColumnResolutionKind;
use SqlSemantics\Overlay\Binding\CteDefinition;
use SqlSemantics\Overlay\Binding\ParameterKind;
use SqlSemantics\Overlay\Binding\RowShape;
use SqlSemantics\Overlay\Binding\TableReference;
use SqlSemantics\Overlay\Binding\TableResolutionKind;
use SqlSemantics\Overlay\Binding\WriteKind;
use SqlSemantics\Overlay\Binding\WriteTarget;
use SqlSemantics\Overlay\Diagnostic\DiagnosticCode;
use SqlSemantics\Overlay\Nullability;
use SqlSemantics\Overlay\QualifiedName;
use SqlSemantics\Overlay\Schema\SchemaEffect;
use SqlSemantics\Overlay\Schema\SchemaEffectKind;
use SqlSemantics\Overlay\Span;
use SqlSemantics\Overlay\StatementKind;
use SqlSemantics\Overlay\TypeHint;
use SqlSemantics\Platform\PostgreSql\Lowering\OverlayBuilder;

#[CoversClass(OverlayBuilder::class)]
final class OverlayBuilderTest extends TestCase
{
    public function testAddCteRecordsCte(): void
    {
        $b = new OverlayBuilder(new Span(0, 10));
        $b->addCte(new CteDefinition(new Span(0, 5), new Span(6, 10), 'c', false, [], new RowShape([], true)));

        self::assertCount(1, $b->build()->ctes);
    }

    public function testAddTableRecordsTable(): void
    {
        $b = new OverlayBuilder(new Span(0, 10));
        $b->addTable(new TableReference(new Span(0, 5), new QualifiedName(null, 't'), null, TableResolutionKind::Declared));

        self::assertCount(1, $b->build()->tableReferences);
    }

    public function testAddColumnRecordsColumn(): void
    {
        $b = new OverlayBuilder(new Span(0, 10));
        $b->addColumn(new ColumnReference(new Span(0, 1), null, 'x', ColumnResolutionKind::Declared, null, null, TypeHint::unknown(), Nullability::Unknown));

        self::assertCount(1, $b->build()->columnReferences);
    }

    public function testAddWriteRecordsWriteTarget(): void
    {
        $b = new OverlayBuilder(new Span(0, 10));
        $table = new TableReference(new Span(0, 1), new QualifiedName(null, 't'), null, TableResolutionKind::Declared);
        $b->addWrite(new WriteTarget(new Span(0, 10), WriteKind::Insert, $table, ['a']));

        self::assertCount(1, $b->build()->writeTargets);
    }

    public function testAddSchemaEffectRecordsEffect(): void
    {
        $b = new OverlayBuilder(new Span(0, 10));
        $b->addSchemaEffect(new SchemaEffect(new Span(0, 10), SchemaEffectKind::DropTable, new QualifiedName(null, 't')));

        self::assertCount(1, $b->build()->schemaEffects);
    }

    public function testAddErrorRecordsErrorDiagnostic(): void
    {
        $b = new OverlayBuilder(new Span(0, 10));
        $b->addError(DiagnosticCode::UnknownTable, 'unknown', new Span(0, 1));

        self::assertTrue($b->build()->hasErrors());
    }

    public function testAddParameterClassifiesNumberedAndNamed(): void
    {
        $b = new OverlayBuilder(new Span(0, 10));
        $b->addParameter('$2', new Span(0, 2));
        $b->addParameter(':uid', new Span(3, 7));
        $params = $b->build()->parameters;

        self::assertCount(2, $params);
        self::assertSame(ParameterKind::Numbered, $params[0]->kind);
        self::assertSame(2, $params[0]->position);
        self::assertSame(ParameterKind::Named, $params[1]->kind);
        self::assertSame('uid', $params[1]->name);
    }

    public function testBuildProducesOverlayWithKindAndShape(): void
    {
        $b = new OverlayBuilder(new Span(0, 10));
        $b->statementKind = StatementKind::Select;
        $b->resultShape = new RowShape([], true);
        $overlay = $b->build();

        self::assertSame(StatementKind::Select, $overlay->kind);
        self::assertNotNull($overlay->shape);
    }
}
