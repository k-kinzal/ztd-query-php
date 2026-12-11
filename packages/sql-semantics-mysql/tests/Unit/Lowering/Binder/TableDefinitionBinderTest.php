<?php

declare(strict_types=1);

namespace Tests\Unit\Lowering\Binder;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Overlay\Binding\Field;
use SqlSemantics\Overlay\Binding\RowShape;
use SqlSemantics\Overlay\Nullability;
use SqlSemantics\Overlay\QualifiedName;
use SqlSemantics\Overlay\RelationKind;
use SqlSemantics\Overlay\Schema\ColumnDeclaration;
use SqlSemantics\Overlay\Span;
use SqlSemantics\Overlay\TypeCategory;
use SqlSemantics\Overlay\TypeHint;
use SqlSemantics\Platform\MySql\Contract\GrammarRelease;
use SqlSemantics\Platform\MySql\Contract\LanguageProfile;
use SqlSemantics\Platform\MySql\Lowering\Binder\DdlBinder;
use SqlSemantics\Platform\MySql\Lowering\Binder\TableDefinitionBinder;
use SqlSemantics\Platform\MySql\Platform;

#[CoversClass(TableDefinitionBinder::class)]
final class TableDefinitionBinderTest extends TestCase
{
    public function testExtractColumnsReadsTypesNullabilityDefaultsGeneratedAndPk(): void
    {
        $platform = Platform::shared();
        $create = DdlBinder::findDescendant(
            $platform->parser(new LanguageProfile(GrammarRelease::MySql8044))->parse("CREATE TABLE items (id INT NOT NULL, label VARCHAR(100) DEFAULT 'x', full_label VARCHAR(120) GENERATED ALWAYS AS (label) VIRTUAL, PRIMARY KEY (id))"),
            ['create_table_stmt'],
        );
        self::assertNotNull($create);

        $cols = TableDefinitionBinder::extractColumns($create);

        self::assertCount(3, $cols);
        self::assertTrue($cols[0]->primaryKey);
        self::assertSame(Nullability::NonNull, $cols[0]->nullability);
        self::assertTrue($cols[1]->hasDefault);
        self::assertTrue($cols[2]->generated);
    }

    public function testExtractOneColumnReadsColumnType(): void
    {
        $platform = Platform::shared();
        $elem = DdlBinder::findDescendant(
            $platform->parser(new LanguageProfile(GrammarRelease::MySql8044))->parse('CREATE TABLE items (id INT NOT NULL)'),
            ['column_def'],
        );
        self::assertNotNull($elem);

        $single = TableDefinitionBinder::extractOneColumn($elem);

        self::assertNotNull($single);
        self::assertSame(TypeCategory::Integer, $single->type->category);
    }

    public function testFromRowShapeBuildsViewDeclarationWithAliases(): void
    {
        $viewDecl = TableDefinitionBinder::fromRowShape(
            new QualifiedName('(current)', 'v'),
            RelationKind::View,
            new RowShape([new Field('a', new Span(0, 1), TypeHint::fromDeclaredType('INT'), Nullability::Unknown)], true),
            ['renamed'],
            new Span(0, 10),
        );

        self::assertSame('renamed', $viewDecl->columns[0]->name);
    }

    public function testFindElementListLocatesTableElementList(): void
    {
        $platform = Platform::shared();
        $create = DdlBinder::findDescendant(
            $platform->parser(new LanguageProfile(GrammarRelease::MySql8044))->parse('CREATE TABLE items (id INT)'),
            ['create_table_stmt'],
        );
        self::assertNotNull($create);

        self::assertNotNull(TableDefinitionBinder::findElementList($create));
    }

    public function testExtractKeyColumnsReadsPrimaryKeyColumnList(): void
    {
        $platform = Platform::shared();
        $constraint = DdlBinder::findDescendant(
            $platform->parser(new LanguageProfile(GrammarRelease::MySql8044))->parse('CREATE TABLE items (id INT, sub INT, PRIMARY KEY (id, sub))'),
            ['table_constraint_def'],
        );
        self::assertNotNull($constraint);

        self::assertSame(['id', 'sub'], TableDefinitionBinder::extractKeyColumns($constraint));
    }

    public function testApplyPrimaryKeysMarksMatchingColumns(): void
    {
        $cols = [new ColumnDeclaration('id', TypeHint::fromDeclaredType('INT'), Nullability::Nullable)];
        $updated = TableDefinitionBinder::applyPrimaryKeys($cols, ['id']);

        self::assertTrue($updated[0]->primaryKey);
        self::assertSame(Nullability::NonNull, $updated[0]->nullability);
    }

    public function testHasPrimaryKeyDetectsInlinePrimaryKey(): void
    {
        $platform = Platform::shared();
        $node = DdlBinder::findDescendant(
            $platform->parser(new LanguageProfile(GrammarRelease::MySql8044))->parse('CREATE TABLE items (id INT PRIMARY KEY)'),
            ['field_def'],
        );
        self::assertNotNull($node);

        self::assertTrue(TableDefinitionBinder::hasPrimaryKey($node));
    }

    public function testHasNotNullDetectsNotNullConstraint(): void
    {
        $platform = Platform::shared();
        $node = DdlBinder::findDescendant(
            $platform->parser(new LanguageProfile(GrammarRelease::MySql8044))->parse('CREATE TABLE items (id INT NOT NULL)'),
            ['field_def'],
        );
        self::assertNotNull($node);

        self::assertTrue(TableDefinitionBinder::hasNotNull($node));
    }
}
