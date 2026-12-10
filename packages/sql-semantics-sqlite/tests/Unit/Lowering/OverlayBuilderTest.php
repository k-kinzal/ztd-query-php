<?php

declare(strict_types=1);

namespace Tests\Unit\Lowering;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Overlay\Binding\ColumnReference;
use SqlSemantics\Overlay\Binding\ColumnResolutionKind;
use SqlSemantics\Overlay\Binding\CteDefinition;
use SqlSemantics\Overlay\Binding\RowShape;
use SqlSemantics\Overlay\Binding\TableReference;
use SqlSemantics\Overlay\Binding\TableResolutionKind;
use SqlSemantics\Overlay\Binding\WriteKind;
use SqlSemantics\Overlay\Binding\WriteTarget;
use SqlSemantics\Overlay\Diagnostic\DiagnosticCode;
use SqlSemantics\Overlay\Nullability;
use SqlSemantics\Overlay\QualifiedName;
use SqlSemantics\Overlay\RelationKind;
use SqlSemantics\Overlay\Schema\SchemaEffect;
use SqlSemantics\Overlay\Schema\SchemaEffectKind;
use SqlSemantics\Overlay\Schema\TableDeclaration;
use SqlSemantics\Overlay\Span;
use SqlSemantics\Overlay\StatementKind;
use SqlSemantics\Overlay\TypeHint;
use SqlSemantics\Platform\Sqlite\Lowering\OverlayBuilder;

#[CoversClass(OverlayBuilder::class)]
final class OverlayBuilderTest extends TestCase
{
    public function testAddCteRecordsCte(): void
    {
        $b = new OverlayBuilder();
        $b->addCte(new CteDefinition(new Span(0, 1), new Span(5, 10), 'c', false, [], new RowShape([], true)));
        self::assertCount(1, $b->build()->ctes);
    }

    public function testAddTableRecordsTable(): void
    {
        $b = new OverlayBuilder();
        $b->addTable(new TableReference(new Span(0, 1), new QualifiedName(null, 't'), null, TableResolutionKind::Undeclared));
        self::assertCount(1, $b->build()->tableReferences);
    }

    public function testAddColumnRecordsColumn(): void
    {
        $b = new OverlayBuilder();
        $b->addColumn(new ColumnReference(new Span(0, 2), null, 'id', ColumnResolutionKind::Undeclared, null, null, TypeHint::unknown(), Nullability::Unknown));
        self::assertCount(1, $b->build()->columnReferences);
    }

    public function testAddWriteRecordsWrite(): void
    {
        $b = new OverlayBuilder();
        $ref = new TableReference(new Span(0, 1), new QualifiedName(null, 't'), null, TableResolutionKind::Undeclared, null, null, true);
        $b->addWrite(new WriteTarget(new Span(0, 1), WriteKind::Insert, $ref));
        self::assertCount(1, $b->build()->writeTargets);
    }

    public function testAddSchemaEffectRecordsEffect(): void
    {
        $b = new OverlayBuilder();
        $decl = new TableDeclaration(new QualifiedName(null, 't'), RelationKind::BaseTable, []);
        $b->addSchemaEffect(new SchemaEffect(new Span(0, 10), SchemaEffectKind::CreateTable, $decl->name, $decl));
        self::assertCount(1, $b->build()->schemaEffects);
    }

    public function testAddErrorRecordsDiagnostic(): void
    {
        $b = new OverlayBuilder();
        $b->addError(DiagnosticCode::UnknownTable, 'missing', new Span(0, 1));
        self::assertTrue($b->build()->hasErrors());
    }

    public function testAddParameterRecordsPositionalAndNamedParams(): void
    {
        $b = new OverlayBuilder();
        $b->addParameter('?', new Span(0, 1));
        $b->addParameter('?5', new Span(2, 4));
        $b->addParameter(':name', new Span(5, 10));
        $overlay = $b->build();

        self::assertCount(3, $overlay->parameters);
        self::assertSame(1, $overlay->parameters[0]->position);
        self::assertSame(5, $overlay->parameters[1]->position);
        self::assertSame('name', $overlay->parameters[2]->name);
    }

    public function testBuildProducesImmutableOverlay(): void
    {
        $b = new OverlayBuilder();
        $b->statementKind = StatementKind::Select;
        self::assertSame(StatementKind::Select, $b->build()->kind);
    }
}
