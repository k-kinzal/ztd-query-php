<?php

declare(strict_types=1);

namespace Tests\Unit\Schema;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Binding\TableResolutionKind;
use SqlSemantics\DeclaredTypeParser;
use SqlSemantics\Nullability;
use SqlSemantics\QualifiedName;
use SqlSemantics\RelationKind;
use SqlSemantics\Schema\CatalogLookup;
use SqlSemantics\Schema\CatalogReducer;
use SqlSemantics\Schema\CheckConstraint;
use SqlSemantics\Schema\ColumnDeclaration;
use SqlSemantics\Schema\ColumnDefaultChange;
use SqlSemantics\Schema\ConstraintAlteration;
use SqlSemantics\Schema\ForeignKeyConstraint;
use SqlSemantics\Schema\SchemaEffect;
use SqlSemantics\Schema\SchemaEffectKind;
use SqlSemantics\Schema\TableDeclaration;
use SqlSemantics\Schema\UniqueConstraint;
use SqlSemantics\Span;
use SqlSemantics\TypeCategory;
use SqlSemantics\TypeHint;

#[CoversClass(CatalogReducer::class)]
#[UsesClass(ConstraintAlteration::class)]
#[UsesClass(ColumnDefaultChange::class)]
#[UsesClass(DeclaredTypeParser::class)]
#[UsesClass(QualifiedName::class)]
#[UsesClass(CatalogLookup::class)]
#[UsesClass(CheckConstraint::class)]
#[UsesClass(ColumnDeclaration::class)]
#[UsesClass(ForeignKeyConstraint::class)]
#[UsesClass(SchemaEffect::class)]
#[UsesClass(TableDeclaration::class)]
#[UsesClass(UniqueConstraint::class)]
#[UsesClass(Span::class)]
#[UsesClass(TypeCategory::class)]
#[UsesClass(TypeHint::class)]
#[Small]
final class CatalogReducerTest extends TestCase
{
    public function testMatchInSchemaFindsMatchingDeclarations(): void
    {
        $users = new TableDeclaration(new QualifiedName(null, 'users'), RelationKind::BaseTable, []);

        self::assertSame([$users], CatalogReducer::matchInSchema([$users], 'main', 'USERS', 'main', true));
    }

    public function testOutcomeClassifiesDeclaredAmbiguousAndMissing(): void
    {
        $users = new TableDeclaration(new QualifiedName(null, 'users'), RelationKind::BaseTable, []);

        self::assertSame(TableResolutionKind::Declared, CatalogReducer::outcome([$users], true)->kind);
        self::assertSame(TableResolutionKind::Ambiguous, CatalogReducer::outcome([$users, $users], true)->kind);
        self::assertSame(TableResolutionKind::Missing, CatalogReducer::outcome([], true)->kind);
    }

    public function testApplyOneDispatchesIndexNoOp(): void
    {
        $users = new TableDeclaration(new QualifiedName(null, 'users'), RelationKind::BaseTable, []);
        $effect = new SchemaEffect(new Span(0, 10), SchemaEffectKind::CreateIndex, new QualifiedName(null, 'idx'));

        self::assertSame([$users], CatalogReducer::applyOne([$users], $effect, 'main', true));
    }

    public function testApplyCreateAddsDeclaration(): void
    {
        $users = new TableDeclaration(new QualifiedName(null, 'users'), RelationKind::BaseTable, []);
        $effect = new SchemaEffect(new Span(0, 10), SchemaEffectKind::CreateTable, $users->name, $users);

        self::assertSame([$users], CatalogReducer::applyCreate([], $effect, 'main', true));
    }

    public function testApplyDropRemovesMatchingDeclaration(): void
    {
        $users = new TableDeclaration(new QualifiedName(null, 'users'), RelationKind::BaseTable, []);

        self::assertSame([], CatalogReducer::applyDrop([$users], new QualifiedName(null, 'users'), 'main', true));
    }

    public function testApplyAlterRenamesTableAndUpdatesColumns(): void
    {
        $id = new ColumnDeclaration('id', TypeHint::fromDeclaredType('INT'), Nullability::NonNull);
        $users = new TableDeclaration(new QualifiedName(null, 'users'), RelationKind::BaseTable, [$id]);
        $email = new ColumnDeclaration('email', TypeHint::fromDeclaredType('TEXT'));
        $alter = new SchemaEffect(new Span(0, 10), SchemaEffectKind::AlterTable, $users->name, null, false, new QualifiedName(null, 'accounts'), [$email], [], ['id' => 'uid']);
        $altered = CatalogReducer::applyAlter([$users], $alter, 'main', true);

        self::assertSame('accounts', $altered[0]->name->name);
    }

    public function testAlterColumnsAppliesDropsRenamesAndAdditions(): void
    {
        $id = new ColumnDeclaration('id', TypeHint::fromDeclaredType('INT'), Nullability::NonNull);
        $name = new ColumnDeclaration('name', TypeHint::fromDeclaredType('TEXT'), Nullability::Nullable);
        $email = new ColumnDeclaration('email', TypeHint::fromDeclaredType('TEXT'));
        $alter = new SchemaEffect(new Span(0, 10), SchemaEffectKind::AlterTable, new QualifiedName(null, 'users'), null, false, null, [$email], ['name'], ['id' => 'uid']);

        self::assertSame(['uid', 'email'], array_map(static fn (ColumnDeclaration $c): string => $c->name, CatalogReducer::alterColumns([$id, $name], $alter, true)));
    }

    public function testIsDroppedChecksCaseInsensitiveMembership(): void
    {
        self::assertTrue(CatalogReducer::isDropped('NAME', ['name'], true));
        self::assertFalse(CatalogReducer::isDropped('id', ['name'], true));
    }

    public function testRenamedColumnReturnsTargetNameOrNull(): void
    {
        self::assertSame('uid', CatalogReducer::renamedColumn('ID', ['id' => 'uid'], true));
        self::assertNull(CatalogReducer::renamedColumn('email', ['id' => 'uid'], true));
    }

    public function testApplyAlterCarriesTheConstraintsThroughTheAlteration(): void
    {
        $users = new TableDeclaration(
            new QualifiedName(null, 'users'),
            RelationKind::BaseTable,
            [new ColumnDeclaration('id', TypeHint::unknown()), new ColumnDeclaration('age', TypeHint::unknown())],
            primaryKey: ['id'],
            uniqueConstraints: [new UniqueConstraint(null, ['id', 'age'])],
            checkConstraints: [new CheckConstraint(null, 'age > 0', new Span(0, 7), null, 'age')],
        );
        $email = new ColumnDeclaration('email', TypeHint::unknown());
        $check = new CheckConstraint(null, "email <> ''", new Span(0, 11), null, 'email');
        $reference = new ForeignKeyConstraint(null, ['email'], new QualifiedName(null, 'mails'));
        $alter = new SchemaEffect(new Span(0, 10), SchemaEffectKind::AlterTable, $users->name, renamedColumns: ['id' => 'uid'], addedForeignKeys: [$reference], addedCheckConstraints: [$check]);
        $altered = CatalogReducer::applyAlter([$users], $alter, 'main', true)[0];

        self::assertSame(['uid'], $altered->primaryKey);
        self::assertSame(['uid', 'age'], $altered->uniqueConstraints[0]->columns);
        self::assertSame([$reference], $altered->foreignKeys);
        self::assertSame(['age', 'email'], array_map(static fn (CheckConstraint $c): ?string => $c->column, $altered->checkConstraints));
    }

    public function testSameTargetComparesWithDefaultSchema(): void
    {
        self::assertTrue(CatalogReducer::sameTarget(new QualifiedName(null, 'users'), new QualifiedName('main', 'USERS'), 'main', true));
        self::assertFalse(CatalogReducer::sameTarget(new QualifiedName('a', 'users'), new QualifiedName('b', 'users'), 'main', true));
    }

    public function testApplyAlterAppliesRedefinitionsDefaultsPrimaryKeyAndPositions(): void
    {
        $items = new TableDeclaration(
            new QualifiedName(null, 'items'),
            RelationKind::BaseTable,
            [
                new ColumnDeclaration('id', TypeHint::fromDeclaredType('INT'), Nullability::NonNull, false, false, true),
                new ColumnDeclaration('value', TypeHint::fromDeclaredType('INT')),
                new ColumnDeclaration('label', TypeHint::fromDeclaredType('VARCHAR(80)')),
            ],
            primaryKey: ['id'],
        );
        $alter = new SchemaEffect(
            new Span(0, 10),
            SchemaEffectKind::AlterTable,
            $items->name,
            addedColumns: [new ColumnDeclaration('a', TypeHint::fromDeclaredType('INT'))],
            redefinedColumns: ['LABEL' => new ColumnDeclaration('label', TypeHint::fromDeclaredType('VARCHAR(10)'), Nullability::NonNull)],
            defaultChanges: [new ColumnDefaultChange('Value', '3', new Span(0, 1))],
            addedPrimaryKey: ['id', 'value'],
            droppedPrimaryKey: true,
            columnPositions: ['label' => 'id', 'a' => null],
        );

        $altered = CatalogReducer::applyAlter([$items], $alter, 'main', true)[0];

        self::assertSame(['id', 'value'], $altered->primaryKey);
        self::assertSame(
            [
                ['a', 'INT', Nullability::Nullable, false, null],
                ['id', 'INT', Nullability::NonNull, true, null],
                ['label', 'VARCHAR(10)', Nullability::NonNull, false, null],
                ['value', 'INT', Nullability::NonNull, true, '3'],
            ],
            array_map(static fn (ColumnDeclaration $c): array => [$c->name, $c->type->declaredType, $c->nullability, $c->primaryKey, $c->defaultExpression], $altered->columns),
        );
    }

    public function testApplyAlterRenamesAndRedefinesAChangedColumn(): void
    {
        $items = new TableDeclaration(
            new QualifiedName(null, 'items'),
            RelationKind::BaseTable,
            [new ColumnDeclaration('id', TypeHint::unknown()), new ColumnDeclaration('label', TypeHint::unknown(), Nullability::NonNull)],
            uniqueConstraints: [new UniqueConstraint('uq', ['label'])],
        );
        $title = new ColumnDeclaration('title', TypeHint::fromDeclaredType('VARCHAR(20)'));
        $alter = new SchemaEffect(new Span(0, 10), SchemaEffectKind::AlterTable, $items->name, renamedColumns: ['label' => 'title'], redefinedColumns: ['label' => $title], columnPositions: ['title' => null]);

        $altered = CatalogReducer::applyAlter([$items], $alter, 'main', true)[0];

        self::assertSame([$title, $items->columns[0]], $altered->columns);
        self::assertSame(['title'], $altered->uniqueConstraints[0]->columns);
    }

    public function testApplyAlterDropsNamedConstraintsAndTheKeyColumnsOfDroppedColumns(): void
    {
        $items = new TableDeclaration(
            new QualifiedName(null, 'items'),
            RelationKind::BaseTable,
            [new ColumnDeclaration('id', TypeHint::unknown()), new ColumnDeclaration('a', TypeHint::unknown()), new ColumnDeclaration('b', TypeHint::unknown())],
            primaryKey: ['id', 'a'],
            uniqueConstraints: [new UniqueConstraint('uq', ['b']), new UniqueConstraint('ua', ['a']), new UniqueConstraint('uab', ['a', 'b'])],
            foreignKeys: [new ForeignKeyConstraint('fk1', ['b'], new QualifiedName(null, 'items'), ['id']), new ForeignKeyConstraint('fk2', ['id'], new QualifiedName(null, 'items'), ['id'])],
            checkConstraints: [new CheckConstraint('ck', 'b > 0', new Span(0, 5)), new CheckConstraint('ck2', 'id > 0', new Span(0, 6))],
        );
        $alter = new SchemaEffect(new Span(0, 10), SchemaEffectKind::AlterTable, $items->name, droppedColumns: ['a'], droppedConstraints: ['FK1', 'uq', 'ck']);

        $altered = CatalogReducer::applyAlter([$items], $alter, 'main', true)[0];

        self::assertSame(['id'], $altered->primaryKey);
        self::assertSame([['uab', ['b']]], array_map(static fn (UniqueConstraint $u): array => [$u->name, $u->columns], $altered->uniqueConstraints));
        self::assertSame(['fk2'], array_map(static fn (ForeignKeyConstraint $f): ?string => $f->name, $altered->foreignKeys));
        self::assertSame(['ck2'], array_map(static fn (CheckConstraint $c): ?string => $c->name, $altered->checkConstraints));
    }

    public function testPlaceColumnsMovesColumnsFirstOrAfterAnotherInTurn(): void
    {
        $columns = array_map(static fn (string $name): ColumnDeclaration => new ColumnDeclaration($name, TypeHint::unknown()), ['id', 'title', 'value', 'z', 'y']);

        $placed = CatalogReducer::placeColumns($columns, ['TITLE' => null, 'z' => null, 'y' => 'Z', 'nosuch' => null, 'value' => 'nosuch'], true);

        self::assertSame(['z', 'y', 'title', 'id', 'value'], array_map(static fn (ColumnDeclaration $c): string => $c->name, $placed));
    }

    public function testColumnIndexFindsTheNamedColumn(): void
    {
        $columns = [new ColumnDeclaration('id', TypeHint::unknown()), new ColumnDeclaration('123', TypeHint::unknown())];

        self::assertSame(1, CatalogReducer::columnIndex($columns, '123', true));
        self::assertSame(0, CatalogReducer::columnIndex($columns, 'ID', true));
        self::assertNull(CatalogReducer::columnIndex($columns, 'ID', false));
    }

    public function testRedefinedColumnAnswersTheNewDeclarationOfTheColumn(): void
    {
        $title = new ColumnDeclaration('title', TypeHint::unknown());
        $numeric = new ColumnDeclaration('7', TypeHint::unknown());

        self::assertSame($title, CatalogReducer::redefinedColumn('LABEL', ['label' => $title], true));
        self::assertSame($numeric, CatalogReducer::redefinedColumn('7', ['7' => $numeric], true));
        self::assertNull(CatalogReducer::redefinedColumn('value', ['label' => $title], true));
    }
}
