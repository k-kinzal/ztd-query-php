<?php

declare(strict_types=1);

namespace Tests\Unit\Lowering\Binder;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Platform\Sqlite\Contract\AnalysisException;
use SqlSemantics\Platform\Sqlite\Contract\GrammarRelease;
use SqlSemantics\Platform\Sqlite\Contract\LanguageProfile;
use SqlSemantics\Platform\Sqlite\Contract\ParameterStyle;
use SqlSemantics\Platform\Sqlite\Lowering\Binder\CteBinder;
use SqlSemantics\Platform\Sqlite\Lowering\Binder\DdlBinder;
use SqlSemantics\Platform\Sqlite\Lowering\Binder\ExprBinder;
use SqlSemantics\Platform\Sqlite\Lowering\Binder\FromBinder;
use SqlSemantics\Platform\Sqlite\Lowering\Binder\SchemaTables;
use SqlSemantics\Platform\Sqlite\Lowering\Binder\Scope;
use SqlSemantics\Platform\Sqlite\Lowering\Binder\TableBodyChecker;
use SqlSemantics\Platform\Sqlite\Lowering\Binder\TableConstraintBinder;
use SqlSemantics\Platform\Sqlite\Lowering\Binder\TableDefinitionBinder;
use SqlSemantics\Platform\Sqlite\Lowering\Binder\VisibleRelation;
use SqlSemantics\Platform\Sqlite\Lowering\NameCodec;
use SqlSemantics\Platform\Sqlite\Lowering\StatementAnalysisBuilder;
use SqlSemantics\Platform\Sqlite\Lowering\TypeMapper;
use SqlSemantics\Platform\Sqlite\Platform;
use SqlSemantics\QualifiedName;
use SqlSemantics\RelationKind;
use SqlSemantics\Schema\Catalog;
use SqlSemantics\Schema\ColumnDeclaration;
use SqlSemantics\TypeHint;

#[CoversClass(TableDefinitionBinder::class)]
#[UsesClass(GrammarRelease::class)]
#[UsesClass(LanguageProfile::class)]
#[UsesClass(CteBinder::class)]
#[UsesClass(DdlBinder::class)]
#[UsesClass(ExprBinder::class)]
#[UsesClass(FromBinder::class)]
#[UsesClass(SchemaTables::class)]
#[UsesClass(Scope::class)]
#[UsesClass(TableBodyChecker::class)]
#[UsesClass(TableConstraintBinder::class)]
#[UsesClass(VisibleRelation::class)]
#[UsesClass(NameCodec::class)]
#[UsesClass(StatementAnalysisBuilder::class)]
#[UsesClass(TypeMapper::class)]
#[UsesClass(Platform::class)]
final class TableDefinitionBinderTest extends TestCase
{
    public function testBuildTableDeclarationExtractsColumnsAndRowid(): void
    {
        $platform = Platform::shared();
        $profile = $platform->profile(null, null, ParameterStyle::Native);
        $sql = 'CREATE TABLE orders (id INTEGER PRIMARY KEY, user_id INTEGER REFERENCES users(id), total REAL CHECK (total >= 0))';
        $args = $platform->parser($profile)->parse($sql)->find('create_table_args')[0] ?? null;
        self::assertNotNull($args);
        $decl = TableDefinitionBinder::buildTableDeclaration(
            new QualifiedName('main', 'orders'),
            RelationKind::BaseTable,
            $args,
            new Scope(new Catalog([], ['main'], true, false, 'main')),
            new StatementAnalysisBuilder(),
            $sql,
        );

        self::assertCount(3, $decl->columns);
        self::assertSame(['rowid', '_rowid_', 'oid'], $decl->implicitColumns);
    }

    public function testExtractColumnsExtractsDefinitions(): void
    {
        $platform = Platform::shared();
        $profile = $platform->profile(null, null, ParameterStyle::Native);
        $colList = $platform->parser($profile)->parse("CREATE TABLE t (id INTEGER PRIMARY KEY, name TEXT NOT NULL DEFAULT 'a')")->find('columnlist')[0] ?? null;
        self::assertNotNull($colList);
        $cols = TableDefinitionBinder::extractColumns($colList, []);
        self::assertCount(2, $cols);
        self::assertTrue($cols[0]->primaryKey);
        self::assertTrue($cols[1]->hasDefault);
    }

    public function testExtractSingleColumnExtractsColumn(): void
    {
        $platform = Platform::shared();
        $profile = $platform->profile(null, null, ParameterStyle::Native);
        $colList = $platform->parser($profile)->parse('CREATE TABLE t (id INTEGER PRIMARY KEY)')->find('columnlist')[0] ?? null;
        self::assertNotNull($colList);
        $colName = $colList->find('columnname')[0] ?? null;
        $cargList = $colList->find('carglist')[0] ?? null;
        self::assertNotNull($colName);
        self::assertSame('id', TableDefinitionBinder::extractSingleColumn($colName, $cargList, [])->name);
    }

    public function testExtractTablePrimaryKeysFindsCompositeKeys(): void
    {
        $platform = Platform::shared();
        $profile = $platform->profile(null, null, ParameterStyle::Native);
        $cons = $platform->parser($profile)->parse('CREATE TABLE t (a INT, b INT, PRIMARY KEY (a, b))')->find('conslist_opt')[0] ?? null;
        self::assertSame(['a', 'b'], TableDefinitionBinder::extractTablePrimaryKeys($cons));
    }

    public function testHasWithoutRowidDetectsTableOption(): void
    {
        $platform = Platform::shared();
        $profile = $platform->profile(null, null, ParameterStyle::Native);
        $with = $platform->parser($profile)->parse('CREATE TABLE t (id INT PRIMARY KEY) WITHOUT ROWID')->find('table_option_set')[0] ?? null;
        $without = $platform->parser($profile)->parse('CREATE TABLE t (id INT PRIMARY KEY)')->find('table_option_set')[0] ?? null;

        self::assertTrue(TableDefinitionBinder::hasWithoutRowid($with));
        self::assertFalse(TableDefinitionBinder::hasWithoutRowid($without));
    }

    public function testAssertKnownTableOptionsStopsAtAnOptionTheLanguageDoesNotDefine(): void
    {
        $platform = Platform::shared();
        $profile = $platform->profile(null, null, ParameterStyle::Native);
        $known = $platform->parser($profile)->parse('CREATE TABLE t (id INT PRIMARY KEY) WITHOUT ROWID, STRICT')->find('table_option_set')[0] ?? null;
        $unknown = $platform->parser($profile)->parse('CREATE TABLE t (id INT PRIMARY KEY) STRICT, bogus')->find('table_option_set')[0] ?? null;
        TableDefinitionBinder::assertKnownTableOptions($known);
        TableDefinitionBinder::assertKnownTableOptions(null);

        $this->expectException(AnalysisException::class);
        $this->expectExceptionMessage("'bogus' is not a table option");
        TableDefinitionBinder::assertKnownTableOptions($unknown);
    }

    public function testBuildImplicitColumnsOmitsRowidWhenRequestedOrShadowed(): void
    {
        self::assertSame(['rowid', '_rowid_', 'oid'], TableDefinitionBinder::buildImplicitColumns([new ColumnDeclaration('id', TypeHint::unknown())], false));
        self::assertSame([], TableDefinitionBinder::buildImplicitColumns([new ColumnDeclaration('id', TypeHint::unknown())], true));
        self::assertSame(['_rowid_', 'oid'], TableDefinitionBinder::buildImplicitColumns([new ColumnDeclaration('rowid', TypeHint::unknown())], false));
    }

    public function testBindTableExpressionsBindsCheckAndReferences(): void
    {
        $platform = Platform::shared();
        $profile = $platform->profile(null, null, ParameterStyle::Native);
        $sql = 'CREATE TABLE child (id INT CHECK (id > 0), pid INT REFERENCES parent(id))';
        $args = $platform->parser($profile)->parse($sql)->find('create_table_args')[0] ?? null;
        self::assertNotNull($args);
        $builder = new StatementAnalysisBuilder();
        TableDefinitionBinder::bindTableExpressions($args, new Scope(new Catalog([], ['main'], true, false, 'main')), $builder, $sql);

        self::assertCount(1, $builder->build()->tableReferences);
    }

    public function testCollectColumnNodesReturnsColumnPairsInOrder(): void
    {
        $platform = Platform::shared();
        $profile = $platform->profile(null, null, ParameterStyle::Native);
        $colList = $platform->parser($profile)->parse('CREATE TABLE t (a INT, b TEXT NOT NULL)')->find('columnlist')[0] ?? null;
        self::assertNotNull($colList);

        self::assertCount(2, TableDefinitionBinder::collectColumnNodes($colList));
    }

    public function testCollectInlineConstraintsExtractsAllInlineConstraints(): void
    {
        $platform = Platform::shared();
        $profile = $platform->profile(null, null, ParameterStyle::Native);
        $sql = 'CREATE TABLE t (a INT UNIQUE CHECK (a > 0), pid INT REFERENCES p(id))';
        $colList = $platform->parser($profile)->parse($sql)->find('columnlist')[0] ?? null;
        $inline = TableDefinitionBinder::collectInlineConstraints($colList, $sql);

        self::assertCount(1, $inline['unique']);
        self::assertCount(1, $inline['foreignKeys']);
        self::assertCount(1, $inline['checks']);
    }

    public function testColumnPrimaryKeysFiltersPrimaryKeyColumns(): void
    {
        $cols = [
            new ColumnDeclaration('id', TypeHint::unknown(), primaryKey: true),
            new ColumnDeclaration('name', TypeHint::unknown(), primaryKey: false),
        ];

        self::assertSame(['id'], TableDefinitionBinder::columnPrimaryKeys($cols));
    }

    public function testScanColumnConstraintsExtractsDefaultAndAutoIncrement(): void
    {
        $platform = Platform::shared();
        $profile = $platform->profile(null, null, ParameterStyle::Native);
        $sql = 'CREATE TABLE t (id INTEGER PRIMARY KEY AUTOINCREMENT)';
        $cargList = $platform->parser($profile)->parse($sql)->find('carglist')[0] ?? null;
        $flags = TableDefinitionBinder::scanColumnConstraints($cargList, $sql);

        self::assertTrue($flags['primaryKey']);
        self::assertTrue($flags['autoIncrement']);
    }
}
