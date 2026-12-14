<?php

declare(strict_types=1);

namespace Tests\Unit\Lowering\Binder;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Binding\TableResolutionKind;
use SqlSemantics\Diagnostic\DiagnosticCode;
use SqlSemantics\Nullability;
use SqlSemantics\Platform\MySql\Contract\AnalysisContext;
use SqlSemantics\Platform\MySql\Contract\GrammarRelease;
use SqlSemantics\Platform\MySql\Contract\LanguageProfile;
use SqlSemantics\Platform\MySql\Contract\LexicalSettings;
use SqlSemantics\Platform\MySql\Contract\SearchPath;
use SqlSemantics\Platform\MySql\Lowering\Analyzer;
use SqlSemantics\Platform\MySql\Lowering\Binder\CteBinder;
use SqlSemantics\Platform\MySql\Lowering\Binder\Ddl\AlterItemCollector;
use SqlSemantics\Platform\MySql\Lowering\Binder\Ddl\AlterTableBinder;
use SqlSemantics\Platform\MySql\Lowering\Binder\Ddl\AlterTableChanges;
use SqlSemantics\Platform\MySql\Lowering\Binder\Ddl\ColumnAttributes;
use SqlSemantics\Platform\MySql\Lowering\Binder\Ddl\KeyColumnBinder;
use SqlSemantics\Platform\MySql\Lowering\Binder\DdlBinder;
use SqlSemantics\Platform\MySql\Lowering\Binder\DmlBinder;
use SqlSemantics\Platform\MySql\Lowering\Binder\ExprBinder;
use SqlSemantics\Platform\MySql\Lowering\Binder\ExprClauseBinder;
use SqlSemantics\Platform\MySql\Lowering\Binder\FromBinder;
use SqlSemantics\Platform\MySql\Lowering\Binder\LegacySelectBinder;
use SqlSemantics\Platform\MySql\Lowering\Binder\Scope;
use SqlSemantics\Platform\MySql\Lowering\Binder\SelectBinder;
use SqlSemantics\Platform\MySql\Lowering\Binder\SelectItemBinder;
use SqlSemantics\Platform\MySql\Lowering\Binder\TableConstraintBinder;
use SqlSemantics\Platform\MySql\Lowering\Binder\TableDefinitionBinder;
use SqlSemantics\Platform\MySql\Lowering\Binder\VisibleRelation;
use SqlSemantics\Platform\MySql\Lowering\BindingVerifier;
use SqlSemantics\Platform\MySql\Lowering\NameCodec;
use SqlSemantics\Platform\MySql\Lowering\ProductionLedger;
use SqlSemantics\Platform\MySql\Lowering\Productions;
use SqlSemantics\Platform\MySql\Lowering\StatementAnalysisBuilder;
use SqlSemantics\Platform\MySql\Lowering\TypeMapper;
use SqlSemantics\Platform\MySql\Platform;
use SqlSemantics\Platform\MySql\Semantics;
use SqlSemantics\Platform\MySql\Statement;
use SqlSemantics\QualifiedName;
use SqlSemantics\Schema\Catalog;
use SqlSemantics\Schema\SchemaEffectKind;
use SqlSemantics\Span;

#[CoversClass(DdlBinder::class)]
#[UsesClass(AnalysisContext::class)]
#[UsesClass(GrammarRelease::class)]
#[UsesClass(LanguageProfile::class)]
#[UsesClass(LexicalSettings::class)]
#[UsesClass(SearchPath::class)]
#[UsesClass(Analyzer::class)]
#[UsesClass(CteBinder::class)]
#[UsesClass(AlterItemCollector::class)]
#[UsesClass(AlterTableBinder::class)]
#[UsesClass(AlterTableChanges::class)]
#[UsesClass(ColumnAttributes::class)]
#[UsesClass(KeyColumnBinder::class)]
#[UsesClass(DmlBinder::class)]
#[UsesClass(ExprBinder::class)]
#[UsesClass(ExprClauseBinder::class)]
#[UsesClass(FromBinder::class)]
#[UsesClass(LegacySelectBinder::class)]
#[UsesClass(Scope::class)]
#[UsesClass(SelectBinder::class)]
#[UsesClass(SelectItemBinder::class)]
#[UsesClass(TableConstraintBinder::class)]
#[UsesClass(TableDefinitionBinder::class)]
#[UsesClass(VisibleRelation::class)]
#[UsesClass(BindingVerifier::class)]
#[UsesClass(NameCodec::class)]
#[UsesClass(ProductionLedger::class)]
#[UsesClass(Productions::class)]
#[UsesClass(StatementAnalysisBuilder::class)]
#[UsesClass(TypeMapper::class)]
#[UsesClass(Platform::class)]
#[UsesClass(Semantics::class)]
#[UsesClass(Statement::class)]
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

    #[TestWith([null, 'users', null, 'users', true])]
    #[TestWith(['shop', 'users', null, 'users', true])]
    #[TestWith([null, 'users', 'shop', 'users', true])]
    #[TestWith(['other', 'users', 'other', 'users', true])]
    #[TestWith(['other', 'users', null, 'users', false])]
    #[TestWith([null, 'copy', null, 'users', false])]
    #[TestWith([null, 'Users', null, 'users', false])]
    public function testCheckLikeSourceReportsACopyOfTheTableItCreates(?string $targetDatabase, string $target, ?string $sourceDatabase, string $source, bool $reported): void
    {
        $builder = new StatementAnalysisBuilder();
        $binder = new DdlBinder($builder, new SelectBinder($builder));

        $binder->checkLikeSource(new QualifiedName($targetDatabase, $target), new QualifiedName($sourceDatabase, $source), new Span(0, 5), new Scope(new Catalog([], [], false, false, 'shop')));

        self::assertSame($reported ? [[DiagnosticCode::DuplicateAlias, "Not unique table/alias: '{$source}'."]] : [], array_map(static fn ($diagnostic): array => [$diagnostic->code, $diagnostic->message], $builder->diagnostics));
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
    #[TestWith(['8.4.7', 'CREATE TABLE t10 (FOREIGN KEY (zz) REFERENCES items ON DELETE RESTRICT)', "Key column 'zz' doesn't exist in table."])]
    #[TestWith(['8.4.7', 'CREATE TABLE t11 (INDEX (nosuch))', "Key column 'nosuch' doesn't exist in table."])]
    #[TestWith(['5.7.44', 'CREATE TABLE t11 (PRIMARY KEY (nosuch))', "Key column 'nosuch' doesn't exist in table."])]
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

    #[TestWith(['8.4.7'])]
    #[TestWith(['5.7.44'])]
    public function testBindAlterTableDescribesEveryColumnAndKeyChange(string $version): void
    {
        $semantics = new Semantics($version);
        $context = $semantics->context([$semantics->analyze('CREATE TABLE items (id INT PRIMARY KEY NOT NULL, value INT, label VARCHAR(80))')]);
        $sql = 'ALTER TABLE items ADD COLUMN (a INT, b INT), MODIFY label VARCHAR(10) NOT NULL AFTER id, ALTER COLUMN value SET DEFAULT 3, ADD CONSTRAINT uq UNIQUE (label), DROP PRIMARY KEY, ADD PRIMARY KEY (id, value)';

        $statement = $semantics->inspect($sql, $context);
        $effect = $statement->schemaEffects()[0];

        self::assertSame([], $statement->diagnostics());
        self::assertSame(['a', 'b'], array_map(static fn ($column): string => $column->name, $effect->addedColumns));
        self::assertSame(['label'], array_keys($effect->redefinedColumns));
        self::assertSame(['label', 'VARCHAR(10)', Nullability::NonNull], [$effect->redefinedColumns['label']->name, $effect->redefinedColumns['label']->type->declaredType, $effect->redefinedColumns['label']->nullability]);
        self::assertSame([['value', '3']], array_map(static fn ($change): array => [$change->column, $change->expression], $effect->defaultChanges));
        self::assertSame([['uq', ['label']]], array_map(static fn ($unique): array => [$unique->name, $unique->columns], $effect->addedUniqueConstraints));
        self::assertTrue($effect->droppedPrimaryKey);
        self::assertSame(['id', 'value'], $effect->addedPrimaryKey);
        self::assertSame(['label' => 'id'], $effect->columnPositions);
        self::assertSame(['label', 'value', 'id', 'label', 'id', 'value'], array_map(static fn ($ref): ?string => $ref->column?->name, $statement->columnReferences()));
    }

    #[TestWith(['8.4.7'])]
    #[TestWith(['5.7.44'])]
    public function testBindAlterTableYieldsTheTableMySqlWouldHave(string $version): void
    {
        $semantics = new Semantics($version);
        $context = $semantics->context([$semantics->analyze('CREATE TABLE items (id INT PRIMARY KEY NOT NULL, value INT, label VARCHAR(80))')]);
        $first = $semantics->analyze('ALTER TABLE items ADD COLUMN (a INT, b INT), MODIFY label VARCHAR(10) NOT NULL AFTER id, ALTER COLUMN value SET DEFAULT 3, ADD CONSTRAINT uq UNIQUE (label), DROP PRIMARY KEY, ADD PRIMARY KEY (id, value)', $context);
        $context = $semantics->apply($first, $context);
        $second = $semantics->analyze('ALTER TABLE items CHANGE label title VARCHAR(20) FIRST, ALTER COLUMN value DROP DEFAULT, ADD COLUMN z INT FIRST, ADD COLUMN y INT AFTER z', $context);

        $table = $semantics->apply($second, $context)->catalog->tables[0];

        self::assertSame(
            [
                ['z', 'INT', Nullability::Nullable, false, null],
                ['y', 'INT', Nullability::Nullable, false, null],
                ['title', 'VARCHAR(20)', Nullability::Nullable, false, null],
                ['id', 'INT', Nullability::NonNull, true, null],
                ['value', 'INT', Nullability::NonNull, true, null],
                ['a', 'INT', Nullability::Nullable, false, null],
                ['b', 'INT', Nullability::Nullable, false, null],
            ],
            array_map(static fn ($column): array => [$column->name, $column->type->declaredType, $column->nullability, $column->primaryKey, $column->defaultExpression], $table->columns),
        );
        self::assertSame(['id', 'value'], $table->primaryKey);
        self::assertSame([['uq', ['title']]], array_map(static fn ($unique): array => [$unique->name, $unique->columns], $table->uniqueConstraints));
        self::assertSame(['label' => 'title'], $second->schemaEffects()[0]->renamedColumns);
        self::assertSame(['title' => null, 'z' => null, 'y' => 'z'], $second->schemaEffects()[0]->columnPositions);
        self::assertSame([['value', null, null]], array_map(static fn ($change): array => [$change->column, $change->expression, $change->expressionSpan], $second->schemaEffects()[0]->defaultChanges));
    }

    public function testBindAlterTableRecordsAddedAndDroppedConstraints(): void
    {
        $semantics = new Semantics('8.4.7');
        $context = $semantics->context([$semantics->analyze('CREATE TABLE items (id INT PRIMARY KEY NOT NULL, value INT, label VARCHAR(80))')]);
        $sql = 'ALTER TABLE items ADD CONSTRAINT fk2 FOREIGN KEY (value) REFERENCES items (id), ADD CONSTRAINT ck CHECK (value > 0), ADD UNIQUE INDEX u2 (label), ADD COLUMN w INT UNIQUE, ADD INDEX (value), ADD FULLTEXT (label), ALTER COLUMN label SET DEFAULT (id + 1), DROP FOREIGN KEY fk1, DROP INDEX uq, DROP KEY k, DROP CHECK ck1, DROP CONSTRAINT c1, ALGORITHM = INPLACE';

        $statement = $semantics->inspect($sql, $context);
        $effect = $statement->schemaEffects()[0];

        self::assertSame([], $statement->diagnostics());
        self::assertSame([['fk2', ['value'], 'items', ['id']]], array_map(static fn ($key): array => [$key->name, $key->columns, $key->referencedTable->name, $key->referencedColumns], $effect->addedForeignKeys));
        self::assertSame([['ck', 'value > 0']], array_map(static fn ($check): array => [$check->name, $check->expression], $effect->addedCheckConstraints));
        self::assertSame([['u2', ['label']], [null, ['w']]], array_map(static fn ($unique): array => [$unique->name, $unique->columns], $effect->addedUniqueConstraints));
        self::assertSame(['w'], array_map(static fn ($column): string => $column->name, $effect->addedColumns));
        self::assertSame(['fk1', 'uq', 'k', 'ck1', 'c1'], $effect->droppedConstraints);
        self::assertSame([['label', 'id + 1']], array_map(static fn ($change): array => [$change->column, $change->expression], $effect->defaultChanges));
        self::assertNull($effect->addedPrimaryKey);
        self::assertFalse($effect->droppedPrimaryKey);
    }

    #[TestWith(['ALTER TABLE items MODIFY nosuch INT', "Unknown column 'nosuch' in 'items'."])]
    #[TestWith(['ALTER TABLE items CHANGE nosuch x INT', "Unknown column 'nosuch' in 'items'."])]
    #[TestWith(['ALTER TABLE items ALTER COLUMN nosuch SET DEFAULT 1', "Unknown column 'nosuch' in 'items'."])]
    #[TestWith(['ALTER TABLE items DROP COLUMN nosuch', "Can't DROP 'nosuch'; check that column/key exists."])]
    #[TestWith(['ALTER TABLE items RENAME COLUMN nosuch TO y', "Unknown column 'nosuch' in 'items'."])]
    #[TestWith(['ALTER TABLE items MODIFY value INT AFTER nosuch', "Unknown column 'nosuch' in 'items'."])]
    #[TestWith(['ALTER TABLE items ADD INDEX (nosuch)', "Key column 'nosuch' doesn't exist in table."])]
    #[TestWith(['ALTER TABLE items ADD CONSTRAINT fk9 FOREIGN KEY (nosuch) REFERENCES items (id)', "Key column 'nosuch' doesn't exist in table."])]
    #[TestWith(['ALTER TABLE items DROP COLUMN value, ADD INDEX (value)', "Key column 'value' doesn't exist in table."])]
    #[TestWith(['ALTER TABLE items CHANGE label title VARCHAR(20), ADD INDEX (label)', "Key column 'label' doesn't exist in table."])]
    public function testBindAlterTableReportsColumnsTheTableDoesNotHave(string $sql, string $message): void
    {
        $semantics = new Semantics('8.4.7');
        $context = $semantics->context([$semantics->analyze('CREATE TABLE items (id INT PRIMARY KEY NOT NULL, value INT, label VARCHAR(80))')]);

        $diagnostics = $semantics->inspect($sql, $context)->diagnostics();

        self::assertSame([['unknown_column', $message]], array_map(static fn ($diagnostic): array => [$diagnostic->code->value, $diagnostic->message], $diagnostics));
    }

    #[TestWith(['ALTER TABLE items ADD COLUMN value INT'])]
    #[TestWith(['ALTER TABLE items ADD COLUMN (d INT, VALUE INT)'])]
    #[TestWith(['ALTER TABLE items CHANGE label value INT'])]
    public function testBindAlterTableReportsAColumnAddedTwice(string $sql): void
    {
        $semantics = new Semantics('8.4.7');
        $context = $semantics->context([$semantics->analyze('CREATE TABLE items (id INT PRIMARY KEY NOT NULL, value INT, label VARCHAR(80))')]);

        $diagnostics = $semantics->inspect($sql, $context)->diagnostics();

        self::assertSame(['duplicate_column'], array_map(static fn ($diagnostic): string => $diagnostic->code->value, $diagnostics));
    }

    #[TestWith(['8.4.7', 'ALTER TABLE items ADD COLUMN a INT, ADD COLUMN b INT AFTER a'])]
    #[TestWith(['8.4.7', 'ALTER TABLE items CHANGE label title VARCHAR(20), MODIFY value INT AFTER title'])]
    #[TestWith(['8.4.7', 'ALTER TABLE items ADD COLUMN c INT, ADD UNIQUE (c)'])]
    #[TestWith(['8.4.7', 'ALTER TABLE items RENAME COLUMN value TO v3, ADD INDEX (v3)'])]
    #[TestWith(['8.4.7', 'ALTER TABLE items DROP COLUMN value, ADD COLUMN value INT'])]
    #[TestWith(['8.4.7', 'ALTER TABLE items ALTER INDEX k INVISIBLE, RENAME INDEX k TO k2, ENGINE = InnoDB'])]
    #[TestWith(['5.7.44', 'ALTER TABLE items ADD COLUMN a INT, ADD COLUMN b INT AFTER a, ADD INDEX (b)'])]
    #[TestWith(['5.6.51', 'ALTER TABLE items ADD a INT FIRST, CHANGE label title VARCHAR(20) AFTER a, MODIFY value BIGINT NOT NULL'])]
    public function testBindAlterTableAcceptsColumnsTheStatementAddsOrRenames(string $version, string $sql): void
    {
        $semantics = new Semantics($version);
        $context = $semantics->context([$semantics->analyze('CREATE TABLE items (id INT PRIMARY KEY NOT NULL, value INT, label VARCHAR(80))')]);

        self::assertSame([], $semantics->inspect($sql, $context)->diagnostics());
    }

    public function testBindAlterTableOfAnUndeclaredTableStillDescribesTheChanges(): void
    {
        $semantics = new Semantics('8.4.7');

        $statement = $semantics->inspect('ALTER TABLE t MODIFY a INT FIRST, DROP PRIMARY KEY', $semantics->context([], false));

        self::assertSame([], $statement->diagnostics());
        self::assertSame(['a'], array_keys($statement->schemaEffects()[0]->redefinedColumns));
        self::assertSame(['a' => null], $statement->schemaEffects()[0]->columnPositions);
        self::assertTrue($statement->schemaEffects()[0]->droppedPrimaryKey);
    }
}
