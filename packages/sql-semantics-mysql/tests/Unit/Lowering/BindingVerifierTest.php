<?php

declare(strict_types=1);

namespace Tests\Unit\Lowering;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use SqlSemantics\Binding\QueryScope;
use SqlSemantics\Binding\QueryScopeKind;
use SqlSemantics\Binding\TableReference;
use SqlSemantics\Binding\TableResolutionKind;
use SqlSemantics\Binding\WriteKind;
use SqlSemantics\Binding\WriteTarget;
use SqlSemantics\Diagnostic\Diagnostic;
use SqlSemantics\Diagnostic\DiagnosticCode;
use SqlSemantics\Diagnostic\DiagnosticSeverity;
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
use SqlSemantics\StatementAnalysis;
use SqlSemantics\StatementKind;

#[CoversClass(BindingVerifier::class)]
#[UsesClass(AnalysisContext::class)]
#[UsesClass(GrammarRelease::class)]
#[UsesClass(LanguageProfile::class)]
#[UsesClass(LexicalSettings::class)]
#[UsesClass(SearchPath::class)]
#[UsesClass(Analyzer::class)]
#[UsesClass(CteBinder::class)]
#[UsesClass(DdlBinder::class)]
#[UsesClass(DmlBinder::class)]
#[UsesClass(DmlClauseBinder::class)]
#[UsesClass(ExprBinder::class)]
#[UsesClass(ExprClauseBinder::class)]
#[UsesClass(FromBinder::class)]
#[UsesClass(LegacySelectBinder::class)]
#[UsesClass(Scope::class)]
#[UsesClass(SelectBinder::class)]
#[UsesClass(SelectItemBinder::class)]
#[UsesClass(VisibleRelation::class)]
#[UsesClass(NameCodec::class)]
#[UsesClass(ProductionLedger::class)]
#[UsesClass(Productions::class)]
#[UsesClass(StatementAnalysisBuilder::class)]
#[UsesClass(Platform::class)]
#[UsesClass(Semantics::class)]
#[UsesClass(Statement::class)]
#[UsesClass(ColumnAttributes::class)]
#[UsesClass(KeyColumnBinder::class)]
#[UsesClass(TableConstraintBinder::class)]
#[UsesClass(TableDefinitionBinder::class)]
#[UsesClass(TypeMapper::class)]
#[UsesClass(\SqlSemantics\Platform\MySql\Lowering\Binder\Dml\DeleteTargets::class)]
final class BindingVerifierTest extends TestCase
{
    public function testVerifyAcceptsValidAnalyzedStatement(): void
    {
        $stmt = (new Semantics())->analyze('SELECT 1');
        $analysis = new StatementAnalysis(
            kind: StatementKind::Select,
            span: new Span(0, 8),
            scopes: [new QueryScope(1, null, QueryScopeKind::Root, new Span(0, 8))],
        );

        BindingVerifier::verify($stmt->tree(), $analysis);

        self::assertSame(StatementKind::Select, $stmt->kind());
    }

    public function testVerifyScopesRejectsZeroBasedScopeId(): void
    {
        $analysis = new StatementAnalysis(
            kind: StatementKind::Select,
            span: new Span(0, 8),
            scopes: [new QueryScope(0, null, QueryScopeKind::Root, new Span(0, 8))],
        );

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Invalid or duplicate MySQL query scope id');

        BindingVerifier::verifyScopes($analysis);
    }

    public function testVerifyScopesRejectsACommonTableScopeWithoutALabel(): void
    {
        $analysis = new StatementAnalysis(
            kind: StatementKind::Select,
            span: new Span(0, 30),
            scopes: [
                new QueryScope(1, null, QueryScopeKind::Root, new Span(0, 30)),
                new QueryScope(2, 1, QueryScopeKind::CommonTable, new Span(14, 22)),
            ],
        );

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('CommonTable scope missing label for scope id: 2');

        BindingVerifier::verifyScopes($analysis);
    }

    public function testVerifyScopesAcceptsACommonTableScopeLabelledByAZeroLengthName(): void
    {
        $analysis = new StatementAnalysis(
            kind: StatementKind::Select,
            span: new Span(0, 30),
            scopes: [
                new QueryScope(1, null, QueryScopeKind::Root, new Span(0, 30)),
                new QueryScope(2, 1, QueryScopeKind::CommonTable, new Span(14, 22), ''),
            ],
        );

        BindingVerifier::verifyScopes($analysis);

        self::assertSame('', $analysis->scopes[1]->label);
    }

    public function testVerifyWriteTargetsRejectsCteTarget(): void
    {
        $table = new TableReference(
            span: new Span(7, 12),
            name: new QualifiedName(null, 'users'),
            alias: null,
            resolution: TableResolutionKind::CommonTable,
            scopeId: 1,
        );
        $analysis = new StatementAnalysis(
            kind: StatementKind::Update,
            span: new Span(0, 20),
            writeTargets: [new WriteTarget(new Span(0, 20), WriteKind::Update, $table)],
        );

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('MySQL write target resolved to a CTE');

        BindingVerifier::verifyWriteTargets($analysis);
    }

    public function testVerifyCstAccountabilityRejectsDroppedCte(): void
    {
        $stmt = (new Semantics())->analyze('WITH c AS (SELECT 1 AS x) SELECT x FROM c');
        $analysis = new StatementAnalysis(kind: StatementKind::Select, span: new Span(0, 41));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('MySQL CTE binding mismatch');

        BindingVerifier::verifyCstAccountability($stmt->tree(), $analysis);
    }

    public function testVerifyTableFactorsRejectsUnboundFromTable(): void
    {
        $stmt = (new Semantics('5.6.51'))->inspect('SELECT 1 FROM users');
        $analysis = new StatementAnalysis(kind: StatementKind::Select, span: new Span(0, 19));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('MySQL table in a FROM or JOIN item was not bound: users');

        BindingVerifier::verifyTableFactors($stmt->tree(), $analysis);
    }

    public function testVerifyTableFactorsAcceptsBoundFromTables(): void
    {
        $stmt = (new Semantics('5.6.51'))->inspect('SELECT 1 FROM users u JOIN (SELECT 1 FROM orders) d ON 1 = 1');

        BindingVerifier::verifyTableFactors($stmt->tree(), new StatementAnalysis(kind: StatementKind::Select, span: new Span(0, 61), tableReferences: $stmt->tableReferences()));

        self::assertCount(2, $stmt->tableReferences());
    }

    public function testFactorTablesCollectsOnlyFromAndJoinTables(): void
    {
        $tree = (new Semantics())->inspect('INSERT INTO t (a) SELECT a FROM s JOIN u ON 1 = 1')->tree();

        self::assertSame(['s', 'u'], array_map(static fn ($n) => trim($n->toString()), BindingVerifier::factorTables($tree)));
    }

    #[TestWith([DiagnosticCode::NonUpdatableTarget, 'The target table c of the UPDATE is not updatable.'])]
    #[TestWith([DiagnosticCode::UnknownDeleteTarget, "Unknown table 'x' in MULTI DELETE."])]
    #[TestWith([DiagnosticCode::DuplicateAlias, "Not unique table/alias: 't'."])]
    public function testReportsRejectedTargetAnswersFromDiagnostics(DiagnosticCode $code, string $message): void
    {
        $reported = new StatementAnalysis(
            kind: StatementKind::Delete,
            span: new Span(0, 20),
            diagnostics: [new Diagnostic($code, $message, new Span(0, 1), DiagnosticSeverity::Error)],
        );

        self::assertTrue(BindingVerifier::reportsRejectedTarget($reported));
        self::assertFalse(BindingVerifier::reportsRejectedTarget(new StatementAnalysis(kind: StatementKind::Update, span: new Span(0, 20))));
    }

    public function testVerifyCstAccountabilityAcceptsDmlWhoseOnlyTargetIsNotUpdatable(): void
    {
        $semantics = new Semantics('8.0.44');
        $ddl = $semantics->analyze('CREATE TABLE users (id INT, name VARCHAR(10))');

        $update = $semantics->inspect("WITH c AS (SELECT id, name FROM users) UPDATE c SET name = 'x'", [$ddl]);

        self::assertSame([DiagnosticCode::NonUpdatableTarget], array_map(static fn (Diagnostic $diagnostic): DiagnosticCode => $diagnostic->code, $update->diagnostics()));
        self::assertSame([], $update->writeClauses());
    }

    public function testVerifyCstAccountabilityAcceptsDeleteWhoseOnlyTargetNamesNoTableOfItsFromClause(): void
    {
        $semantics = new Semantics('8.0.44');
        $ddl = $semantics->analyze('CREATE TABLE other (id INT)');

        $delete = $semantics->inspect('DELETE x FROM other', [$ddl]);

        self::assertSame([DiagnosticCode::UnknownDeleteTarget], array_map(static fn (Diagnostic $diagnostic): DiagnosticCode => $diagnostic->code, $delete->diagnostics()));
        self::assertSame([], $delete->writeClauses());
    }
}
