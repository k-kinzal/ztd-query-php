<?php

declare(strict_types=1);

namespace Tests\Unit\Lowering\Binder;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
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
}
