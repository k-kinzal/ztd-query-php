<?php

declare(strict_types=1);

namespace Tests\Unit\Lowering\Binder;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Binding\ColumnResolutionKind;
use SqlSemantics\Binding\RowShape;
use SqlSemantics\Nullability;
use SqlSemantics\Platform\MySql\Contract\GrammarRelease;
use SqlSemantics\Platform\MySql\Contract\LanguageProfile;
use SqlSemantics\Platform\MySql\Contract\LexicalSettings;
use SqlSemantics\Platform\MySql\Lowering\Binder\DdlBinder;
use SqlSemantics\Platform\MySql\Lowering\Binder\Scope;
use SqlSemantics\Platform\MySql\Lowering\Binder\VisibleRelation;
use SqlSemantics\Platform\MySql\Lowering\NameCodec;
use SqlSemantics\Platform\MySql\Lowering\TypeMapper;
use SqlSemantics\Platform\MySql\Platform;
use SqlSemantics\QualifiedName;
use SqlSemantics\RelationKind;
use SqlSemantics\Schema\ColumnDeclaration;
use SqlSemantics\Schema\TableDeclaration;
use SqlSemantics\TypeCategory;
use SqlSemantics\TypeHint;

#[CoversClass(VisibleRelation::class)]
#[UsesClass(Scope::class)]
#[UsesClass(LanguageProfile::class)]
#[UsesClass(LexicalSettings::class)]
#[UsesClass(DdlBinder::class)]
#[UsesClass(NameCodec::class)]
#[UsesClass(TypeMapper::class)]
#[UsesClass(Platform::class)]
final class VisibleRelationTest extends TestCase
{
    public function testAsNullableMarksRelationNullable(): void
    {
        $decl = new TableDeclaration(new QualifiedName('(current)', 'users'), RelationKind::BaseTable, []);
        $rel = new VisibleRelation('u', VisibleRelation::shapeOf($decl), null, false, $decl);

        self::assertTrue($rel->asNullable()->nullable);
    }

    public function testHidingUnqualifiedRecordsHiddenColumns(): void
    {
        $decl = new TableDeclaration(new QualifiedName('(current)', 'users'), RelationKind::BaseTable, []);
        $rel = (new VisibleRelation('u', VisibleRelation::shapeOf($decl), null, false, $decl))->hidingUnqualified(['id' => true]);

        self::assertArrayHasKey('id', $rel->hiddenUnqualified);
    }

    public function testShapeOfBuildsRowShapeFromTableDeclaration(): void
    {
        $decl = new TableDeclaration(
            new QualifiedName('(current)', 'users'),
            RelationKind::BaseTable,
            [new ColumnDeclaration('id', TypeHint::fromDeclaredType('INT'), Nullability::NonNull, false, false, true)],
        );

        $shape = VisibleRelation::shapeOf($decl);
        self::assertCount(1, $shape->fields);
        self::assertSame('id', $shape->fields[0]->name);
    }

    public function testResolutionKindForDistinguishesDeclaredAndDerived(): void
    {
        $decl = new TableDeclaration(
            new QualifiedName('(current)', 'users'),
            RelationKind::BaseTable,
            [new ColumnDeclaration('id', TypeHint::fromDeclaredType('INT'), Nullability::NonNull, false, false, true)],
        );
        $declared = new VisibleRelation('u', VisibleRelation::shapeOf($decl), null, false, $decl);
        $derived = new VisibleRelation('d', VisibleRelation::shapeOf($decl));

        self::assertSame(ColumnResolutionKind::Declared, $declared->resolutionKindFor('id'));
        self::assertSame(ColumnResolutionKind::Derived, $derived->resolutionKindFor('id'));
    }

    public function testRowAliasNamesTheInsertedColumnsAfterTheirColumnAliases(): void
    {
        $decl = new TableDeclaration(
            new QualifiedName('(current)', 'items'),
            RelationKind::BaseTable,
            [
                new ColumnDeclaration('id', TypeHint::fromDeclaredType('INT'), Nullability::NonNull, false, false, true),
                new ColumnDeclaration('value', TypeHint::fromDeclaredType('INT')),
                new ColumnDeclaration('label', TypeHint::fromDeclaredType('TEXT')),
            ],
        );
        $target = new VisibleRelation('items', VisibleRelation::shapeOf($decl), null, false, $decl);

        $listed = VisibleRelation::rowAlias('new', ['a', 'b'], ['label', 'id'], $target);
        $all = VisibleRelation::rowAlias('new', [], [], $target);

        self::assertTrue($listed->rowAlias);
        self::assertSame('new', $listed->alias);
        self::assertSame($decl, $listed->tableDecl);
        self::assertSame(
            [['a', 'label'], ['b', 'id']],
            array_map(static fn ($field): array => [$field->name, $field->sourceColumn?->name], $listed->shape->fields),
        );
        self::assertSame(['id', 'value', 'label'], array_map(static fn ($field): ?string => $field->name, $all->shape->fields));
        self::assertSame(ColumnResolutionKind::Declared, $all->resolutionKindFor('id'));
    }

    public function testRowAliasOfAnUndeclaredTargetIsOpenUnlessItsColumnsAreNamed(): void
    {
        $target = new VisibleRelation('t', new RowShape([], false));

        self::assertFalse(VisibleRelation::rowAlias('new', [], [], $target)->shape->complete);
        self::assertTrue(VisibleRelation::rowAlias('new', [], ['a'], $target)->shape->complete);
        self::assertSame(['x'], array_map(static fn ($field): ?string => $field->name, VisibleRelation::rowAlias('new', ['x'], [], $target)->shape->fields));
    }

    public function testJsonTableExposesTheColumnsOfItsColumnsClauseWithNestedPathsFlattened(): void
    {
        $sql = "SELECT * FROM JSON_TABLE('[1]', '$[*]' COLUMNS (o FOR ORDINALITY, v VARCHAR(10) PATH '$', e INT EXISTS PATH '$', NESTED PATH '$[*]' COLUMNS (w JSON PATH '$'))) AS j";
        $columns = DdlBinder::findDescendant(Platform::shared()->parser(new LanguageProfile(GrammarRelease::MySql8044))->parse($sql), ['columns_clause']);
        self::assertNotNull($columns);

        $relation = VisibleRelation::jsonTable('j', $columns);

        self::assertSame('j', $relation->alias);
        self::assertTrue($relation->shape->complete);
        self::assertSame(['o', 'v', 'e', 'w'], array_map(static fn ($field) => $field->name, $relation->shape->fields));
        self::assertSame(
            [[TypeCategory::Integer, 'BIGINT'], [TypeCategory::Text, 'VARCHAR(10)'], [TypeCategory::Integer, 'INT'], [TypeCategory::Json, 'JSON']],
            array_map(static fn ($field) => [$field->type->category, $field->type->declaredType], $relation->shape->fields),
        );
        self::assertSame([Nullability::Unknown], array_values(array_unique(array_map(static fn ($field) => $field->nullability, $relation->shape->fields), SORT_REGULAR)));
        self::assertSame(ColumnResolutionKind::Derived, $relation->resolutionKindFor('v'));
    }
}
