<?php

declare(strict_types=1);

namespace Tests\Unit\Lowering\Binder;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Binding\Field;
use SqlSemantics\Binding\RowShape;
use SqlSemantics\Nullability;
use SqlSemantics\Platform\MySql\Contract\GrammarRelease;
use SqlSemantics\Platform\MySql\Contract\LanguageProfile;
use SqlSemantics\Platform\MySql\Contract\LexicalSettings;
use SqlSemantics\Platform\MySql\Lowering\Binder\Ddl\ColumnAttributes;
use SqlSemantics\Platform\MySql\Lowering\Binder\DdlBinder;
use SqlSemantics\Platform\MySql\Lowering\Binder\TableConstraintBinder;
use SqlSemantics\Platform\MySql\Lowering\Binder\TableDefinitionBinder;
use SqlSemantics\Platform\MySql\Lowering\NameCodec;
use SqlSemantics\Platform\MySql\Lowering\TypeMapper;
use SqlSemantics\Platform\MySql\Platform;
use SqlSemantics\QualifiedName;
use SqlSemantics\RelationKind;
use SqlSemantics\Schema\ColumnDeclaration;
use SqlSemantics\Schema\GeneratedStorage;
use SqlSemantics\Span;
use SqlSemantics\TypeCategory;
use SqlSemantics\TypeHint;

#[CoversClass(TableDefinitionBinder::class)]
#[UsesClass(LanguageProfile::class)]
#[UsesClass(LexicalSettings::class)]
#[UsesClass(DdlBinder::class)]
#[UsesClass(ColumnAttributes::class)]
#[UsesClass(TableConstraintBinder::class)]
#[UsesClass(NameCodec::class)]
#[UsesClass(TypeMapper::class)]
#[UsesClass(Platform::class)]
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

    public function testExtractColumnsReadsGeneratedColumnsKeysAndNullabilityFromTheirAttributes(): void
    {
        $create = DdlBinder::findDescendant(
            Platform::shared()->parser(new LanguageProfile(GrammarRelease::MySql8044))->parse('CREATE TABLE t (a INT, b INT AS (a * 2), c INT AS (a + 1) STORED, d INT AUTO_INCREMENT KEY, e INT CHECK (e IS NOT NULL))'),
            ['create_table_stmt'],
        );
        self::assertNotNull($create);

        $cols = TableDefinitionBinder::extractColumns($create);
        $decl = TableDefinitionBinder::buildTableDeclaration($create, new QualifiedName('(current)', 't'), RelationKind::BaseTable, new Span(0, 100));

        self::assertTrue($cols[1]->generated);
        self::assertSame('a * 2', $cols[1]->generatedExpression);
        self::assertSame(GeneratedStorage::Virtual, $cols[1]->generatedStorage);
        self::assertSame(GeneratedStorage::Stored, $cols[2]->generatedStorage);
        self::assertTrue($cols[3]->primaryKey);
        self::assertSame(Nullability::NonNull, $cols[3]->nullability);
        self::assertSame(['d'], $decl->primaryKey);
        self::assertSame(Nullability::Nullable, $cols[4]->nullability);
    }

    public function testBuildTableDeclarationIncludesConstraintsAndColumns(): void
    {
        $platform = Platform::shared();
        $create = DdlBinder::findDescendant(
            $platform->parser(new LanguageProfile(GrammarRelease::MySql8044))->parse('CREATE TABLE orders (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, user_id INT NOT NULL, code VARCHAR(20) UNIQUE, CONSTRAINT fk_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE, CONSTRAINT chk_code CHECK (code <> \'\'))'),
            ['create_table_stmt'],
        );
        self::assertNotNull($create);

        $decl = TableDefinitionBinder::buildTableDeclaration($create, new QualifiedName('(current)', 'orders'), RelationKind::BaseTable, new Span(0, 100));

        self::assertSame(['id'], $decl->primaryKey);
        self::assertTrue($decl->columns[0]->autoIncrement);
        self::assertTrue($decl->columns[0]->type->unsigned);
        self::assertCount(1, $decl->uniqueConstraints);
        self::assertCount(1, $decl->foreignKeys);
        self::assertCount(1, $decl->checkConstraints);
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
