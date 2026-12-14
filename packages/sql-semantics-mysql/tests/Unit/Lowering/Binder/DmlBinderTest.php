<?php

declare(strict_types=1);

namespace Tests\Unit\Lowering\Binder;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Binding\ColumnReference;
use SqlSemantics\Binding\ColumnResolutionKind;
use SqlSemantics\Binding\RowShape;
use SqlSemantics\Binding\TableReference;
use SqlSemantics\Binding\TableResolutionKind;
use SqlSemantics\Binding\WriteKind;
use SqlSemantics\Clause\InsertClause;
use SqlSemantics\Diagnostic\DiagnosticCode;
use SqlSemantics\Platform\MySql\Contract\AnalysisContext;
use SqlSemantics\Platform\MySql\Contract\GrammarRelease;
use SqlSemantics\Platform\MySql\Contract\LanguageProfile;
use SqlSemantics\Platform\MySql\Contract\LexicalSettings;
use SqlSemantics\Platform\MySql\Contract\SearchPath;
use SqlSemantics\Platform\MySql\Lowering\Analyzer;
use SqlSemantics\Platform\MySql\Lowering\Binder\CteBinder;
use SqlSemantics\Platform\MySql\Lowering\Binder\Ddl\ColumnAttributes;
use SqlSemantics\Platform\MySql\Lowering\Binder\Ddl\KeyColumnBinder;
use SqlSemantics\Platform\MySql\Lowering\Binder\DdlBinder;
use SqlSemantics\Platform\MySql\Lowering\Binder\DmlBinder;
use SqlSemantics\Platform\MySql\Lowering\Binder\DmlClauseBinder;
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
use SqlSemantics\Span;

#[CoversClass(DmlBinder::class)]
#[UsesClass(AnalysisContext::class)]
#[UsesClass(GrammarRelease::class)]
#[UsesClass(LanguageProfile::class)]
#[UsesClass(LexicalSettings::class)]
#[UsesClass(SearchPath::class)]
#[UsesClass(Analyzer::class)]
#[UsesClass(CteBinder::class)]
#[UsesClass(DdlBinder::class)]
#[UsesClass(ColumnAttributes::class)]
#[UsesClass(KeyColumnBinder::class)]
#[UsesClass(DmlClauseBinder::class)]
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
#[UsesClass(\SqlSemantics\Platform\MySql\Lowering\Binder\Dml\DeleteTargets::class)]
final class DmlBinderTest extends TestCase
{
    public function testBindInsertChecksTargetColumnsAndUpsert(): void
    {
        $platform = Platform::shared();
        $profile = new LanguageProfile(GrammarRelease::MySql8044);
        $parser = $platform->parser($profile);
        $seed = $platform->analyzeTree($parser->parse('CREATE TABLE users (id INT PRIMARY KEY, name VARCHAR(50))'), $platform->context($profile, null, [], true));
        $catalog = $platform->context($profile, null, $seed->declarations, true)->catalog;

        $builder = new StatementAnalysisBuilder();
        $binder = new DmlBinder($builder, new SelectBinder($builder));
        $stmt = DdlBinder::findDescendant($parser->parse("INSERT INTO users (id, name) VALUES (1, 'a') ON DUPLICATE KEY UPDATE name = 'b'"), ['insert_stmt']);
        self::assertNotNull($stmt);

        $binder->bindInsert($stmt, new Scope($catalog), false);
        $analysis = $builder->build();

        self::assertFalse($analysis->hasErrors());
        self::assertSame(WriteKind::Insert, $analysis->writeTargets[0]->kind);
    }

    public function testBindUpdateResolvesSetAndWhereClauses(): void
    {
        $platform = Platform::shared();
        $profile = new LanguageProfile(GrammarRelease::MySql8044);
        $parser = $platform->parser($profile);
        $seed = $platform->analyzeTree($parser->parse('CREATE TABLE users (id INT PRIMARY KEY, name VARCHAR(50))'), $platform->context($profile, null, [], true));
        $catalog = $platform->context($profile, null, $seed->declarations, true)->catalog;

        $builder = new StatementAnalysisBuilder();
        $binder = new DmlBinder($builder, new SelectBinder($builder));
        $stmt = DdlBinder::findDescendant($parser->parse("UPDATE users SET name = 'b' WHERE id = 1"), ['update_stmt']);
        self::assertNotNull($stmt);

        $binder->bindUpdate($stmt, new Scope($catalog));

        self::assertFalse($builder->build()->hasErrors());
        self::assertSame(WriteKind::Update, $builder->build()->writeTargets[0]->kind);
    }

    public function testBindDeleteResolvesSingleTableTarget(): void
    {
        $platform = Platform::shared();
        $profile = new LanguageProfile(GrammarRelease::MySql8044);
        $parser = $platform->parser($profile);
        $seed = $platform->analyzeTree($parser->parse('CREATE TABLE users (id INT PRIMARY KEY, active INT)'), $platform->context($profile, null, [], true));
        $catalog = $platform->context($profile, null, $seed->declarations, true)->catalog;

        $builder = new StatementAnalysisBuilder();
        $binder = new DmlBinder($builder, new SelectBinder($builder));
        $stmt = DdlBinder::findDescendant($parser->parse('DELETE FROM users WHERE active = 0'), ['delete_stmt']);
        self::assertNotNull($stmt);

        $binder->bindDelete($stmt, new Scope($catalog));

        self::assertFalse($builder->build()->hasErrors());
        self::assertSame(WriteKind::Delete, $builder->build()->writeTargets[0]->kind);
    }

    public function testBindInsertColumnsFlagsUnknownColumn(): void
    {
        $platform = Platform::shared();
        $profile = new LanguageProfile(GrammarRelease::MySql8044);
        $parser = $platform->parser($profile);
        $seed = $platform->analyzeTree($parser->parse('CREATE TABLE users (id INT PRIMARY KEY)'), $platform->context($profile, null, [], true));
        $decl = $seed->declarations[0];
        $rel = new VisibleRelation('users', VisibleRelation::shapeOf($decl), null, false, $decl);

        $builder = new StatementAnalysisBuilder();
        $binder = new DmlBinder($builder, new SelectBinder($builder));
        $list = DdlBinder::findDescendant($parser->parse('INSERT INTO users (id, ghost) VALUES (1, 2)'), ['insert_columns']);
        self::assertNotNull($list);

        $cols = $binder->bindInsertColumns($list, $rel);

        self::assertSame(['id', 'ghost'], $cols);
        self::assertSame(DiagnosticCode::UnknownColumn, $builder->build()->diagnostics[0]->code);
    }

    public function testBindUpdateListResolvesAssignedColumns(): void
    {
        $platform = Platform::shared();
        $profile = new LanguageProfile(GrammarRelease::MySql8044);
        $parser = $platform->parser($profile);
        $seed = $platform->analyzeTree($parser->parse('CREATE TABLE users (id INT PRIMARY KEY, name VARCHAR(50))'), $platform->context($profile, null, [], true));
        $decl = $seed->declarations[0];
        $catalog = $platform->context($profile, null, $seed->declarations, true)->catalog;
        $scope = (new Scope($catalog))->withRelation(new VisibleRelation('users', VisibleRelation::shapeOf($decl), null, false, $decl));

        $builder = new StatementAnalysisBuilder();
        $binder = new DmlBinder($builder, new SelectBinder($builder));
        $list = DdlBinder::findDescendant($parser->parse("UPDATE users SET name = 'x'"), ['update_list']);
        self::assertNotNull($list);

        $assigned = $binder->bindUpdateList($list, $scope);

        self::assertSame(['name'], $assigned);
    }

    public function testBindDeleteWritesOnlyTheTargetsItLists(): void
    {
        $platform = Platform::shared();
        $profile = new LanguageProfile(GrammarRelease::MySql8044);
        $parser = $platform->parser($profile);
        $users = $platform->analyzeTree($parser->parse('CREATE TABLE users (id INT PRIMARY KEY)'), $platform->context($profile, null, [], true));
        $orders = $platform->analyzeTree($parser->parse('CREATE TABLE orders (id INT PRIMARY KEY, user_id INT)'), $platform->context($profile, null, [], true));
        $catalog = $platform->context($profile, null, [...$users->declarations, ...$orders->declarations], true)->catalog;
        $stmt = DdlBinder::findDescendant($parser->parse('DELETE u, x FROM users u JOIN orders o ON o.user_id = u.id'), ['delete_stmt']);
        self::assertNotNull($stmt);

        $builder = new StatementAnalysisBuilder();
        (new DmlBinder($builder, new SelectBinder($builder)))->bindDelete($stmt, new Scope($catalog));
        $analysis = $builder->build();

        self::assertSame(['users'], array_map(static fn ($write): string => $write->table->name->name, $analysis->writeTargets));
        self::assertSame([DiagnosticCode::UnknownDeleteTarget], array_map(static fn ($diagnostic): DiagnosticCode => $diagnostic->code, $analysis->diagnostics));
    }

    public function testBindInsertBodyAndGeneratedColumnChecks(): void
    {
        $platform = Platform::shared();
        $profile = new LanguageProfile(GrammarRelease::MySql8044);
        $parser = $platform->parser($profile);
        $seed = $platform->analyzeTree($parser->parse('CREATE TABLE items (id INT PRIMARY KEY, gen INT GENERATED ALWAYS AS (id * 2) STORED)'), $platform->context($profile, null, [], true));
        $decl = $seed->declarations[0];
        $catalog = $platform->context($profile, null, $seed->declarations, true)->catalog;
        $rel = new VisibleRelation('items', VisibleRelation::shapeOf($decl), null, false, $decl);
        $scope = (new Scope($catalog))->withRelation($rel);

        $builder = new StatementAnalysisBuilder();
        $binder = new DmlBinder($builder, new SelectBinder($builder));
        $insert = DdlBinder::findDescendant($parser->parse('INSERT INTO items (id, gen) VALUES (1, 2)'), ['insert_stmt']);
        self::assertNotNull($insert);

        $cols = $binder->bindInsertBody($insert, new Scope($catalog), $scope, $rel);
        self::assertSame(['id', 'gen'], $cols);
        self::assertSame(DiagnosticCode::GeneratedColumnWrite, $builder->build()->diagnostics[0]->code);
    }

    public function testBindUpdateListByRelationGroupsColumnsByRelation(): void
    {
        $platform = Platform::shared();
        $profile = new LanguageProfile(GrammarRelease::MySql8044);
        $parser = $platform->parser($profile);
        $seed = $platform->analyzeTree($parser->parse('CREATE TABLE users (id INT PRIMARY KEY, name VARCHAR(50))'), $platform->context($profile, null, [], true));
        $decl = $seed->declarations[0];
        $catalog = $platform->context($profile, null, $seed->declarations, true)->catalog;
        $scope = (new Scope($catalog))->withRelation(new VisibleRelation('u', VisibleRelation::shapeOf($decl), null, false, $decl));

        $builder = new StatementAnalysisBuilder();
        $binder = new DmlBinder($builder, new SelectBinder($builder));
        $list = DdlBinder::findDescendant($parser->parse("UPDATE users u SET u.name = 'x'"), ['update_list']);
        self::assertNotNull($list);

        self::assertSame([0 => ['name']], $binder->bindUpdateListByRelation($list, $scope));
    }

    public function testResolveAssignedRelationIndexMatchesQualifiedAndUnqualifiedTargets(): void
    {
        $platform = Platform::shared();
        $profile = new LanguageProfile(GrammarRelease::MySql8044);
        $parser = $platform->parser($profile);
        $seed = $platform->analyzeTree($parser->parse('CREATE TABLE users (id INT PRIMARY KEY, name VARCHAR(50))'), $platform->context($profile, null, [], true));
        $decl = $seed->declarations[0];
        $catalog = $platform->context($profile, null, $seed->declarations, true)->catalog;
        $scope = (new Scope($catalog))->withRelation(new VisibleRelation('u', VisibleRelation::shapeOf($decl), null, false, $decl));

        $builder = new StatementAnalysisBuilder();
        $binder = new DmlBinder($builder, new SelectBinder($builder));

        self::assertSame(0, $binder->resolveAssignedRelationIndex($scope, 'u', 'name'));
        self::assertSame(0, $binder->resolveAssignedRelationIndex($scope, null, 'name'));
        self::assertNull($binder->resolveAssignedRelationIndex($scope, 'other', 'name'));
    }

    public function testCheckGeneratedColumnWriteAllowsDefaultAndFlagsValue(): void
    {
        $platform = Platform::shared();
        $profile = new LanguageProfile(GrammarRelease::MySql8044);
        $parser = $platform->parser($profile);
        $seed = $platform->analyzeTree($parser->parse('CREATE TABLE items (id INT PRIMARY KEY, gen INT GENERATED ALWAYS AS (id * 2) STORED)'), $platform->context($profile, null, [], true));
        $decl = $seed->declarations[0];
        $rel = new VisibleRelation('items', VisibleRelation::shapeOf($decl), null, false, $decl);

        $builder = new StatementAnalysisBuilder();
        $binder = new DmlBinder($builder, new SelectBinder($builder));
        $binder->checkGeneratedColumnWrite($rel, 'gen', new Span(0, 3), true);
        self::assertSame([], $builder->build()->diagnostics);

        $builder2 = new StatementAnalysisBuilder();
        $binder2 = new DmlBinder($builder2, new SelectBinder($builder2));
        $binder2->checkGeneratedColumnWrite($rel, 'gen', new Span(0, 3), false);
        self::assertCount(1, $builder2->build()->diagnostics);
        self::assertSame(DiagnosticCode::GeneratedColumnWrite, $builder2->build()->diagnostics[0]->code);
    }

    public function testCheckGeneratedInsertValuesFlagsPositionalGeneratedColumn(): void
    {
        $platform = Platform::shared();
        $profile = new LanguageProfile(GrammarRelease::MySql8044);
        $parser = $platform->parser($profile);
        $seed = $platform->analyzeTree($parser->parse('CREATE TABLE items (id INT PRIMARY KEY, gen INT GENERATED ALWAYS AS (id * 2) STORED)'), $platform->context($profile, null, [], true));
        $decl = $seed->declarations[0];
        $rel = new VisibleRelation('items', VisibleRelation::shapeOf($decl), null, false, $decl);

        $builder = new StatementAnalysisBuilder();
        $binder = new DmlBinder($builder, new SelectBinder($builder));
        $valuesNode = DdlBinder::findDescendant($parser->parse('INSERT INTO items VALUES (1, 99)'), ['insert_values']);
        self::assertNotNull($valuesNode);
        $binder->checkGeneratedInsertValues($valuesNode, [], $rel);
        self::assertCount(1, $builder->build()->diagnostics);
        self::assertSame(DiagnosticCode::GeneratedColumnWrite, $builder->build()->diagnostics[0]->code);
    }

    public function testCheckGeneratedColumnListFlagsExplicitGeneratedColumn(): void
    {
        $platform = Platform::shared();
        $profile = new LanguageProfile(GrammarRelease::MySql8044);
        $parser = $platform->parser($profile);
        $seed = $platform->analyzeTree($parser->parse('CREATE TABLE items (id INT PRIMARY KEY, gen INT GENERATED ALWAYS AS (id * 2) STORED)'), $platform->context($profile, null, [], true));
        $decl = $seed->declarations[0];
        $rel = new VisibleRelation('items', VisibleRelation::shapeOf($decl), null, false, $decl);

        $builder = new StatementAnalysisBuilder();
        $binder = new DmlBinder($builder, new SelectBinder($builder));
        $binder->checkGeneratedColumnList(['id', 'gen'], $rel, new Span(0, 10));
        self::assertCount(1, $builder->build()->diagnostics);
        self::assertSame(DiagnosticCode::GeneratedColumnWrite, $builder->build()->diagnostics[0]->code);
    }

    public function testBindWriteTargetsReportsCteAndDerivedTargetsAsNotUpdatable(): void
    {
        $platform = Platform::shared();
        $profile = new LanguageProfile(GrammarRelease::MySql8044);
        $catalog = $platform->context($profile, null, [], true)->catalog;
        $builder = new StatementAnalysisBuilder();
        $binder = new DmlBinder($builder, new SelectBinder($builder));
        $stmt = DdlBinder::findDescendant($platform->parser($profile)->parse('UPDATE t SET a = 1'), ['update_stmt']);
        self::assertNotNull($stmt);
        $table = new TableReference(new Span(7, 8), new QualifiedName(null, 't'), null, TableResolutionKind::Undeclared);
        $cte = new TableReference(new Span(9, 10), new QualifiedName(null, 'c'), null, TableResolutionKind::CommonTable);
        $builder->addTable($table);
        $builder->addTable($cte);
        $scope = (new Scope($catalog))
            ->withRelation(new VisibleRelation('t', new RowShape([], false), $table))
            ->withRelation(new VisibleRelation('c', new RowShape([], false), $cte))
            ->withRelation(new VisibleRelation('d', new RowShape([], false)));

        $targets = $binder->bindWriteTargets($stmt, $scope, [0 => ['a'], 1 => [], 2 => []], WriteKind::Update);

        self::assertCount(1, $targets);
        self::assertTrue($targets[0]->writeTarget);
        self::assertSame(['a'], $builder->writes[0]->targetColumns);
        self::assertSame(
            ['The target table c of the UPDATE is not updatable.', 'The target table d of the UPDATE is not updatable.'],
            array_map(static fn ($diagnostic): string => $diagnostic->message, $builder->diagnostics),
        );
        self::assertSame([true, false], array_map(static fn ($ref): bool => $ref->writeTarget, $builder->tables));
    }

    public function testBindInsertBindsQualifiedColumnsOfTheRowAliasToTheIncomingRow(): void
    {
        $semantics = new Semantics('8.4.7');
        $context = $semantics->context([$semantics->analyze('CREATE TABLE items (id INT PRIMARY KEY NOT NULL, value INT, label VARCHAR(80))')]);
        $sql = 'INSERT INTO items (id, value) VALUES (1, 2) AS new ON DUPLICATE KEY UPDATE value = new.value + items.value';

        $statement = $semantics->inspect($sql, $context);

        self::assertSame([], $statement->diagnostics());
        self::assertSame(
            [
                [null, 'id', ColumnResolutionKind::Declared, 'items', 'id'],
                [null, 'value', ColumnResolutionKind::Declared, 'items', 'value'],
                [null, 'value', ColumnResolutionKind::Declared, 'items', 'value'],
                ['new', 'value', ColumnResolutionKind::Declared, 'items', 'value'],
                ['items', 'value', ColumnResolutionKind::Declared, 'items', 'value'],
            ],
            array_map(static fn (ColumnReference $ref): array => [$ref->qualifier, $ref->name, $ref->resolution, $ref->table?->name->name, $ref->column?->name], $statement->columnReferences()),
        );
        $clause = $statement->writeClauses()[0];
        self::assertInstanceOf(InsertClause::class, $clause);
        self::assertSame('new', $clause->upsert?->rowAlias);
        self::assertSame([], $clause->upsert->rowAliasColumns);
    }

    #[TestWith(['INSERT INTO items (id, value) VALUES (1, 2) AS new (a, b) ON DUPLICATE KEY UPDATE value = b + new.a', 'b', 'value'])]
    #[TestWith(['INSERT INTO items (id, value) VALUES (1, 2) AS new (a, b) ON DUPLICATE KEY UPDATE value = b + new.a', 'new.a', 'id'])]
    #[TestWith(['INSERT INTO items VALUES (1, 2, \'x\') AS new (a, b, c) ON DUPLICATE KEY UPDATE label = c', 'c', 'label'])]
    #[TestWith(['INSERT INTO items SET id = 1, value = 2 AS new (a, b) ON DUPLICATE KEY UPDATE value = b', 'b', 'value'])]
    #[TestWith(['INSERT INTO items SET id = 1, value = 2 AS new ON DUPLICATE KEY UPDATE value = new.value', 'new.value', 'value'])]
    #[TestWith(['INSERT INTO items (id, value) VALUES (1, 2) AS new (a, b) ON DUPLICATE KEY UPDATE value = (SELECT b)', 'b', 'value'])]
    #[TestWith(['INSERT INTO items (id, value) VALUES (1, 2) AS new ON DUPLICATE KEY UPDATE label = label', 'label', 'label'])]
    public function testBindInsertBindsColumnsOfTheRowAliasToTheColumnsTheyInsert(string $sql, string $spelling, string $column): void
    {
        $semantics = new Semantics('8.4.7');
        $context = $semantics->context([$semantics->analyze('CREATE TABLE items (id INT PRIMARY KEY NOT NULL, value INT, label VARCHAR(80))')]);
        $start = strrpos($sql, $spelling);

        $statement = $semantics->inspect($sql, $context);

        self::assertSame([], $statement->diagnostics());
        self::assertSame(
            [[ColumnResolutionKind::Declared, 'items', $column]],
            array_values(array_map(
                static fn (ColumnReference $ref): array => [$ref->resolution, $ref->table?->name->name, $ref->column?->name],
                array_filter($statement->columnReferences(), static fn (ColumnReference $ref): bool => $ref->span->start === $start),
            )),
        );
    }

    public function testBindInsertRecordsTheColumnAliasesOfTheRowAlias(): void
    {
        $semantics = new Semantics('8.4.7');
        $context = $semantics->context([$semantics->analyze('CREATE TABLE items (id INT PRIMARY KEY NOT NULL, value INT, label VARCHAR(80))')]);

        $clause = $semantics->inspect('INSERT INTO items (id, value) VALUES (1, 2) AS new (a, b) ON DUPLICATE KEY UPDATE value = b', $context)->writeClauses()[0];

        self::assertInstanceOf(InsertClause::class, $clause);
        self::assertSame('new', $clause->upsert?->rowAlias);
        self::assertSame(['a', 'b'], $clause->upsert->rowAliasColumns);
    }

    #[TestWith(['INSERT INTO items (id, value) VALUES (1, 2) AS new ON DUPLICATE KEY UPDATE value = new.nosuch', 'unknown_column', "Unknown column 'new.nosuch'."])]
    #[TestWith(['INSERT INTO items (id, value) VALUES (1, 2) AS new ON DUPLICATE KEY UPDATE label = new.label', 'unknown_column', "Unknown column 'new.label'."])]
    #[TestWith(['INSERT INTO items (id, value) VALUES (1, 2) AS new (a, b) ON DUPLICATE KEY UPDATE value = new.value', 'unknown_column', "Unknown column 'new.value'."])]
    #[TestWith(['INSERT INTO items (id, value) VALUES (1, 2) AS new ON DUPLICATE KEY UPDATE value = value + 1', 'ambiguous_column', "Column 'value' is ambiguous."])]
    public function testBindInsertReportsNamesTheRowAliasDoesNotResolve(string $sql, string $code, string $message): void
    {
        $semantics = new Semantics('8.4.7');
        $context = $semantics->context([$semantics->analyze('CREATE TABLE items (id INT PRIMARY KEY NOT NULL, value INT, label VARCHAR(80))')]);

        $diagnostics = $semantics->inspect($sql, $context)->diagnostics();

        self::assertSame([[$code, $message]], array_map(static fn ($diagnostic): array => [$diagnostic->code->value, $diagnostic->message], $diagnostics));
    }

    #[TestWith(['8.4.7', 'INSERT INTO items (id, value) VALUES (1, 2) AS new ON DUPLICATE KEY UPDATE value = VALUES(value) + VALUES(label)'])]
    #[TestWith(['8.4.7', 'INSERT INTO items (id, value) VALUES (1, 2) ON DUPLICATE KEY UPDATE value = VALUES(value)'])]
    #[TestWith(['5.7.44', 'INSERT INTO items (id, value) VALUES (1, 2) ON DUPLICATE KEY UPDATE value = VALUES(value)'])]
    public function testBindInsertBindsTheArgumentOfValuesToTheTargetColumn(string $version, string $sql): void
    {
        $semantics = new Semantics($version);
        $context = $semantics->context([$semantics->analyze('CREATE TABLE items (id INT PRIMARY KEY NOT NULL, value INT, label VARCHAR(80))')]);
        $start = (int) strrpos($sql, 'VALUES(value)') + 7;

        $statement = $semantics->inspect($sql, $context);

        self::assertSame([], $statement->diagnostics());
        self::assertSame(
            [[null, ColumnResolutionKind::Declared, 'items', 'value']],
            array_values(array_map(
                static fn (ColumnReference $ref): array => [$ref->qualifier, $ref->resolution, $ref->table?->name->name, $ref->column?->name],
                array_filter($statement->columnReferences(), static fn (ColumnReference $ref): bool => $ref->span->start === $start),
            )),
        );
    }
}
