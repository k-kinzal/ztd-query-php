<?php

declare(strict_types=1);

namespace Tests\Unit\Schema;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Binding\TableResolutionKind;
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

#[CoversClass(CatalogReducer::class)]
#[UsesClass(ConstraintAlteration::class)]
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
}
