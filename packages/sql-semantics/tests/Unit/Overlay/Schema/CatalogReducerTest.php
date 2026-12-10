<?php

declare(strict_types=1);

namespace Tests\Unit\Overlay\Schema;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Overlay\Binding\TableResolutionKind;
use SqlSemantics\Overlay\Nullability;
use SqlSemantics\Overlay\QualifiedName;
use SqlSemantics\Overlay\RelationKind;
use SqlSemantics\Overlay\Schema\CatalogReducer;
use SqlSemantics\Overlay\Schema\ColumnDeclaration;
use SqlSemantics\Overlay\Schema\SchemaEffect;
use SqlSemantics\Overlay\Schema\SchemaEffectKind;
use SqlSemantics\Overlay\Schema\TableDeclaration;
use SqlSemantics\Overlay\Span;
use SqlSemantics\Overlay\TypeHint;

#[CoversClass(CatalogReducer::class)]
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

    public function testSameTargetComparesWithDefaultSchema(): void
    {
        self::assertTrue(CatalogReducer::sameTarget(new QualifiedName(null, 'users'), new QualifiedName('main', 'USERS'), 'main', true));
        self::assertFalse(CatalogReducer::sameTarget(new QualifiedName('a', 'users'), new QualifiedName('b', 'users'), 'main', true));
    }
}
