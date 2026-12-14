<?php

declare(strict_types=1);

namespace Tests\Unit\Schema;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\DeclaredTypeParser;
use SqlSemantics\QualifiedName;
use SqlSemantics\Schema\ColumnDeclaration;
use SqlSemantics\Schema\ColumnDefaultChange;
use SqlSemantics\Schema\SchemaEffect;
use SqlSemantics\Schema\SchemaEffectKind;
use SqlSemantics\Span;
use SqlSemantics\TypeCategory;
use SqlSemantics\TypeHint;

#[CoversClass(SchemaEffect::class)]
#[UsesClass(DeclaredTypeParser::class)]
#[UsesClass(QualifiedName::class)]
#[UsesClass(ColumnDeclaration::class)]
#[UsesClass(ColumnDefaultChange::class)]
#[UsesClass(Span::class)]
#[UsesClass(TypeCategory::class)]
#[UsesClass(TypeHint::class)]
#[Small]
final class SchemaEffectTest extends TestCase
{
    public function testExposesEffectDetails(): void
    {
        $effect = new SchemaEffect(new Span(0, 15), SchemaEffectKind::DropTable, new QualifiedName(null, 'users'), null, true);

        self::assertSame(SchemaEffectKind::DropTable, $effect->kind);
        self::assertTrue($effect->conditional);
    }

    public function testDescribesNoColumnOrKeyChangeByDefault(): void
    {
        $effect = new SchemaEffect(new Span(0, 15), SchemaEffectKind::AlterTable, new QualifiedName(null, 'users'));

        self::assertSame([], $effect->redefinedColumns);
        self::assertSame([], $effect->defaultChanges);
        self::assertNull($effect->addedPrimaryKey);
        self::assertFalse($effect->droppedPrimaryKey);
        self::assertSame([], $effect->droppedConstraints);
        self::assertSame([], $effect->columnPositions);
    }

    public function testExposesRedefinitionsDefaultsKeysAndPositions(): void
    {
        $title = new ColumnDeclaration('title', TypeHint::fromDeclaredType('VARCHAR(20)'));
        $default = new ColumnDefaultChange('value', '3', new Span(40, 41));
        $effect = new SchemaEffect(
            new Span(0, 90),
            SchemaEffectKind::AlterTable,
            new QualifiedName(null, 'items'),
            renamedColumns: ['label' => 'title'],
            redefinedColumns: ['label' => $title],
            defaultChanges: [$default],
            addedPrimaryKey: ['id', 'value'],
            droppedPrimaryKey: true,
            droppedConstraints: ['fk1'],
            columnPositions: ['title' => null, 'value' => 'id'],
        );

        self::assertSame(['label' => $title], $effect->redefinedColumns);
        self::assertSame([$default], $effect->defaultChanges);
        self::assertSame(['id', 'value'], $effect->addedPrimaryKey);
        self::assertTrue($effect->droppedPrimaryKey);
        self::assertSame(['fk1'], $effect->droppedConstraints);
        self::assertSame(['title' => null, 'value' => 'id'], $effect->columnPositions);
    }
}
