<?php

declare(strict_types=1);

namespace Tests\Unit\Schema;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\QualifiedName;
use SqlSemantics\RelationKind;
use SqlSemantics\Schema\CatalogReducer;
use SqlSemantics\Schema\CheckConstraint;
use SqlSemantics\Schema\ConstraintAlteration;
use SqlSemantics\Schema\ForeignKeyConstraint;
use SqlSemantics\Schema\SchemaEffect;
use SqlSemantics\Schema\SchemaEffectKind;
use SqlSemantics\Schema\TableDeclaration;
use SqlSemantics\Schema\UniqueConstraint;
use SqlSemantics\Span;

#[CoversClass(ConstraintAlteration::class)]
#[UsesClass(CatalogReducer::class)]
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

    public function testRenamedColumnsRenamesEachColumnOfAList(): void
    {
        self::assertSame(['uid', 'name'], ConstraintAlteration::renamedColumns(['ID', 'name'], ['id' => 'uid'], true));
    }
}
