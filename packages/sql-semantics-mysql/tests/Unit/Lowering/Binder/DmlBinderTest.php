<?php

declare(strict_types=1);

namespace Tests\Unit\Lowering\Binder;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Binding\RowShape;
use SqlSemantics\Binding\TableReference;
use SqlSemantics\Binding\TableResolutionKind;
use SqlSemantics\Binding\WriteKind;
use SqlSemantics\Diagnostic\DiagnosticCode;
use SqlSemantics\Platform\MySql\Contract\GrammarRelease;
use SqlSemantics\Platform\MySql\Contract\LanguageProfile;
use SqlSemantics\Platform\MySql\Lowering\Binder\DdlBinder;
use SqlSemantics\Platform\MySql\Lowering\Binder\DmlBinder;
use SqlSemantics\Platform\MySql\Lowering\Binder\Scope;
use SqlSemantics\Platform\MySql\Lowering\Binder\SelectBinder;
use SqlSemantics\Platform\MySql\Lowering\Binder\VisibleRelation;
use SqlSemantics\Platform\MySql\Lowering\StatementAnalysisBuilder;
use SqlSemantics\Platform\MySql\Platform;
use SqlSemantics\QualifiedName;
use SqlSemantics\Span;

#[CoversClass(DmlBinder::class)]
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

    public function testExtractDeleteTargetAliasesReadsMultiTableTargets(): void
    {
        $platform = Platform::shared();
        $profile = new LanguageProfile(GrammarRelease::MySql8044);
        $stmt = DdlBinder::findDescendant($platform->parser($profile)->parse('DELETE u FROM users u'), ['delete_stmt']);
        self::assertNotNull($stmt);

        $builder = new StatementAnalysisBuilder();
        $binder = new DmlBinder($builder, new SelectBinder($builder));

        self::assertSame(['u'], $binder->extractDeleteTargetAliases($stmt));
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
}
