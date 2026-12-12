<?php

declare(strict_types=1);

namespace Tests\Unit\Lowering\Binder;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Binding\TableResolutionKind;
use SqlSemantics\Platform\MySql\Contract\GrammarRelease;
use SqlSemantics\Platform\MySql\Contract\LanguageProfile;
use SqlSemantics\Platform\MySql\Lowering\Binder\DdlBinder;
use SqlSemantics\Platform\MySql\Lowering\Binder\Scope;
use SqlSemantics\Platform\MySql\Lowering\Binder\SelectBinder;
use SqlSemantics\Platform\MySql\Lowering\StatementAnalysisBuilder;
use SqlSemantics\Platform\MySql\Platform;
use SqlSemantics\Platform\MySql\Semantics;
use SqlSemantics\QualifiedName;
use SqlSemantics\Schema\SchemaEffectKind;
use SqlSemantics\Span;

#[CoversClass(DdlBinder::class)]
final class DdlBinderTest extends TestCase
{
    public function testBindCreateDispatchesCreateTable(): void
    {
        $platform = Platform::shared();
        $profile = new LanguageProfile(GrammarRelease::MySql8044);
        $tree = $platform->parser($profile)->parse('CREATE TABLE products (id INT PRIMARY KEY, price DECIMAL(10, 2))');
        $stmt = DdlBinder::findDescendant($tree, ['create_table_stmt']);
        self::assertNotNull($stmt);

        $builder = new StatementAnalysisBuilder();
        (new DdlBinder($builder, new SelectBinder($builder)))->bindCreate($stmt, new Scope($platform->context($profile, null, [], true)->catalog));

        self::assertCount(1, $builder->build()->declarations);
    }

    public function testBindCreateTableExtractsDeclaration(): void
    {
        $platform = Platform::shared();
        $profile = new LanguageProfile(GrammarRelease::MySql8044);
        $tree = $platform->parser($profile)->parse('CREATE TABLE items (id INT PRIMARY KEY, label VARCHAR(32) NOT NULL)');
        $stmt = DdlBinder::findDescendant($tree, ['create_table_stmt']);
        self::assertNotNull($stmt);

        $builder = new StatementAnalysisBuilder();
        (new DdlBinder($builder, new SelectBinder($builder)))->bindCreateTable($stmt, new Scope($platform->context($profile, null, [], true)->catalog));
        $analysis = $builder->build();

        self::assertSame(SchemaEffectKind::CreateTable, $analysis->schemaEffects[0]->kind);
        self::assertCount(2, $analysis->declarations[0]->columns);
    }

    public function testBindCreateViewDerivesColumnsFromQuery(): void
    {
        $platform = Platform::shared();
        $profile = new LanguageProfile(GrammarRelease::MySql8044);
        $tree = $platform->parser($profile)->parse('CREATE VIEW v (a) AS SELECT 1');
        $stmt = DdlBinder::findDescendant($tree, ['create']);
        $tail = DdlBinder::findDescendant($tree, ['view_tail']);
        self::assertNotNull($stmt);
        self::assertNotNull($tail);

        $builder = new StatementAnalysisBuilder();
        (new DdlBinder($builder, new SelectBinder($builder)))->bindCreateView($tail, $stmt, new Scope($platform->context($profile, null, [], true)->catalog));
        $analysis = $builder->build();

        self::assertSame(SchemaEffectKind::CreateView, $analysis->schemaEffects[0]->kind);
        self::assertSame('a', $analysis->declarations[0]->columns[0]->name);
    }

    public function testBindCreateIndexRecordsIndexEffect(): void
    {
        $platform = Platform::shared();
        $profile = new LanguageProfile(GrammarRelease::MySql8044);
        $parser = $platform->parser($profile);
        $seed = $platform->analyzeTree($parser->parse('CREATE TABLE items (id INT PRIMARY KEY)'), $platform->context($profile, null, [], true));
        $ctx = $platform->context($profile, null, $seed->declarations, true);

        $tree = $parser->parse('CREATE INDEX idx_id ON items (id)');
        $stmt = DdlBinder::findDescendant($tree, ['create_index_stmt']);
        self::assertNotNull($stmt);

        $builder = new StatementAnalysisBuilder();
        (new DdlBinder($builder, new SelectBinder($builder)))->bindCreateIndex($stmt, new Scope($ctx->catalog));

        self::assertSame(SchemaEffectKind::CreateIndex, $builder->build()->schemaEffects[0]->kind);
    }

    public function testBindAlterTableCollectsAddAndDropColumns(): void
    {
        $platform = Platform::shared();
        $profile = new LanguageProfile(GrammarRelease::MySql8044);
        $parser = $platform->parser($profile);
        $seed = $platform->analyzeTree($parser->parse('CREATE TABLE orders (id INT PRIMARY KEY, total INT)'), $platform->context($profile, null, [], true));
        $ctx = $platform->context($profile, null, $seed->declarations, true);

        $tree = $parser->parse('ALTER TABLE orders ADD COLUMN note VARCHAR(50), DROP COLUMN total');
        $stmt = DdlBinder::findDescendant($tree, ['alter_table_stmt']);
        self::assertNotNull($stmt);

        $builder = new StatementAnalysisBuilder();
        (new DdlBinder($builder, new SelectBinder($builder)))->bindAlterTable($stmt, new Scope($ctx->catalog));
        $effect = $builder->build()->schemaEffects[0];

        self::assertSame(SchemaEffectKind::AlterTable, $effect->kind);
        self::assertCount(1, $effect->addedColumns);
        self::assertSame(['total'], $effect->droppedColumns);
    }

    public function testCollectAlterItemHandlesDropColumn(): void
    {
        $platform = Platform::shared();
        $profile = new LanguageProfile(GrammarRelease::MySql8044);
        $tree = $platform->parser($profile)->parse('ALTER TABLE orders DROP COLUMN total');
        $item = DdlBinder::findDescendant($tree, ['alter_list_item']);
        self::assertNotNull($item);

        $added = [];
        $dropped = [];
        $renamed = [];
        $renamedTo = null;
        $builder = new StatementAnalysisBuilder();
        (new DdlBinder($builder, new SelectBinder($builder)))->collectAlterItem($item, $added, $dropped, $renamed, $renamedTo);

        self::assertSame(['total'], $dropped);
    }

    public function testBindDropRecordsDropTableEffect(): void
    {
        $platform = Platform::shared();
        $profile = new LanguageProfile(GrammarRelease::MySql8044);
        $tree = $platform->parser($profile)->parse('DROP TABLE IF EXISTS orders');
        $stmt = DdlBinder::findDescendant($tree, ['drop_table_stmt']);
        self::assertNotNull($stmt);

        $builder = new StatementAnalysisBuilder();
        (new DdlBinder($builder, new SelectBinder($builder)))->bindDrop($stmt, new Scope($platform->context($profile, null, [], true)->catalog));

        self::assertSame(SchemaEffectKind::DropTable, $builder->build()->schemaEffects[0]->kind);
    }

    public function testBindRenameOrTruncateRecordsTruncateEffect(): void
    {
        $platform = Platform::shared();
        $profile = new LanguageProfile(GrammarRelease::MySql8044);
        $parser = $platform->parser($profile);
        $seed = $platform->analyzeTree($parser->parse('CREATE TABLE orders (id INT PRIMARY KEY)'), $platform->context($profile, null, [], true));
        $ctx = $platform->context($profile, null, $seed->declarations, true);

        $tree = $parser->parse('TRUNCATE TABLE orders');
        $stmt = DdlBinder::findDescendant($tree, ['truncate_stmt']);
        self::assertNotNull($stmt);

        $builder = new StatementAnalysisBuilder();
        (new DdlBinder($builder, new SelectBinder($builder)))->bindRenameOrTruncate($stmt, new Scope($ctx->catalog));

        self::assertSame(TableResolutionKind::Declared, $builder->build()->tableReferences[0]->resolution);
    }

    public function testRecordTableLookupRecordsDeclaredReference(): void
    {
        $platform = Platform::shared();
        $profile = new LanguageProfile(GrammarRelease::MySql8044);
        $parser = $platform->parser($profile);
        $seed = $platform->analyzeTree($parser->parse('CREATE TABLE orders (id INT PRIMARY KEY)'), $platform->context($profile, null, [], true));
        $ctx = $platform->context($profile, null, $seed->declarations, true);

        $tree = $parser->parse('TRUNCATE TABLE orders');
        $identNode = DdlBinder::findDescendant($tree, ['table_ident']);
        self::assertNotNull($identNode);

        $builder = new StatementAnalysisBuilder();
        (new DdlBinder($builder, new SelectBinder($builder)))->recordTableLookup($identNode, new QualifiedName(null, 'orders'), new Scope($ctx->catalog));

        self::assertSame(TableResolutionKind::Declared, $builder->build()->tableReferences[0]->resolution);
    }

    public function testFindDescendantReturnsFirstMatchingNode(): void
    {
        $platform = Platform::shared();
        $tree = $platform->parser(new LanguageProfile(GrammarRelease::MySql8044))->parse('SELECT 1');

        self::assertNull(DdlBinder::findDescendant($tree, ['nonexistent_rule']));
        self::assertNotNull(DdlBinder::findDescendant($tree, ['query_specification']));
    }

    public function testFindAllDescendantsFindsMultipleOccurrences(): void
    {
        $platform = Platform::shared();
        $tree = $platform->parser(new LanguageProfile(GrammarRelease::MySql8044))->parse('SELECT 1, 2');

        self::assertCount(2, DdlBinder::findAllDescendants($tree, ['select_item']));
    }

    public function testCheckDuplicateDeclaredColumnsReportsRepeatedColumn(): void
    {
        $semantics = new Semantics('8.0.44');
        $duplicated = $semantics->inspect('CREATE TABLE t (a INT, b INT, A INT)')->declarations()[0];
        $distinct = $semantics->analyze('CREATE TABLE t (a INT, b INT)')->declarations()[0];
        $builder = new StatementAnalysisBuilder();
        $binder = new DdlBinder($builder, new SelectBinder($builder));

        $binder->checkDuplicateDeclaredColumns($duplicated, new Span(0, 10));
        $binder->checkDuplicateDeclaredColumns($distinct, new Span(0, 10));

        self::assertSame(["Duplicate column name 'A'."], array_map(static fn ($diagnostic): string => $diagnostic->message, $builder->diagnostics));
    }

    public function testBindTableExpressionsBindsChecksGeneratedColumnsAndReferences(): void
    {
        $platform = Platform::shared();
        $profile = new LanguageProfile(GrammarRelease::MySql8044);
        $sql = 'CREATE TABLE child (id INT, parent INT REFERENCES child(id), owner INT, g INT AS (id * 2), CHECK (owner > 0), FOREIGN KEY (owner) REFERENCES users(id))';
        $stmt = DdlBinder::findDescendant($platform->parser($profile)->parse($sql), ['create_table_stmt']);
        self::assertNotNull($stmt);
        $decl = (new Semantics('8.0.44'))->analyze($sql)->declarations()[0];
        $builder = new StatementAnalysisBuilder();

        (new DdlBinder($builder, new SelectBinder($builder)))->bindTableExpressions($stmt, $decl, new Scope($platform->context($profile, null, [], true)->catalog));

        self::assertSame(['owner', 'id', 'owner'], array_map(static fn ($column): string => $column->name, $builder->columns));
        self::assertSame(['child', 'users'], array_map(static fn ($table): string => $table->name->name, $builder->tables));
        self::assertSame([TableResolutionKind::Declared, TableResolutionKind::Missing], array_map(static fn ($table): TableResolutionKind => $table->resolution, $builder->tables));
        self::assertSame([], $builder->diagnostics);
    }

    #[TestWith(['8.4.7', 'CREATE TABLE t6 (id INT, INDEX (nosuch))', "Key column 'nosuch' doesn't exist in table."])]
    #[TestWith(['8.4.7', 'CREATE TABLE t7 (id INT, UNIQUE (nosuch))', "Key column 'nosuch' doesn't exist in table."])]
    #[TestWith(['8.4.7', 'CREATE TABLE t7 (id INT, FOREIGN KEY (zz) REFERENCES items(id))', "Key column 'zz' doesn't exist in table."])]
    #[TestWith(['8.4.7', 'CREATE TABLE t8 (id INT, PRIMARY KEY (nosuch))', "Key column 'nosuch' doesn't exist in table."])]
    #[TestWith(['8.4.7', 'CREATE TEMPORARY TABLE t8 (id INT, label TEXT, FULLTEXT KEY ft (label, nosuch))', "Key column 'nosuch' doesn't exist in table."])]
    #[TestWith(['8.4.7', 'CREATE TABLE t9 (id INT, INDEX ((nosuch + 1)))', "Unknown column 'nosuch'."])]
    #[TestWith(['5.7.44', 'CREATE TABLE t6 (id INT, INDEX (nosuch))', "Key column 'nosuch' doesn't exist in table."])]
    #[TestWith(['5.7.44', 'CREATE TABLE t7 (id INT, CONSTRAINT fk FOREIGN KEY (zz) REFERENCES items(id))', "Key column 'zz' doesn't exist in table."])]
    #[TestWith(['5.6.51', 'CREATE TABLE t8 (id INT, PRIMARY KEY (nosuch))', "Key column 'nosuch' doesn't exist in table."])]
    public function testBindTableExpressionsReportsKeyColumnsTheTableDoesNotDeclare(string $version, string $sql, string $message): void
    {
        $semantics = new Semantics($version);
        $context = $semantics->context([$semantics->analyze('CREATE TABLE items (id INT PRIMARY KEY)')]);

        $diagnostics = $semantics->inspect($sql, $context)->diagnostics();

        self::assertSame([['unknown_column', $message]], array_map(static fn ($diagnostic): array => [$diagnostic->code->value, $diagnostic->message], $diagnostics));
    }

    #[TestWith(['8.4.7'])]
    #[TestWith(['5.7.44'])]
    public function testBindTableExpressionsBindsKeyColumnsToTheTableBeingCreated(string $version): void
    {
        $semantics = new Semantics($version);
        $context = $semantics->context([$semantics->analyze('CREATE TABLE items (id INT PRIMARY KEY)')]);
        $sql = 'CREATE TABLE t (id INT, Label VARCHAR(20), PRIMARY KEY (ID), UNIQUE KEY uq (label(10)), KEY k (id, label), FOREIGN KEY (id) REFERENCES items (id))';

        $statement = $semantics->inspect($sql, $context);

        self::assertSame([], $statement->diagnostics());
        self::assertSame(
            [['ID', 'id'], ['label', 'Label'], ['id', 'id'], ['label', 'Label'], ['id', 'id']],
            array_map(static fn ($column): array => [$column->name, $column->column?->name], $statement->columnReferences()),
        );
    }

    public function testBindTableExpressionsLeavesKeyColumnsOfCreateTableAsSelectUnchecked(): void
    {
        $semantics = new Semantics('8.4.7');

        $statement = $semantics->inspect('CREATE TABLE t (id INT, INDEX (a)) AS SELECT 1 AS a', $semantics->context([]));

        self::assertSame([], $statement->diagnostics());
    }
}
