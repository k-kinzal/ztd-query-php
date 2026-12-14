<?php

declare(strict_types=1);

namespace Tests\Unit\Schema;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Nullability;
use SqlSemantics\QualifiedName;
use SqlSemantics\RelationKind;
use SqlSemantics\Schema\CatalogReducer;
use SqlSemantics\Schema\CheckConstraint;
use SqlSemantics\Schema\ColumnDeclaration;
use SqlSemantics\Schema\ConstraintAlteration;
use SqlSemantics\Schema\ForeignKeyConstraint;
use SqlSemantics\Schema\SchemaEffect;
use SqlSemantics\Schema\SchemaEffectKind;
use SqlSemantics\Schema\TableDeclaration;
use SqlSemantics\Schema\UniqueConstraint;
use SqlSemantics\Span;
use SqlSemantics\TypeHint;

#[CoversClass(ConstraintAlteration::class)]
#[UsesClass(CatalogReducer::class)]
#[UsesClass(QualifiedName::class)]
#[UsesClass(CheckConstraint::class)]
#[UsesClass(ColumnDeclaration::class)]
#[UsesClass(ForeignKeyConstraint::class)]
#[UsesClass(SchemaEffect::class)]
#[UsesClass(TableDeclaration::class)]
#[UsesClass(Span::class)]
#[UsesClass(TypeHint::class)]
#[UsesClass(UniqueConstraint::class)]
#[Small]
final class ConstraintAlterationTest extends TestCase
{
    public function testReferencesAlteredFollowsTheRenamedTableAndColumns(): void
    {
        $orders = new TableDeclaration(new QualifiedName(null, 'orders'), RelationKind::BaseTable, [], foreignKeys: [
            new ForeignKeyConstraint(null, ['user_id'], new QualifiedName(null, 'users'), ['id']),
            new ForeignKeyConstraint(null, ['item_id'], new QualifiedName(null, 'items'), ['id']),
        ]);
        $alter = new SchemaEffect(new Span(0, 10), SchemaEffectKind::AlterTable, new QualifiedName('main', 'USERS'), renamedTo: new QualifiedName('main', 'accounts'), renamedColumns: ['ID' => 'uid']);
        $foreignKeys = ConstraintAlteration::referencesAltered($orders, $alter, 'main', true);

        self::assertSame(['accounts', 'items'], array_map(static fn (ForeignKeyConstraint $f): string => $f->referencedTable->name, $foreignKeys));
        self::assertSame([['uid'], ['id']], array_map(static fn (ForeignKeyConstraint $f): array => $f->referencedColumns, $foreignKeys));
    }

    public function testWithForeignKeysKeepsTheTableWhenTheyAreTheSame(): void
    {
        $reference = new ForeignKeyConstraint(null, ['user_id'], new QualifiedName(null, 'users'));
        $orders = new TableDeclaration(new QualifiedName(null, 'orders'), RelationKind::BaseTable, [], foreignKeys: [$reference]);

        self::assertSame($orders, ConstraintAlteration::withForeignKeys($orders, [$reference]));
        self::assertSame([], ConstraintAlteration::withForeignKeys($orders, [])->foreignKeys);
    }

    public function testAlterUniqueConstraintsRenamesTheirColumns(): void
    {
        $altered = ConstraintAlteration::alterUniqueConstraints([new UniqueConstraint('u', ['a', 'b'])], ['B' => 'c'], true);

        self::assertSame(['a', 'c'], $altered[0]->columns);
        self::assertSame('u', $altered[0]->name);
    }

    public function testAlterForeignKeysRenamesTheReferencingColumns(): void
    {
        $altered = ConstraintAlteration::alterForeignKeys([new ForeignKeyConstraint(null, ['a'], new QualifiedName(null, 'a'), ['a'])], ['a' => 'b'], true);

        self::assertSame(['b'], $altered[0]->columns);
        self::assertSame(['a'], $altered[0]->referencedColumns);
    }

    public function testAlterCheckConstraintsDropsTheChecksOfDroppedColumns(): void
    {
        $checks = [
            new CheckConstraint(null, 'a > 0', new Span(0, 5), null, 'a'),
            new CheckConstraint(null, 'b > 0', new Span(0, 5), null, 'b'),
            new CheckConstraint(null, 'a > b', new Span(0, 5)),
        ];
        $alter = new SchemaEffect(new Span(0, 10), SchemaEffectKind::AlterTable, new QualifiedName(null, 't'), droppedColumns: ['A'], renamedColumns: ['b' => 'c']);

        self::assertSame(['c', null], array_map(static fn (CheckConstraint $c): ?string => $c->column, ConstraintAlteration::alterCheckConstraints($checks, $alter, true)));
    }

    public function testAlterCheckConstraintsKeepsWhetherACheckIsEnforced(): void
    {
        $checks = [new CheckConstraint('c1', 'b > 0', new Span(0, 5), null, 'b', false)];
        $alter = new SchemaEffect(new Span(0, 10), SchemaEffectKind::AlterTable, new QualifiedName(null, 't'), renamedColumns: ['b' => 'c']);

        self::assertFalse(ConstraintAlteration::alterCheckConstraints($checks, $alter, true)[0]->enforced);
    }

    public function testRenamedColumnsRenamesEachColumnOfAList(): void
    {
        self::assertSame(['uid', 'name'], ConstraintAlteration::renamedColumns(['ID', 'name'], ['id' => 'uid'], true));
    }

    public function testAlterPrimaryKeyDropsRenamesAndReplacesTheKey(): void
    {
        $renamed = new SchemaEffect(new Span(0, 10), SchemaEffectKind::AlterTable, new QualifiedName(null, 't'), droppedColumns: ['b'], renamedColumns: ['a' => 'c']);
        $replaced = new SchemaEffect(new Span(0, 10), SchemaEffectKind::AlterTable, new QualifiedName(null, 't'), addedPrimaryKey: ['x', 'y'], droppedPrimaryKey: true);
        $dropped = new SchemaEffect(new Span(0, 10), SchemaEffectKind::AlterTable, new QualifiedName(null, 't'), droppedPrimaryKey: true);

        self::assertSame(['c'], ConstraintAlteration::alterPrimaryKey(['A', 'b'], $renamed, true));
        self::assertSame(['x', 'y'], ConstraintAlteration::alterPrimaryKey(['a'], $replaced, true));
        self::assertSame([], ConstraintAlteration::alterPrimaryKey(['a'], $dropped, true));
    }

    public function testMarkPrimaryKeyFlagsTheColumnsOfTheKeyAsNotNull(): void
    {
        $columns = [
            new ColumnDeclaration('id', TypeHint::unknown(), Nullability::NonNull, false, false, true),
            new ColumnDeclaration('value', TypeHint::unknown()),
            new ColumnDeclaration('label', TypeHint::unknown()),
        ];

        $marked = ConstraintAlteration::markPrimaryKey($columns, ['VALUE'], true);

        self::assertSame(
            [[false, Nullability::NonNull], [true, Nullability::NonNull], [false, Nullability::Nullable]],
            array_map(static fn (ColumnDeclaration $c): array => [$c->primaryKey, $c->nullability], $marked),
        );
        self::assertSame($columns[2], $marked[2]);
    }

    public function testWithoutNamedRemovesTheConstraintsOfTheGivenNames(): void
    {
        $kept = new UniqueConstraint(null, ['a']);
        $constraints = [new UniqueConstraint('uq', ['a']), $kept, new UniqueConstraint('other', ['b'])];

        self::assertSame([$kept, $constraints[2]], ConstraintAlteration::withoutNamed($constraints, ['UQ'], true));
    }

    public function testWithoutDroppedColumnsRemovesThemFromUniqueConstraints(): void
    {
        $altered = ConstraintAlteration::withoutDroppedColumns([new UniqueConstraint('a', ['a']), new UniqueConstraint('ab', ['a', 'b'])], ['A'], true);

        self::assertSame([['ab', ['b']]], array_map(static fn (UniqueConstraint $u): array => [$u->name, $u->columns], $altered));
    }
}
