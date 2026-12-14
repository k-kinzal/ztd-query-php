<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Platform\PostgreSql\Contract\AnalysisContext;
use SqlSemantics\Platform\PostgreSql\Contract\GrammarRelease;
use SqlSemantics\Platform\PostgreSql\Contract\LanguageProfile;
use SqlSemantics\Platform\PostgreSql\Lowering\Analyzer;
use SqlSemantics\Platform\PostgreSql\Lowering\Binder\CteBinder;
use SqlSemantics\Platform\PostgreSql\Lowering\Binder\DdlBinder;
use SqlSemantics\Platform\PostgreSql\Lowering\Binder\DmlBinder;
use SqlSemantics\Platform\PostgreSql\Lowering\Binder\DmlClauseBinder;
use SqlSemantics\Platform\PostgreSql\Lowering\Binder\ExprBinder;
use SqlSemantics\Platform\PostgreSql\Lowering\Binder\ExprClauseBinder;
use SqlSemantics\Platform\PostgreSql\Lowering\Binder\FromBinder;
use SqlSemantics\Platform\PostgreSql\Lowering\Binder\Scope;
use SqlSemantics\Platform\PostgreSql\Lowering\Binder\SelectBinder;
use SqlSemantics\Platform\PostgreSql\Lowering\Binder\TableConstraintBinder;
use SqlSemantics\Platform\PostgreSql\Lowering\Binder\TableDefinitionBinder;
use SqlSemantics\Platform\PostgreSql\Lowering\Binder\VisibleRelation;
use SqlSemantics\Platform\PostgreSql\Lowering\BindingVerifier;
use SqlSemantics\Platform\PostgreSql\Lowering\NameCodec;
use SqlSemantics\Platform\PostgreSql\Lowering\ProductionLedger;
use SqlSemantics\Platform\PostgreSql\Lowering\Productions;
use SqlSemantics\Platform\PostgreSql\Lowering\StatementAnalysisBuilder;
use SqlSemantics\Platform\PostgreSql\Lowering\TypeMapper;
use SqlSemantics\Platform\PostgreSql\Platform;
use SqlSemantics\Platform\PostgreSql\Semantics;
use SqlSemantics\Platform\PostgreSql\Statement;
use SqlSemantics\Span;
use SqlSemantics\StatementKind;

#[CoversClass(Statement::class)]
#[UsesClass(AnalysisContext::class)]
#[UsesClass(GrammarRelease::class)]
#[UsesClass(LanguageProfile::class)]
#[UsesClass(Analyzer::class)]
#[UsesClass(CteBinder::class)]
#[UsesClass(DdlBinder::class)]
#[UsesClass(DmlBinder::class)]
#[UsesClass(DmlClauseBinder::class)]
#[UsesClass(ExprBinder::class)]
#[UsesClass(ExprClauseBinder::class)]
#[UsesClass(FromBinder::class)]
#[UsesClass(Scope::class)]
#[UsesClass(SelectBinder::class)]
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
final class StatementTest extends TestCase
{
    public function testToStringPreservesSourceSql(): void
    {
        $stmt = (new Semantics())->analyze('select   1 as one');

        self::assertSame('select   1 as one', $stmt->toString());
    }

    public function testTreeReturnsRootCstNode(): void
    {
        $stmt = (new Semantics())->analyze('SELECT 1');

        self::assertSame('SELECT 1', $stmt->tree()->toString());
    }

    public function testProfileReturnsLanguageProfile(): void
    {
        $semantics = new Semantics();
        $stmt = $semantics->analyze('SELECT 1');

        self::assertSame($semantics->profile()->grammar, $stmt->profile()->grammar);
    }

    public function testKindReturnsStatementKind(): void
    {
        $stmt = (new Semantics())->analyze('SELECT 1');

        self::assertSame(StatementKind::Select, $stmt->kind());
    }

    public function testSpanReturnsStatementSpan(): void
    {
        $stmt = (new Semantics())->analyze('SELECT 1');

        self::assertSame(0, $stmt->span()->start);
        self::assertGreaterThan(0, $stmt->span()->end);
    }

    public function testShapeReturnsRowShape(): void
    {
        $stmt = (new Semantics())->analyze('SELECT 1 AS one, 2 AS two');

        self::assertNotNull($stmt->shape());
    }

    public function testFieldsReturnsOutputFields(): void
    {
        $stmt = (new Semantics())->analyze('SELECT 1 AS one, 2 AS two');

        self::assertCount(2, $stmt->fields());
    }

    public function testFieldLooksUpOutputColumnByName(): void
    {
        $stmt = (new Semantics())->analyze('SELECT 1 AS one, 2 AS two');

        self::assertSame('one', $stmt->field('one')?->name);
    }

    public function testDeclarationsReturnsDdlDeclarations(): void
    {
        $stmt = (new Semantics())->analyze('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT)');

        self::assertCount(1, $stmt->declarations());
    }

    public function testSchemaEffectsReturnsDdlEffects(): void
    {
        $stmt = (new Semantics())->analyze('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT)');

        self::assertCount(1, $stmt->schemaEffects());
    }

    public function testCtesReturnsCommonTableExpressions(): void
    {
        $semantics = new Semantics();
        $users = $semantics->analyze('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT)');
        $stmt = $semantics->analyze('WITH c AS (SELECT id FROM users) SELECT c.id FROM c', [$users]);

        self::assertCount(1, $stmt->ctes());
    }

    public function testTableReferencesReturnsAllTableReferences(): void
    {
        $semantics = new Semantics();
        $users = $semantics->analyze('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT)');
        $stmt = $semantics->analyze('WITH c AS (SELECT id FROM users) SELECT c.id FROM c', [$users]);

        self::assertCount(2, $stmt->tableReferences());
    }

    public function testColumnReferencesReturnsAllColumnReferences(): void
    {
        $semantics = new Semantics();
        $users = $semantics->analyze('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT)');
        $stmt = $semantics->analyze('WITH c AS (SELECT id FROM users) SELECT c.id FROM c', [$users]);

        self::assertCount(2, $stmt->columnReferences());
    }

    public function testExternalTableReferencesExcludesCtes(): void
    {
        $semantics = new Semantics();
        $users = $semantics->analyze('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT)');
        $stmt = $semantics->analyze('WITH c AS (SELECT id FROM users) SELECT c.id FROM c', [$users]);

        self::assertCount(1, $stmt->externalTableReferences());
    }

    public function testTableReferencesInFiltersBySpan(): void
    {
        $semantics = new Semantics();
        $users = $semantics->analyze('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT)');
        $stmt = $semantics->analyze('WITH c AS (SELECT id FROM users) SELECT c.id FROM c', [$users]);

        self::assertCount(2, $stmt->tableReferencesIn(new Span(0, 100)));
    }

    public function testColumnReferencesInFiltersBySpan(): void
    {
        $semantics = new Semantics();
        $users = $semantics->analyze('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT)');
        $stmt = $semantics->analyze('WITH c AS (SELECT id FROM users) SELECT c.id FROM c', [$users]);

        self::assertCount(2, $stmt->columnReferencesIn(new Span(0, 100)));
    }

    public function testWriteTargetsExposeDmlTarget(): void
    {
        $semantics = new Semantics();
        $users = $semantics->analyze('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT)');
        $stmt = $semantics->analyze('DELETE FROM users WHERE id = 1', [$users]);

        self::assertCount(1, $stmt->writeTargets());
    }

    public function testParametersExposePlaceholders(): void
    {
        $semantics = new Semantics();
        $users = $semantics->analyze('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT)');
        $stmt = $semantics->analyze('SELECT id FROM users WHERE id = 1', [$users]);

        self::assertSame([], $stmt->parameters());
    }

    public function testDiagnosticsReturnsSemanticDiagnostics(): void
    {
        $semantics = new Semantics();
        $users = $semantics->analyze('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT)');
        $stmt = $semantics->inspect('SELECT missing_col FROM users', [$users]);

        self::assertCount(1, $stmt->diagnostics());
    }

    public function testHasErrorsReportsDiagnosticSeverity(): void
    {
        $semantics = new Semantics();
        $users = $semantics->analyze('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT)');
        $stmt = $semantics->inspect('SELECT missing_col FROM users', [$users]);

        self::assertTrue($stmt->hasErrors());
    }

    public function testScopesReturnsHierarchicalQueryScopes(): void
    {
        $semantics = new Semantics();
        $users = $semantics->analyze('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT)');
        $stmt = $semantics->analyze('WITH c AS (SELECT id FROM users) SELECT id FROM c', [$users]);

        self::assertCount(2, $stmt->scopes());
    }

    public function testWithClausesReturnsWithClauseMetadata(): void
    {
        $semantics = new Semantics();
        $users = $semantics->analyze('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT)');
        $stmt = $semantics->analyze('WITH c AS (SELECT id FROM users) SELECT id FROM c', [$users]);

        self::assertCount(1, $stmt->withClauses());
    }

    public function testWriteClausesReturnsStructuredDmlClauses(): void
    {
        $semantics = new Semantics();
        $users = $semantics->analyze('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT)');
        $stmt = $semantics->analyze('DELETE FROM users WHERE id = 1', [$users]);

        self::assertCount(1, $stmt->writeClauses());
    }
}
