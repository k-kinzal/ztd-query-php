<?php

declare(strict_types=1);

namespace Tests\Unit\Lowering;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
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
use SqlSemantics\Platform\MySql\Lowering\StatementAnalysisBuilder;
use SqlSemantics\Platform\MySql\Lowering\TypeMapper;
use SqlSemantics\Platform\MySql\Platform;
use SqlSemantics\StatementKind;

#[CoversClass(Analyzer::class)]
#[UsesClass(AnalysisContext::class)]
#[UsesClass(LanguageProfile::class)]
#[UsesClass(LexicalSettings::class)]
#[UsesClass(SearchPath::class)]
#[UsesClass(CteBinder::class)]
#[UsesClass(DdlBinder::class)]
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
#[UsesClass(StatementAnalysisBuilder::class)]
#[UsesClass(TypeMapper::class)]
#[UsesClass(Platform::class)]
#[UsesClass(DmlClauseBinder::class)]
final class AnalyzerTest extends TestCase
{
    public function testAnalyzeClassifiesSelectDmlDdlAndErrors(): void
    {
        $platform = Platform::shared();
        $profile = new LanguageProfile(GrammarRelease::MySql8044);
        $parser = $platform->parser($profile);
        $emptyCtx = $platform->context($profile, null, [], true);

        $ddl = (new Analyzer($emptyCtx->catalog))->analyze(
            $parser->parse('CREATE TABLE users (id INT PRIMARY KEY, name VARCHAR(64) NOT NULL)'),
        );
        self::assertSame(StatementKind::CreateTable, $ddl->kind);

        $analyzer = new Analyzer($emptyCtx->withTables(...$ddl->declarations)->catalog);
        $select = $analyzer->analyze($parser->parse('SELECT id, name FROM users'));
        self::assertSame(StatementKind::Select, $select->kind);
        self::assertNotNull($select->shape);
        self::assertCount(2, $select->shape->fields);

        $missing = $analyzer->analyze($parser->parse('SELECT nope FROM users'));
        self::assertSame(DiagnosticCode::UnknownColumn, $missing->diagnostics[0]->code);
    }

    public function testDispatchStatementHandlesSelect(): void
    {
        $platform = Platform::shared();
        $profile = new LanguageProfile(GrammarRelease::MySql8044);
        $stmt = Analyzer::extractStatement($platform->parser($profile)->parse('SELECT 1 AS a'));
        self::assertNotNull($stmt);

        $builder = new StatementAnalysisBuilder();
        $selectBinder = new SelectBinder($builder);
        $analyzer = new Analyzer($platform->context($profile, null, [], true)->catalog);
        $analyzer->dispatchStatement($stmt, new Scope($platform->context($profile, null, [], true)->catalog), $builder, $selectBinder, new DmlBinder($builder, $selectBinder), new DdlBinder($builder, $selectBinder));

        self::assertSame(StatementKind::Select, $builder->build()->kind);
    }

    public function testDispatchDmlHandlesInsertAndReturnsFalseForSelect(): void
    {
        $platform = Platform::shared();
        $profile = new LanguageProfile(GrammarRelease::MySql8044);
        $parser = $platform->parser($profile);
        $scope = new Scope($platform->context($profile, null, [], true)->catalog);
        $builder = new StatementAnalysisBuilder();
        $dmlBinder = new DmlBinder($builder, new SelectBinder($builder));
        $analyzer = new Analyzer($scope->catalog);

        $insertStmt = Analyzer::extractStatement($parser->parse('INSERT INTO t VALUES (1)'));
        self::assertNotNull($insertStmt);
        self::assertTrue($analyzer->dispatchDml($insertStmt, $scope, $dmlBinder));

        $selectStmt = Analyzer::extractStatement($parser->parse('SELECT 1'));
        self::assertNotNull($selectStmt);
        self::assertFalse($analyzer->dispatchDml($selectStmt, $scope, $dmlBinder));
    }

    public function testDispatchDdlHandlesCreateAndReturnsFalseForSelect(): void
    {
        $platform = Platform::shared();
        $profile = new LanguageProfile(GrammarRelease::MySql8044);
        $parser = $platform->parser($profile);
        $scope = new Scope($platform->context($profile, null, [], true)->catalog);
        $builder = new StatementAnalysisBuilder();
        $ddlBinder = new DdlBinder($builder, new SelectBinder($builder));
        $analyzer = new Analyzer($scope->catalog);

        $createStmt = Analyzer::extractStatement($parser->parse('CREATE TABLE t (id INT)'));
        self::assertNotNull($createStmt);
        self::assertTrue($analyzer->dispatchDdl($createStmt, $scope, $ddlBinder));

        $selectStmt = Analyzer::extractStatement($parser->parse('SELECT 1'));
        self::assertNotNull($selectStmt);
        self::assertFalse($analyzer->dispatchDdl($selectStmt, $scope, $ddlBinder));
    }

    public function testBindExplainSetsExplainKindAndBindsInnerStatement(): void
    {
        $platform = Platform::shared();
        $profile = new LanguageProfile(GrammarRelease::MySql8044);
        $stmt = Analyzer::extractStatement($platform->parser($profile)->parse('EXPLAIN SELECT 1 AS x'));
        self::assertNotNull($stmt);

        $scope = new Scope($platform->context($profile, null, [], true)->catalog);
        $builder = new StatementAnalysisBuilder();
        $selectBinder = new SelectBinder($builder);
        $analyzer = new Analyzer($scope->catalog);
        $analyzer->bindExplain($stmt, $scope, $builder, $selectBinder, new DmlBinder($builder, $selectBinder), new DdlBinder($builder, $selectBinder));

        self::assertSame(StatementKind::Explain, $builder->build()->kind);
    }

    public function testExtractStatementUnwrapsRootQuery(): void
    {
        $platform = Platform::shared();
        $tree = $platform->parser(new LanguageProfile(GrammarRelease::MySql8044))->parse('SELECT 1');

        self::assertNotNull(Analyzer::extractStatement($tree));
    }

    public function testClassifyUtilityMapsTransactionSessionAndAdmin(): void
    {
        self::assertSame(StatementKind::Transaction, Analyzer::classifyUtility('begin_stmt'));
        self::assertSame(StatementKind::Session, Analyzer::classifyUtility('set'));
        self::assertSame(StatementKind::Admin, Analyzer::classifyUtility('show_tables_stmt'));
    }
}
