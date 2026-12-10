<?php

declare(strict_types=1);

namespace Tests\Unit\Lowering;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Overlay\Binding\ColumnReference;
use SqlSemantics\Overlay\Binding\ColumnResolutionKind;
use SqlSemantics\Overlay\Binding\CteDefinition;
use SqlSemantics\Overlay\Binding\Field;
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
use SqlSemantics\Platform\MySql\Lowering\OverlayBuilder;

#[CoversClass(OverlayBuilder::class)]
final class OverlayBuilderTest extends TestCase
{
    public function testAddCteRecordsCte(): void
    {
        $builder = new OverlayBuilder(new Span(0, 10));
        $builder->addCte(new CteDefinition(new Span(0, 10), new Span(4, 10), 'c', false, [], new RowShape([new Field('id', new Span(0, 2), TypeHint::unknown(), Nullability::Unknown)], true)));

        self::assertCount(1, $builder->build()->ctes);
    }

    public function testAddTableRecordsTableReference(): void
    {
        $builder = new OverlayBuilder(new Span(0, 10));
        $builder->addTable(new TableReference(new Span(0, 5), new QualifiedName(null, 'users'), 'u', TableResolutionKind::Declared));

        self::assertCount(1, $builder->build()->tableReferences);
    }

    public function testAddColumnRecordsColumnReference(): void
    {
        $builder = new OverlayBuilder(new Span(0, 10));
        $builder->addColumn(new ColumnReference(new Span(0, 4), 'u', 'id', ColumnResolutionKind::Declared, null, null, TypeHint::unknown(), Nullability::Unknown));

        self::assertCount(1, $builder->build()->columnReferences);
    }

    public function testAddWriteRecordsWriteTarget(): void
    {
        $builder = new OverlayBuilder(new Span(0, 10));
        $tableRef = new TableReference(new Span(0, 5), new QualifiedName(null, 'users'), null, TableResolutionKind::Declared, null, null, true);
        $builder->addWrite(new WriteTarget(new Span(0, 5), WriteKind::Insert, $tableRef));

        self::assertCount(1, $builder->build()->writeTargets);
    }

    public function testAddSchemaEffectRecordsEffect(): void
    {
        $builder = new OverlayBuilder(new Span(0, 10));
        $builder->addSchemaEffect(new SchemaEffect(new Span(0, 10), SchemaEffectKind::DropTable, new QualifiedName(null, 'users')));

        self::assertCount(1, $builder->build()->schemaEffects);
    }

    public function testAddErrorRecordsDiagnostic(): void
    {
        $builder = new OverlayBuilder(new Span(0, 10));
        $builder->addError(DiagnosticCode::UnknownColumn, 'missing', new Span(0, 3));

        self::assertTrue($builder->build()->hasErrors());
    }

    public function testAddParameterRecordsMarker(): void
    {
        $builder = new OverlayBuilder(new Span(0, 10));
        $builder->addParameter('?', new Span(0, 1));

        self::assertCount(1, $builder->build()->parameters);
    }

    public function testBuildReturnsImmutableOverlayWithKindAndShape(): void
    {
        $builder = new OverlayBuilder(new Span(0, 10));
        $builder->statementKind = StatementKind::Select;
        $builder->resultShape = new RowShape([new Field('id', new Span(0, 2), TypeHint::unknown(), Nullability::Unknown)], true);
        $overlay = $builder->build();

        self::assertSame(StatementKind::Select, $overlay->kind);
        self::assertNotNull($overlay->shape);
        self::assertCount(1, $overlay->shape->fields);
    }
}
