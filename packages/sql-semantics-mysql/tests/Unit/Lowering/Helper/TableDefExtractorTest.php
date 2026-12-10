<?php

declare(strict_types=1);

namespace Tests\Unit\Lowering\Helper;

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
use SqlSemantics\Platform\MySql\Lowering\DdlBinder;
use SqlSemantics\Platform\MySql\Lowering\Helper\TableDefExtractor;
use SqlSemantics\Platform\MySql\Platform;

#[CoversClass(TableDefExtractor::class)]
final class TableDefExtractorTest extends TestCase
{
    public function testExtractColumnsReadsTypesNullabilityDefaultsGeneratedAndPk(): void
    {
        $platform = Platform::shared();
        $create = DdlBinder::findDescendant(
            $platform->parser(new LanguageProfile(GrammarRelease::MySql8044))->parse("CREATE TABLE items (id INT NOT NULL, label VARCHAR(100) DEFAULT 'x', full_label VARCHAR(120) GENERATED ALWAYS AS (label) VIRTUAL, PRIMARY KEY (id))"),
            ['create_table_stmt'],
        );
        self::assertNotNull($create);

        $cols = TableDefExtractor::extractColumns($create);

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

        $single = TableDefExtractor::extractOneColumn($elem);

        self::assertNotNull($single);
        self::assertSame(TypeCategory::Integer, $single->type->category);
    }

    public function testFromRowShapeBuildsViewDeclarationWithAliases(): void
    {
        $viewDecl = TableDefExtractor::fromRowShape(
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

        self::assertNotNull(TableDefExtractor::findElementList($create));
    }

    public function testExtractKeyColumnsReadsPrimaryKeyColumnList(): void
    {
        $platform = Platform::shared();
        $constraint = DdlBinder::findDescendant(
            $platform->parser(new LanguageProfile(GrammarRelease::MySql8044))->parse('CREATE TABLE items (id INT, sub INT, PRIMARY KEY (id, sub))'),
            ['table_constraint_def'],
        );
        self::assertNotNull($constraint);

        self::assertSame(['id', 'sub'], TableDefExtractor::extractKeyColumns($constraint));
    }

    public function testApplyPrimaryKeysMarksMatchingColumns(): void
    {
        $cols = [new ColumnDeclaration('id', TypeHint::fromDeclaredType('INT'), Nullability::Nullable)];
        $updated = TableDefExtractor::applyPrimaryKeys($cols, ['id']);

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

        self::assertTrue(TableDefExtractor::hasPrimaryKey($node));
    }

    public function testHasNotNullDetectsNotNullConstraint(): void
    {
        $platform = Platform::shared();
        $node = DdlBinder::findDescendant(
            $platform->parser(new LanguageProfile(GrammarRelease::MySql8044))->parse('CREATE TABLE items (id INT NOT NULL)'),
            ['field_def'],
        );
        self::assertNotNull($node);

        self::assertTrue(TableDefExtractor::hasNotNull($node));
    }
}
