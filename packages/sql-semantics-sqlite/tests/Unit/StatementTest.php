<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Platform\Sqlite\Contract\AnalysisContext;
use SqlSemantics\Platform\Sqlite\Contract\GrammarRelease;
use SqlSemantics\Platform\Sqlite\Contract\LanguageProfile;
use SqlSemantics\Platform\Sqlite\Lowering\Analyzer;
use SqlSemantics\Platform\Sqlite\Lowering\Binder\CteBinder;
use SqlSemantics\Platform\Sqlite\Lowering\Binder\DdlBinder;
use SqlSemantics\Platform\Sqlite\Lowering\Binder\DmlBinder;
use SqlSemantics\Platform\Sqlite\Lowering\Binder\DmlClauseBinder;
use SqlSemantics\Platform\Sqlite\Lowering\Binder\ExprBinder;
use SqlSemantics\Platform\Sqlite\Lowering\Binder\FromBinder;
use SqlSemantics\Platform\Sqlite\Lowering\Binder\SchemaTables;
use SqlSemantics\Platform\Sqlite\Lowering\Binder\Scope;
use SqlSemantics\Platform\Sqlite\Lowering\Binder\SelectBinder;
use SqlSemantics\Platform\Sqlite\Lowering\Binder\TableBodyChecker;
use SqlSemantics\Platform\Sqlite\Lowering\Binder\TableConstraintBinder;
use SqlSemantics\Platform\Sqlite\Lowering\Binder\TableDefinitionBinder;
use SqlSemantics\Platform\Sqlite\Lowering\Binder\VisibleRelation;
use SqlSemantics\Platform\Sqlite\Lowering\BindingVerifier;
use SqlSemantics\Platform\Sqlite\Lowering\NameCodec;
use SqlSemantics\Platform\Sqlite\Lowering\ProductionLedger;
use SqlSemantics\Platform\Sqlite\Lowering\Productions;
use SqlSemantics\Platform\Sqlite\Lowering\StatementAnalysisBuilder;
use SqlSemantics\Platform\Sqlite\Lowering\TypeMapper;
use SqlSemantics\Platform\Sqlite\Platform;
use SqlSemantics\Platform\Sqlite\Semantics;
use SqlSemantics\Platform\Sqlite\Statement;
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
#[UsesClass(FromBinder::class)]
#[UsesClass(SchemaTables::class)]
#[UsesClass(Scope::class)]
#[UsesClass(SelectBinder::class)]
#[UsesClass(TableBodyChecker::class)]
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

    public function testFieldsSpanOnlyTheirOwnSelectItems(): void
    {
        $s = new Semantics();
        $ctx = $s->context([$s->analyze('CREATE TABLE users (id INTEGER, name TEXT)')]);
        $sql = 'SELECT id, name AS n, id + 1 FROM users';
        $returning = 'DELETE FROM users RETURNING id, name AS n, id + 1';

        $spans = static fn (string $text): array => array_map(
            static fn ($field): string => $field->span->slice($text),
            $s->analyze($text, $ctx)->fields(),
        );

        self::assertSame(['id', 'name AS n', 'id + 1'], $spans($sql));
        self::assertSame(['id', 'name AS n', 'id + 1'], $spans($returning));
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

    public function testScopesReturnsQueryScopes(): void
    {
        $semantics = new Semantics();
        $users = $semantics->analyze('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT)');
        $stmt = $semantics->analyze('WITH c AS (SELECT id FROM users) SELECT c.id FROM c', [$users]);

        self::assertCount(2, $stmt->scopes());
    }

    public function testWithClausesReturnsWithHeaderMetadata(): void
    {
        $semantics = new Semantics();
        $users = $semantics->analyze('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT)');
        $stmt = $semantics->analyze('WITH c AS (SELECT id FROM users) SELECT c.id FROM c', [$users]);

        self::assertCount(1, $stmt->withClauses());
    }

    public function testWithClausesListOnlyTheirOwnCtesWhenBodiesNestWithClauses(): void
    {
        $semantics = new Semantics();
        $select = $semantics->analyze('WITH c AS (SELECT 1 FROM (WITH d AS (SELECT 3) SELECT * FROM d) AS x), e AS (SELECT 4) SELECT * FROM c, e');
        $insert = $semantics->analyze('WITH c AS (WITH d AS (SELECT 3) SELECT * FROM d) INSERT INTO t SELECT * FROM c');

        self::assertSame(
            [['d'], ['c', 'e']],
            array_map(static fn ($clause): array => array_map(static fn ($cte): string => $cte->name, $clause->ctes), $select->withClauses()),
        );
        self::assertSame(
            [['d'], ['c']],
            array_map(static fn ($clause): array => array_map(static fn ($cte): string => $cte->name, $clause->ctes), $insert->withClauses()),
        );
    }

    public function testWriteClausesReturnsStructuredDmlClause(): void
    {
        $semantics = new Semantics();
        $users = $semantics->analyze('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT)');
        $stmt = $semantics->analyze('DELETE FROM users WHERE id = 1', [$users]);

        self::assertCount(1, $stmt->writeClauses());
    }
}
