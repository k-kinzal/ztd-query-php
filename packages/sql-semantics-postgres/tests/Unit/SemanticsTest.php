<?php

declare(strict_types=1);

namespace Tests\Unit;

use Fuzz\Target\RoundTripTarget;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Binding\ColumnResolutionKind;
use SqlSemantics\Binding\QueryScopeKind;
use SqlSemantics\Binding\TableResolutionKind;
use SqlSemantics\Binding\WriteKind;
use SqlSemantics\Clause\DeleteClause;
use SqlSemantics\Clause\InsertClause;
use SqlSemantics\Clause\InsertSourceKind;
use SqlSemantics\Clause\MergeActionKind;
use SqlSemantics\Clause\MergeClause;
use SqlSemantics\Clause\UpdateClause;
use SqlSemantics\Clause\UpsertAction;
use SqlSemantics\Diagnostic\DiagnosticCode;
use SqlSemantics\Platform\PostgreSql\Contract\AnalysisContext;
use SqlSemantics\Platform\PostgreSql\Contract\GrammarRelease;
use SqlSemantics\Platform\PostgreSql\Contract\LanguageProfile;
use SqlSemantics\Platform\PostgreSql\Contract\SemanticException;
use SqlSemantics\Platform\PostgreSql\Contract\Splitter;
use SqlSemantics\Platform\PostgreSql\Lowering\Analyzer;
use SqlSemantics\Platform\PostgreSql\Lowering\Binder\CteBinder;
use SqlSemantics\Platform\PostgreSql\Lowering\Binder\DdlBinder;
use SqlSemantics\Platform\PostgreSql\Lowering\Binder\DmlBinder;
use SqlSemantics\Platform\PostgreSql\Lowering\Binder\DmlClauseBinder;
use SqlSemantics\Platform\PostgreSql\Lowering\Binder\ExprBinder;
use SqlSemantics\Platform\PostgreSql\Lowering\Binder\ExprClauseBinder;
use SqlSemantics\Platform\PostgreSql\Lowering\Binder\FromBinder;
use SqlSemantics\Platform\PostgreSql\Lowering\Binder\FunctionCallBinder;
use SqlSemantics\Platform\PostgreSql\Lowering\Binder\JoinCoalescer;
use SqlSemantics\Platform\PostgreSql\Lowering\Binder\MergeClauseBinder;
use SqlSemantics\Platform\PostgreSql\Lowering\Binder\Scope;
use SqlSemantics\Platform\PostgreSql\Lowering\Binder\SelectBinder;
use SqlSemantics\Platform\PostgreSql\Lowering\Binder\TableConstraintBinder;
use SqlSemantics\Platform\PostgreSql\Lowering\Binder\TableDefinitionBinder;
use SqlSemantics\Platform\PostgreSql\Lowering\Binder\VisibleRelation;
use SqlSemantics\Platform\PostgreSql\Lowering\BindingVerifier;
use SqlSemantics\Platform\PostgreSql\Lowering\ConstraintTiming;
use SqlSemantics\Platform\PostgreSql\Lowering\NameCodec;
use SqlSemantics\Platform\PostgreSql\Lowering\ProductionLedger;
use SqlSemantics\Platform\PostgreSql\Lowering\Productions;
use SqlSemantics\Platform\PostgreSql\Lowering\StatementAnalysisBuilder;
use SqlSemantics\Platform\PostgreSql\Lowering\TypeMapper;
use SqlSemantics\Platform\PostgreSql\Platform;
use SqlSemantics\Platform\PostgreSql\Semantics;
use SqlSemantics\Platform\PostgreSql\Statement;
use SqlSemantics\Schema\GeneratedStorage;
use SqlSemantics\Schema\ReferentialAction;
use SqlSemantics\Schema\SchemaEffectKind;
use SqlSemantics\StatementKind;

#[CoversClass(Semantics::class)]
#[UsesClass(AnalysisContext::class)]
#[UsesClass(GrammarRelease::class)]
#[UsesClass(LanguageProfile::class)]
#[UsesClass(Splitter::class)]
#[UsesClass(Analyzer::class)]
#[UsesClass(CteBinder::class)]
#[UsesClass(DdlBinder::class)]
#[UsesClass(DmlBinder::class)]
#[UsesClass(DmlClauseBinder::class)]
#[UsesClass(ExprBinder::class)]
#[UsesClass(ExprClauseBinder::class)]
#[UsesClass(FromBinder::class)]
#[UsesClass(JoinCoalescer::class)]
#[UsesClass(MergeClauseBinder::class)]
#[UsesClass(Scope::class)]
#[UsesClass(SelectBinder::class)]
#[UsesClass(TableConstraintBinder::class)]
#[UsesClass(TableDefinitionBinder::class)]
#[UsesClass(VisibleRelation::class)]
#[UsesClass(BindingVerifier::class)]
#[UsesClass(ConstraintTiming::class)]
#[UsesClass(NameCodec::class)]
#[UsesClass(ProductionLedger::class)]
#[UsesClass(Productions::class)]
#[UsesClass(StatementAnalysisBuilder::class)]
#[UsesClass(TypeMapper::class)]
#[UsesClass(Platform::class)]
#[UsesClass(Statement::class)]
#[UsesClass(SemanticException::class)]
#[UsesClass(FunctionCallBinder::class)]
final class SemanticsTest extends TestCase
{
    public function testProfileReturnsLanguageProfile(): void
    {
        $semantics = new Semantics('pg-16.6');

        self::assertSame('pg-16.6', $semantics->profile()->grammar->value);
    }

    #[TestWith(['CREATE TABLE copy (LIKE items INCLUDING ALL)'])]
    #[TestWith(['CREATE TABLE part PARTITION OF items FOR VALUES IN (1)'])]
    #[TestWith(['CREATE TABLE child (extra int) INHERITS (items)'])]
    public function testCreateTableRecordsTheTablesItTakesColumnsFrom(string $sql): void
    {
        $semantics = new Semantics();
        $items = $semantics->analyze('CREATE TABLE items (id int)');

        $statement = $semantics->inspect($sql, [$items]);
        $missing = $semantics->inspect(str_replace('items', 'nope', $sql), [$items]);

        self::assertSame(['items'], array_map(static fn ($reference): string => $reference->name->name, $statement->tableReferences()));
        self::assertSame(TableResolutionKind::Declared, $statement->tableReferences()[0]->resolution);
        self::assertFalse($statement->declarations()[0]->complete);
        self::assertSame(DiagnosticCode::UnknownTable, $missing->diagnostics()[0]->code ?? null);
    }

    public function testConflictTargetPredicateReadsOnlyTheTargetTable(): void
    {
        $semantics = new Semantics();
        $items = $semantics->analyze('CREATE TABLE items (id int, label text)');

        $target = $semantics->inspect("INSERT INTO items VALUES (1, 'a') ON CONFLICT (id) WHERE label = 'x' DO NOTHING", [$items]);
        $update = $semantics->inspect("INSERT INTO items VALUES (1, 'a') ON CONFLICT (id) WHERE label = 'x' DO UPDATE SET label = 'b' WHERE label = 'y'", [$items]);

        self::assertSame([], $target->diagnostics());
        self::assertSame([DiagnosticCode::AmbiguousColumn], array_map(static fn ($diagnostic): DiagnosticCode => $diagnostic->code, $update->diagnostics()));
    }

    public function testConflictUpdateRecordsEachColumnReferenceOnce(): void
    {
        $semantics = new Semantics();
        $items = $semantics->analyze('CREATE TABLE items (id int, value int, label text)');
        $sql = 'INSERT INTO items VALUES (1, 2, 3) ON CONFLICT (id) DO UPDATE SET label = excluded.label, value = excluded.value, id = excluded.id';

        $references = array_map(
            static fn ($column): string => $column->span->slice($sql),
            $semantics->inspect($sql, [$items])->columnReferences(),
        );

        self::assertSame(['label', 'excluded.label', 'value', 'excluded.value', 'id', 'excluded.id'], $references);
    }

    public function testMergeUpdateRecordsEachColumnReferenceOnce(): void
    {
        $semantics = new Semantics();
        $items = $semantics->analyze('CREATE TABLE items (id int, value int, label text)');
        $sql = 'MERGE INTO items t USING items s ON t.id = s.id WHEN MATCHED THEN UPDATE SET label = s.label, value = s.value';

        $references = array_map(
            static fn ($column): string => $column->span->slice($sql),
            $semantics->inspect($sql, [$items])->columnReferences(),
        );

        self::assertSame(['t.id', 's.id', 'label', 's.label', 'value', 's.value'], $references);
    }

    #[TestWith(['CREATE TABLE t (id int, PRIMARY KEY (missing))'])]
    #[TestWith(['CREATE TABLE t (id int, UNIQUE (id, missing))'])]
    #[TestWith(['CREATE TABLE t (id int, FOREIGN KEY (missing) REFERENCES t (id))'])]
    public function testCreateTableRefusesKeysOnUndeclaredColumns(string $sql): void
    {
        $statement = (new Semantics())->inspect($sql);

        self::assertSame([DiagnosticCode::UnknownColumn], array_map(static fn ($diagnostic): DiagnosticCode => $diagnostic->code, $statement->diagnostics()));
        self::assertSame([], (new Semantics())->inspect('CREATE TABLE t (id int, PRIMARY KEY (id), UNIQUE (id))')->diagnostics());
    }

    public function testCreateIndexWithoutANameRecordsTheIndexedTable(): void
    {
        $statement = (new Semantics(grammarVersion: 'pg-17.2'))->inspect('CREATE INDEX ON users USING btree (email)');

        self::assertSame(StatementKind::CreateIndex, $statement->kind());
        self::assertSame('users', $statement->schemaEffects()[0]->target->name);
        self::assertNull($statement->schemaEffects()[0]->index);
    }

    public function testContextReturnsEmptyContext(): void
    {
        $context = (new Semantics())->context();

        self::assertSame([], $context->catalog->tables);
        self::assertSame('public', $context->catalog->defaultSchema);
    }

    public function testApplyUpdatesContextFromDdl(): void
    {
        $semantics = new Semantics();
        $op = $semantics->analyze('CREATE TABLE users (id INT PRIMARY KEY, name TEXT NOT NULL)');
        $ctx = $semantics->apply($op, $semantics->context());

        self::assertCount(1, $ctx->catalog->tables);
        self::assertSame('users', $ctx->catalog->tables[0]->name->name);
    }

    public function testAnalyzeBindsSelectJoinCteAndSystemColumns(): void
    {
        $semantics = new Semantics();
        $ctx = $semantics->context();
        $ctx = $semantics->apply($semantics->analyze('CREATE TABLE users (id INT PRIMARY KEY, name TEXT NOT NULL)'), $ctx);
        $ctx = $semantics->apply($semantics->analyze('CREATE TABLE posts (id INT PRIMARY KEY, user_id INT, title TEXT)'), $ctx);

        $sql = 'WITH active AS (SELECT id, name FROM users) SELECT a.id, a.name, p.title, p.ctid FROM active a LEFT JOIN posts p ON a.id = p.user_id';
        $stmt = $semantics->analyze($sql, $ctx);

        self::assertSame($sql, $stmt->toString());
        self::assertSame(StatementKind::Select, $stmt->kind());
        self::assertFalse($stmt->hasErrors());
        self::assertCount(1, $stmt->ctes());
        self::assertCount(3, $stmt->tableReferences());
        self::assertSame(TableResolutionKind::Declared, $stmt->tableReferences()[0]->resolution);
        self::assertSame(TableResolutionKind::CommonTable, $stmt->tableReferences()[1]->resolution);
        self::assertSame(TableResolutionKind::Declared, $stmt->tableReferences()[2]->resolution);
        self::assertNotNull($stmt->shape());
        self::assertSame(['id', 'name', 'title', 'ctid'], array_map(static fn ($f): ?string => $f->name, $stmt->fields()));
        self::assertSame(ColumnResolutionKind::Implicit, $stmt->columnReferences()[7]->resolution);
    }

    public function testAnalyzeThrowsSemanticExceptionOnUnknownTable(): void
    {
        $semantics = new Semantics();

        $this->expectException(SemanticException::class);
        $semantics->analyze('SELECT id FROM ghost', []);
    }

    public function testInspectReturnsDiagnosticsWithoutThrowing(): void
    {
        $semantics = new Semantics();
        $op = $semantics->inspect('SELECT id FROM ghost', []);

        self::assertTrue($op->hasErrors());
        self::assertSame(DiagnosticCode::UnknownTable, $op->diagnostics()[0]->code);
    }

    public function testAnalyzeAllEvolvesSchemaAcrossStatements(): void
    {
        $semantics = new Semantics();
        $ops = $semantics->analyzeAll(
            "CREATE TABLE items (id INT PRIMARY KEY, label TEXT); INSERT INTO items (id, label) VALUES (1, 'a') RETURNING id; SELECT id, label FROM items;",
        );

        self::assertCount(3, $ops);
        self::assertSame(SchemaEffectKind::CreateTable, $ops[0]->schemaEffects()[0]->kind);
        self::assertSame(WriteKind::Insert, $ops[1]->writeTargets()[0]->kind);
        $shape1 = $ops[1]->shape();
        self::assertNotNull($shape1);
        self::assertSame(['id'], array_map(static fn ($f): ?string => $f->name, $shape1->fields));
        $shape2 = $ops[2]->shape();
        self::assertNotNull($shape2);
        self::assertSame(['id', 'label'], array_map(static fn ($f): ?string => $f->name, $shape2->fields));
    }

    public function testSplitSeparatesMultipleStatements(): void
    {
        $parts = (new Semantics())->split('SELECT 1; SELECT 2;');

        self::assertSame(['SELECT 1;', ' SELECT 2;'], $parts);
    }

    public function testScopedShadowingAndDataModifyingCtesWithoutTree(): void
    {
        $semantics = new Semantics();
        $users = $semantics->analyze('CREATE TABLE users (id INT PRIMARY KEY, name TEXT NOT NULL)');
        $orders = $semantics->analyze('CREATE TABLE orders (id INT PRIMARY KEY, user_id INT, status TEXT)');
        $sql = "WITH moved AS (DELETE FROM orders WHERE status = 'old' RETURNING id, user_id) SELECT u.name, m.id FROM users u JOIN moved m ON u.id = m.user_id WHERE EXISTS (SELECT 1 FROM orders o WHERE o.user_id = u.id)";
        $stmt = $semantics->analyze($sql, [$users, $orders]);

        self::assertSame(StatementKind::Select, $stmt->kind());
        self::assertCount(1, $stmt->withClauses());
        self::assertStringStartsWith('WITH moved AS', $stmt->withClauses()[0]->span->slice($sql));
        self::assertCount(1, $stmt->ctes());
        self::assertSame(StatementKind::Delete, $stmt->ctes()[0]->bodyKind);
        self::assertCount(1, $stmt->writeClauses());
        self::assertInstanceOf(DeleteClause::class, $stmt->writeClauses()[0]);
        self::assertSame("status = 'old'", $stmt->writeClauses()[0]->whereSpan?->slice($sql));
        self::assertSame('id, user_id', $stmt->writeClauses()[0]->returningSpan?->slice($sql));

        $scopeKinds = array_map(static fn ($s): QueryScopeKind => $s->kind, $stmt->scopes());
        self::assertContains(QueryScopeKind::Root, $scopeKinds);
        self::assertContains(QueryScopeKind::CommonTable, $scopeKinds);
        self::assertContains(QueryScopeKind::Subquery, $scopeKinds);

        $declaredRefs = array_values(array_filter(
            $stmt->tableReferences(),
            static fn ($r): bool => $r->resolution === TableResolutionKind::Declared,
        ));
        self::assertCount(3, $declaredRefs);
        self::assertNotNull($declaredRefs[0]->scopeId);
        self::assertNotNull($declaredRefs[1]->scopeId);
        self::assertNotNull($declaredRefs[2]->scopeId);
        self::assertNotSame($declaredRefs[0]->scopeId, $declaredRefs[1]->scopeId);
        self::assertNotSame($declaredRefs[1]->scopeId, $declaredRefs[2]->scopeId);
    }

    public function testDmlClausesSupportRewriteWithoutTree(): void
    {
        $semantics = new Semantics();
        $users = $semantics->analyze('CREATE TABLE users (id INT PRIMARY KEY, name TEXT, score INT)');
        $staging = $semantics->analyze('CREATE TABLE staging (id INT PRIMARY KEY, name TEXT, score INT, deleted BOOLEAN)');

        $insertSql = "INSERT INTO users (id, name, score) VALUES (1, 'a', 10) ON CONFLICT (id) DO UPDATE SET name = EXCLUDED.name RETURNING id, name";
        $insertStmt = $semantics->analyze($insertSql, [$users, $staging]);
        self::assertCount(1, $insertStmt->writeClauses());
        self::assertInstanceOf(InsertClause::class, $insertStmt->writeClauses()[0]);
        self::assertSame(InsertSourceKind::Values, $insertStmt->writeClauses()[0]->sourceKind);
        self::assertSame('10', $insertStmt->writeClauses()[0]->valueRows[0]->valueSpans[2]->slice($insertSql));
        self::assertSame(UpsertAction::DoUpdate, $insertStmt->writeClauses()[0]->upsert?->action);
        self::assertSame('EXCLUDED.name', $insertStmt->writeClauses()[0]->upsert->assignments[0]->valueSpan->slice($insertSql));
        self::assertSame('id, name', $insertStmt->writeClauses()[0]->returningSpan?->slice($insertSql));

        $updateSql = 'UPDATE users u SET (name, score) = (s.name, s.score) FROM staging s WHERE u.id = s.id RETURNING u.id';
        $updateStmt = $semantics->analyze($updateSql, [$users, $staging]);
        self::assertInstanceOf(UpdateClause::class, $updateStmt->writeClauses()[0]);
        self::assertCount(2, $updateStmt->writeClauses()[0]->assignments);
        self::assertSame('staging s', $updateStmt->writeClauses()[0]->fromSpan?->slice($updateSql));
        self::assertSame('u.id = s.id', $updateStmt->writeClauses()[0]->whereSpan?->slice($updateSql));

        $deleteSql = 'DELETE FROM users u USING staging s WHERE u.id = s.id AND s.deleted RETURNING u.id';
        $deleteStmt = $semantics->analyze($deleteSql, [$users, $staging]);
        self::assertInstanceOf(DeleteClause::class, $deleteStmt->writeClauses()[0]);
        self::assertSame('staging s', $deleteStmt->writeClauses()[0]->fromSpan?->slice($deleteSql));
        self::assertSame('u.id = s.id AND s.deleted', $deleteStmt->writeClauses()[0]->whereSpan?->slice($deleteSql));

        $mergeSql = 'MERGE INTO users u USING staging s ON u.id = s.id WHEN MATCHED AND s.deleted THEN DELETE WHEN MATCHED THEN UPDATE SET name = s.name WHEN NOT MATCHED THEN INSERT (id, name, score) VALUES (s.id, s.name, s.score) RETURNING u.id';
        $mergeStmt = $semantics->analyze($mergeSql, [$users, $staging]);
        self::assertInstanceOf(MergeClause::class, $mergeStmt->writeClauses()[0]);
        self::assertSame('u.id = s.id', $mergeStmt->writeClauses()[0]->onSpan->slice($mergeSql));
        self::assertCount(3, $mergeStmt->writeClauses()[0]->whenClauses);
        self::assertSame(MergeActionKind::Delete, $mergeStmt->writeClauses()[0]->whenClauses[0]->action);
        self::assertSame(MergeActionKind::Update, $mergeStmt->writeClauses()[0]->whenClauses[1]->action);
        self::assertSame(MergeActionKind::Insert, $mergeStmt->writeClauses()[0]->whenClauses[2]->action);
        self::assertSame('u.id', $mergeStmt->writeClauses()[0]->returningSpan?->slice($mergeSql));
    }

    public function testRichDdlSchemaAndIndexMetadataWithoutTree(): void
    {
        $semantics = new Semantics();
        $users = $semantics->analyze('CREATE TABLE users (id BIGSERIAL PRIMARY KEY, email VARCHAR(120) NOT NULL UNIQUE)');
        $orders = $semantics->analyze(
            'CREATE TABLE orders (id INT GENERATED ALWAYS AS IDENTITY PRIMARY KEY, user_id INT NOT NULL REFERENCES users (id) ON DELETE CASCADE, total NUMERIC(10, 2) NOT NULL DEFAULT 0.00 CHECK (total >= 0), tax NUMERIC(10, 2) GENERATED ALWAYS AS (total * 0.1) STORED)',
            [$users],
        );
        $index = $semantics->analyze(
            'CREATE UNIQUE INDEX idx_orders_user_active ON orders (user_id) WHERE total > 0',
            [$users, $orders],
        );

        $usersTable = $users->schemaEffects()[0]->declaration;
        self::assertNotNull($usersTable);
        self::assertTrue($usersTable->columns[0]->autoIncrement);
        self::assertSame(120, $usersTable->columns[1]->type->length);
        self::assertCount(1, $usersTable->uniqueConstraints);

        $ordersTable = $orders->schemaEffects()[0]->declaration;
        self::assertNotNull($ordersTable);
        self::assertSame(['id'], $ordersTable->primaryKey);
        self::assertTrue($ordersTable->columns[0]->autoIncrement);
        self::assertCount(1, $ordersTable->foreignKeys);
        self::assertSame(ReferentialAction::Cascade, $ordersTable->foreignKeys[0]->onDelete);
        self::assertSame(10, $ordersTable->columns[2]->type->precision);
        self::assertSame(2, $ordersTable->columns[2]->type->scale);
        self::assertSame('0.00', $ordersTable->columns[2]->defaultExpression);
        self::assertCount(1, $ordersTable->checkConstraints);
        self::assertSame('total >= 0', $ordersTable->checkConstraints[0]->expression);
        self::assertTrue($ordersTable->columns[3]->generated);
        self::assertSame('total * 0.1', $ordersTable->columns[3]->generatedExpression);
        self::assertSame(GeneratedStorage::Stored, $ordersTable->columns[3]->generatedStorage);

        $indexDecl = $index->schemaEffects()[0]->index;
        self::assertNotNull($indexDecl);
        self::assertTrue($indexDecl->unique);
        self::assertSame(['user_id'], $indexDecl->columns);
        self::assertSame('total > 0', $indexDecl->whereExpression);
    }

    public function testUsingAndNaturalJoinCoalesceColumnsInPostgresOrder(): void
    {
        $semantics = new Semantics();
        $a = $semantics->analyze('CREATE TABLE a (x INT, id INT PRIMARY KEY)');
        $b = $semantics->analyze('CREATE TABLE b (id INT PRIMARY KEY, y INT)');

        $usingStmt = $semantics->analyze('SELECT * FROM a JOIN b USING (id)', [$a, $b]);
        self::assertSame(['id', 'x', 'y'], array_map(static fn ($f): ?string => $f->name, $usingStmt->fields()));

        $naturalStmt = $semantics->analyze('SELECT id, x, y FROM a NATURAL JOIN b', [$a, $b]);
        self::assertSame(['id', 'x', 'y'], array_map(static fn ($f): ?string => $f->name, $naturalStmt->fields()));

        $usingAlias = $semantics->analyze('SELECT u.id, a.id AS aid, b.id AS bid FROM a JOIN b USING (id) AS u', [$a, $b]);
        self::assertSame(['id', 'aid', 'bid'], array_map(static fn ($f): ?string => $f->name, $usingAlias->fields()));
    }

    public function testGeneratedColumnWriteDiagnostics(): void
    {
        $semantics = new Semantics();
        $t = $semantics->analyze('CREATE TABLE users (id INT PRIMARY KEY, name TEXT, gen TEXT GENERATED ALWAYS AS (upper(name)) STORED)');

        $upd = $semantics->inspect("UPDATE users SET gen = 'x'", [$t]);
        self::assertSame([DiagnosticCode::GeneratedColumnWrite], array_map(static fn ($d): DiagnosticCode => $d->code, $upd->diagnostics()));

        $insBad = $semantics->inspect("INSERT INTO users (id, name, gen) VALUES (1, 'a', 'x')", [$t]);
        self::assertSame([DiagnosticCode::GeneratedColumnWrite], array_map(static fn ($d): DiagnosticCode => $d->code, $insBad->diagnostics()));

        $insDefault = $semantics->analyze("INSERT INTO users (id, name, gen) VALUES (1, 'a', DEFAULT)", [$t]);
        self::assertSame([], $insDefault->diagnostics());
    }

    public function testRecursiveCteForwardReferenceAndScopeLabelsAndSpans(): void
    {
        $semantics = new Semantics();
        $u = $semantics->analyze('CREATE TABLE users (id INT PRIMARY KEY, name TEXT)');

        $recSql = 'WITH RECURSIVE a AS (SELECT x FROM b), b AS (SELECT 1 AS x) SELECT x FROM a';
        $recStmt = $semantics->analyze($recSql, [$u]);
        self::assertSame(['x'], array_map(static fn ($f): ?string => $f->name, $recStmt->fields()));
        $cteScopes = array_values(array_filter($recStmt->scopes(), static fn ($sc): bool => $sc->kind === QueryScopeKind::CommonTable));
        self::assertSame(['a', 'b'], array_map(static fn ($sc): ?string => $sc->label, $cteScopes));
        self::assertSame('SELECT x FROM b', $cteScopes[0]->span->slice($recSql));

        $derivedSql = 'SELECT * FROM (SELECT id FROM users) sub';
        $derivedStmt = $semantics->analyze($derivedSql, [$u]);
        $derivedScopes = array_values(array_filter($derivedStmt->scopes(), static fn ($sc): bool => $sc->kind === QueryScopeKind::DerivedTable));
        self::assertCount(1, $derivedScopes);
        self::assertSame('sub', $derivedScopes[0]->label);
        self::assertSame('SELECT id FROM users', $derivedScopes[0]->span->slice($derivedSql));
    }

    public function testNonLateralDerivedTableRejectsSiblingReferenceWhileLateralAllowsIt(): void
    {
        $semantics = new Semantics();
        $u = $semantics->analyze('CREATE TABLE users (id INT PRIMARY KEY, name TEXT)');

        $bad = $semantics->inspect('SELECT * FROM users u, (SELECT u.id) d', [$u]);
        self::assertNotSame([], $bad->diagnostics());

        $ok = $semantics->analyze('SELECT * FROM users u, LATERAL (SELECT u.id) d', [$u]);
        self::assertSame(['id', 'name', 'id'], array_map(static fn ($f): ?string => $f->name, $ok->fields()));
    }

    public function testIdentifierTruncationAndUnicodeEscapeIdentifiers(): void
    {
        $semantics = new Semantics();
        $prefix = str_repeat('t', 63);
        $ddl = $semantics->analyze("CREATE TABLE {$prefix}aaa (id INT PRIMARY KEY)");
        $sel = $semantics->analyze("SELECT id FROM {$prefix}bbb", [$ddl]);
        self::assertSame(['id'], array_map(static fn ($f): ?string => $f->name, $sel->fields()));

        $uniDdl = $semantics->analyze('CREATE TABLE data (id INT PRIMARY KEY)');
        $uniSel = $semantics->analyze('SELECT id FROM U&"d\\0061t\\0061"', [$uniDdl]);
        self::assertSame(['id'], array_map(static fn ($f): ?string => $f->name, $uniSel->fields()));
    }

    public function testDropSequenceAndAlterRenameConstraintClassification(): void
    {
        $semantics = new Semantics();
        $u = $semantics->analyze('CREATE TABLE users (id INT PRIMARY KEY, name TEXT)');

        $dropSeq = $semantics->analyze('DROP SEQUENCE users_id_seq', [$u]);
        self::assertSame(StatementKind::Ddl, $dropSeq->kind());
        self::assertSame([], $dropSeq->schemaEffects());

        $renameConstraint = $semantics->analyze('ALTER TABLE users RENAME CONSTRAINT users_pkey TO pk_users', [$u]);
        self::assertCount(1, $renameConstraint->schemaEffects());
        self::assertSame([], $renameConstraint->schemaEffects()[0]->renamedColumns);
    }

    #[TestWith(['17.2', 'pg-17.2'])]
    #[TestWith(['pg-16.6', 'pg-16.6'])]
    #[TestWith(['16.6', 'pg-16.6'])]
    public function testProfileAcceptsVersionWithOrWithoutTagPrefix(string $version, string $grammar): void
    {
        self::assertSame($grammar, (new Semantics($version))->profile()->grammar->value);
    }

    public function testSchemaQualifiedColumnReferencesNameOnlyUnaliasedTablesOfThatSchema(): void
    {
        $semantics = new Semantics();
        $users = $semantics->analyze('CREATE TABLE users (id INT PRIMARY KEY)');

        self::assertSame([], $semantics->analyze('SELECT public.users.id FROM users', [$users])->diagnostics());
        self::assertSame([], $semantics->analyze('SELECT public.users.id FROM public.users', [$users])->diagnostics());
        $other = $semantics->inspect('SELECT other.users.id FROM users', [$users]);
        self::assertSame(['Unknown table qualifier "other.users"'], array_map(static fn ($d): string => $d->message, $other->diagnostics()));
        $aliased = $semantics->inspect('SELECT public.u.id FROM users u', [$users]);
        self::assertSame([DiagnosticCode::UnknownTable], array_map(static fn ($d): DiagnosticCode => $d->code, $aliased->diagnostics()));
        $cte = $semantics->inspect('WITH c AS (SELECT 1 AS a) SELECT public.c.a FROM c', [$users]);
        self::assertSame([DiagnosticCode::UnknownTable], array_map(static fn ($d): DiagnosticCode => $d->code, $cte->diagnostics()));
    }

    #[TestWith(['CREATE TABLE bad (id INT, ID INT)', 'Column "id" specified more than once'])]
    #[TestWith(['CREATE TABLE bad AS SELECT 1 AS a, 2 AS a', 'Column "a" specified more than once'])]
    #[TestWith(['CREATE VIEW v AS SELECT 1, 2', 'Column "?column?" specified more than once'])]
    #[TestWith(['CREATE MATERIALIZED VIEW v (a, a) AS SELECT 1, 2', 'Column "a" specified more than once'])]
    #[TestWith(['INSERT INTO users (id, "id") VALUES (1, 2)', 'Column "id" specified more than once'])]
    #[TestWith(["UPDATE users SET name = 'a', name = 'b'", 'Multiple assignments to same column "name"'])]
    #[TestWith(['UPDATE users SET (id, id) = (1, 2)', 'Multiple assignments to same column "id"'])]
    #[TestWith(["INSERT INTO users (id) VALUES (1) ON CONFLICT (id) DO UPDATE SET name = 'a', name = 'b'", 'Multiple assignments to same column "name"'])]
    public function testDuplicateColumnDiagnostics(string $sql, string $message): void
    {
        $semantics = new Semantics();
        $users = $semantics->analyze('CREATE TABLE users (id INT PRIMARY KEY, name TEXT)');

        $stmt = $semantics->inspect($sql, [$users]);

        self::assertSame([$message], array_map(static fn ($d): string => $d->message, $stmt->diagnostics()));
        self::assertSame(DiagnosticCode::DuplicateColumn, $stmt->diagnostics()[0]->code);
        self::assertSame([], $semantics->analyze('CREATE TABLE ok ("A" INT, a INT)')->diagnostics());
        self::assertSame([], $semantics->analyze('SELECT * FROM (SELECT 1 AS a, 2 AS a) d')->diagnostics());
    }

    public function testCreateTableBindsReferencesChecksAndGeneratedColumns(): void
    {
        $semantics = new Semantics();
        $users = $semantics->analyze('CREATE TABLE users (id INT PRIMARY KEY)');

        $child = $semantics->analyze('CREATE TABLE child (id INT, uid INT REFERENCES users (id), g INT GENERATED ALWAYS AS (id * 2) STORED, CHECK (id > 0))', [$users]);
        $missing = $semantics->inspect('CREATE TABLE child (uid INT REFERENCES nosuch (id), CHECK (other > 0))', [$users]);

        self::assertSame(['users'], array_map(static fn ($t): string => $t->name->name, $child->tableReferences()));
        self::assertSame(['id', 'id'], array_map(static fn ($c): string => $c->name, $child->columnReferences()));
        self::assertSame([DiagnosticCode::UnknownTable, DiagnosticCode::UnknownColumn], array_map(static fn ($d): DiagnosticCode => $d->code, $missing->diagnostics()));
    }

    public function testMaterializedViewTakesItsColumnList(): void
    {
        $view = (new Semantics())->analyze('CREATE MATERIALIZED VIEW v (x, y) AS SELECT 1, 2');

        self::assertSame(['x', 'y'], array_map(static fn ($c): string => $c->name, $view->declarations()[0]->columns));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function providerRoundTrips(): array
    {
        return [
            '#631' => ['CREATE UNLOGGED MATERIALIZED VIEW VALUES ( VALUES ) USING VALUES WITH ( _sqlfaker_identifier = _sqlfaker_identifier ( 2147483648 ) ) AS TABLE _sqlfaker_identifier'],
            '#660' => ['CREATE TEMPORARY TABLE _sqlfaker_identifier ( "a" ) USING _sqlfaker_identifier WITH ( _sqlfaker_identifier = _sf ( 2147483648 ) ) AS TABLE _sqlfaker_identifier'],
            '#674' => ['CREATE UNLOGGED MATERIALIZED VIEW _sqlfaker_identifier ( _sqlfaker_identifier ) WITH ( _sqlfaker_identifier = _sqlfaker_identifier ( DEFAULT ) ) AS TABLE _sqlfaker_identifier'],
            '#704' => ["CREATE UNLOGGED MATERIALIZED VIEW ABORT USING _sqlfaker_identifier WITH ( XMLATTRIBUTES = 'text' , _sqlfaker_identifier = _sqlfaker_identifier ( DEFAULT ) , _sqlfaker_identifier , _sqlfaker_identifier , _sqlfaker_identifier , _sqlfaker_identifier , _sqlfaker_identifier ) AS TABLE _sqlfaker_identifier"],
            '#721' => ['CREATE TEMPORARY TABLE BETWEEN ( _sqlfaker_identifier ) WITH ( _sqlfaker_identifier = _sqlfaker_identifier ( _sqlfaker_identifier ) ) AS TABLE _sqlfaker_identifier'],
            '#736' => ['CREATE UNLOGGED RECURSIVE VIEW ATTACH ( ABORT ) WITH ( _sqlfaker_identifier = DECIMAL ( _sqlfaker_identifier SIMILAR TO .5 ESCAPE DEFAULT ) ) AS TABLE _sqlfaker_identifier'],
            '#754' => ['CREATE TEMPORARY TABLE _sqlfaker_identifier ( _sqlfaker_identifier ) USING _sqlfaker_identifier WITH ( _sqlfaker_identifier = _sqlfaker_identifier ( _sqlfaker_identifier ) [ ] [ ] ) AS TABLE _sqlfaker_identifier'],
            '#769' => ["CREATE TEMP TABLE IF NOT EXISTS _sqlfaker_identifier ( _sqlfaker_identifier ) USING _sqlfaker_identifier WITH ( ROW . ROW = BIT VARYING ( _sqlfaker_identifier :: INT ARRAY ) ) AS EXECUTE \"aZaaaaa'Z00000000000000aaaaaaaaaaaaaaaaaaaaaaaaaaa\""],
            '#786' => ['CREATE TEMPORARY TABLE IF NOT EXISTS CHECKPOINT ( _sqlfaker_identifier ) USING _sqlfaker_identifier WITH ( _sqlfaker_identifier = BIT ( DEFAULT ) ) AS TABLE _sqlfaker_identifier'],
            '#795' => ['CREATE TEMPORARY TABLE _sqlfaker_identifier ( _sfaaaaaaaaaaaEEEaaCaaaaaaaaaaa6666daaaaaaaa ) USING BETWEEN WITH ( _sqlfaker_identifier = _sqlfaker_identifier ( $1 BETWEEN ASYMMETRIC XMLPI AND ( ( DEFAULT IS NOT NULL ) IN ( DEFAULT ) ) , DEFAULT , DEFAULT ) ) AS TABLE _sqlfaker_identifier'],
            '#805' => ['CREATE TEMPORARY TABLE BIGINT ( _sqlfaker_identifier ) USING _sqlfaker_identifier WITH ( _sqlfaker_identifier = _sqlfaker_identifier ( ( ( ( ( ( ( ( ( 2147483648 BETWEEN SYMMETRIC 2147483648 AND DEFAULT ) BETWEEN SYMMETRIC 2147483648 AND DEFAULT ) BETWEEN SYMMETRIC 2147483648 AND DEFAULT ) BETWEEN SYMMETRIC 2147483648 AND DEFAULT ) BETWEEN SYMMETRIC 2147483648 AND DEFAULT ) BETWEEN SYMMETRIC 2147483648 AND DEFAULT ) BETWEEN SYMMETRIC 2147483648 AND DEFAULT ) BETWEEN SYMMETRIC 2147483648 AND DEFAULT ) BETWEEN SYMMETRIC 2147483648 AND DEFAULT ) ) AS TABLE _sqlfaker_identifier'],
            '#816' => ['CREATE UNLOGGED MATERIALIZED VIEW _sqlfaker_identifier ( _sqlfaker_identifier ) USING _sqlfaker_identifier WITH ( LOCK = _sqlfaker_identifier ( DEFAULT ) ) AS TABLE _sqlfaker_identifier'],
            '#829' => ['CREATE TEMP TABLE IF NOT EXISTS JSON_SERIALIZE . _sqlfaker_identifier . _sqlfaker_identifier USING _sqlfaker_identifier WITH ( _sqlfaker_identifier = _sqlfaker_identifier ( _sqlfaker_identifier ) ) AS EXECUTE "猫猫猫猫`a猫aZZaZZéa`Zaaaaaaaaaa"'],
            '#840' => ['CREATE TEMPORARY TABLE _sqlfaker_identifier WITH ( _sqlfaker_identifier = _sqlfaker_identifier ( ( ( ROW ( ) ) NOT ILIKE ( DEFAULT IS NOT NULL ) ESCAPE DEFAULT ) NOT ILIKE DEFAULT ESCAPE DEFAULT ) , _sqlfaker_identifier , _sqlfaker_identifier , _sqlfaker_identifier , _sqlfaker_identifier , _sqlfaker_identifier , _sqlfaker_identifier , _sqlfaker_identifier , "            aaaaaaaaaaa00aaaZaa" , _sqlfaker_identifier , _sqlfaker_identifier , _sqlfaker_identifier , _sqlfaker_identifier ) AS TABLE _sqlfaker_identifier'],
            '#851' => ['CREATE TEMPORARY VIEW _sqlfaker_identifier ( _sf ) WITH ( _sqlfaker_identifier = SETOF _sqlfaker_identifier ( DEFAULT ) ) AS TABLE _sqlfaker_identifier'],
            '#862' => ['CREATE TEMPORARY TABLE SET ( "a" ) USING _sqlfaker_identifier WITH ( FILTER = _sqlfaker_identifier ( _sqlfaker_identifier ) ) AS TABLE _sqlfaker_identifier'],
            '#876' => ['CREATE TEMPORARY TABLE _sqlfaker_identifier USING _sqlfaker_identifier WITH ( _sqlfaker_identifier = _sqlfaker_identifier ( ( 2147483648 <> DEFAULT ) <> DEFAULT ) , _sqlfaker_identifier ) AS TABLE _sqlfaker_identifier'],
            '#889' => ['CREATE TEMPORARY TABLE _sqlfaker_identifier WITH ( _sqlfaker_identifier , _sqlfaker_identifier = _sqlfaker_identifier ( ( ( ( ( ( ( ( DEFAULT NOT BETWEEN 2147483648 AND DEFAULT ) NOT BETWEEN 2147483648 AND DEFAULT ) NOT BETWEEN 2147483648 AND DEFAULT ) NOT BETWEEN 2147483648 AND DEFAULT ) NOT BETWEEN 2147483648 AND DEFAULT ) NOT BETWEEN 2147483648 AND DEFAULT ) NOT BETWEEN 77076000106000003099999999000000000000000 AND DEFAULT ) NOT BETWEEN 1e2 AND DEFAULT ) , _sqlfaker_identifier , _sqlfaker_identifier ) AS TABLE _sqlfaker_identifier'],
            '#903' => ['EXPLAIN ANALYZE VERBOSE CREATE TEMPORARY TABLE _sqlfaker_identifier ( _sqlfaker_identifier ) USING _sqlfaker_identifier WITH ( SEARCH = _sqlfaker_identifier ( _sqlfaker_identifier ) ) AS TABLE _sqlfaker_identifier'],
            '#910' => ['CREATE TEMPORARY TABLE BIGINT USING _sqlfaker_identifier WITH ( _sqlfaker_identifier = _sqlfaker_identifier ( DEFAULT ) ) AS TABLE _sqlfaker_identifier'],
            '#921' => ['CREATE TEMPORARY TABLE BETWEEN ( _sqlfaker_identifier ) USING _sqlfaker_identifier WITH ( _sqlfaker_identifier = _sqlfaker_identifier ( DEFAULT ) ) AS TABLE _sqlfaker_identifier'],
            '#929' => ['CREATE OR REPLACE LOCAL TEMP RECURSIVE VIEW TEMPLATE . _sqlfaker_identifier ( ABORT ) WITH ( _sqlfaker_identifier = 1 , _sqlfaker_identifier = _sqlfaker_identifier ( DEFAULT ) , _sqlfaker_identifier , _sqlfaker_identifier , _sqlfaker_identifier ) AS TABLE "aaaaaaaaaa Zaa   a0a      aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa"'],
            '#940' => ['CREATE UNLOGGED MATERIALIZED VIEW IF NOT EXISTS BETWEEN USING _sqlfaker_identifier WITH ( _sf = SETOF _sqlfaker_identifier ( ( ( ( ( ( SELECT ALL ) ) ) ) / DEFAULT ) / DEFAULT ) ) AS TABLE _sqlfaker_identifier'],
            '#951' => ['CREATE UNLOGGED MATERIALIZED VIEW _sf ( _sf ) WITH ( _sqlfaker_identifier = _sqlfaker_identifier ( DEFAULT ) ) AS TABLE _sqlfaker_identifier'],
            '#964' => ['CREATE TEMPORARY TABLE _sqlfaker_identifier WITH ( _sf = _sqlfaker_identifier ( _sqlfaker_identifier ) ) AS TABLE _sqlfaker_identifier'],
            '#975' => ['CREATE OR REPLACE TEMPORARY RECURSIVE VIEW INOUT ( _sqlfaker_identifier ) WITH ( ILIKE = - 2147483648 , _sqlfaker_identifier . _sqlfaker_identifier , RIGHT = " a0  ""  \\Za  aZa""aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa" ( DEFAULT ) , _sqlfaker_identifier , _sf ) AS TABLE " "'],
            '#988' => ['CREATE TEMPORARY TABLE BIGINT ( _sqlfaker_identifier ) USING _sqlfaker_identifier WITH ( _sqlfaker_identifier = _sqlfaker_identifier ( _sqlfaker_identifier ) [ ] [ ] ) AS TABLE _sqlfaker_identifier'],
            '#1002' => ['CREATE UNLOGGED MATERIALIZED VIEW IF NOT EXISTS VALUES ( VALUES ) USING VALUES WITH ( _sqlfaker_identifier = _sqlfaker_identifier ( _sqlfaker_identifier . _sqlfaker_identifier ) [ ] ) AS TABLE _sqlfaker_identifier'],
            '#1012' => ['CREATE TEMPORARY TABLE _sqlfaker_identifier ( _sqlfaker_identifier ) USING _sqlfaker_identifier WITH ( AUTHORIZATION . AUTHORIZATION = BIT VARYING ( ( ( ( ( ( ( ( _sqlfaker_identifier COLLATE _sqlfaker_identifier ) COLLATE _sqlfaker_identifier ) COLLATE _sqlfaker_identifier ) COLLATE _sqlfaker_identifier ) NOT BETWEEN SYMMETRIC .5 AND DEFAULT ) COLLATE _sqlfaker_identifier ) COLLATE _sqlfaker_identifier ) NOT SIMILAR TO DEFAULT ) ) AS TABLE _sf'],
            '#1022' => ['CREATE LOCAL TEMP TABLE IF NOT EXISTS BIGINT ( _sqlfaker_identifier ) USING RANGE WITH ( _sqlfaker_identifier = ABORT ( 2147483648 ) ) AS TABLE _sqlfaker_identifier'],
            '#1036' => ['CREATE TEMPORARY TABLE OPTION ( _sqlfaker_identifier ) USING MAPPING WITH ( AUTHORIZATION . AUTHORIZATION = BIT VARYING ( ( _sqlfaker_identifier COLLATE _sfUakkN9kkkkkkkkkkkkkkkkkkJkk9kkkkaaaaaaaa ) COLLATE _sqlfaker_identifier , DEFAULT , DEFAULT ) ) AS TABLE _sqlfaker_identifier'],
            '#1046' => ['CREATE OR REPLACE TEMPORARY RECURSIVE VIEW _sqlfaker_identifier . _sqlfaker_identifier ( _sqlfaker_identifier ) WITH ( _sqlfaker_identifier = _sqlfaker_identifier ( ( ( ( ( _sqlfaker_identifier . BETWEEN . * ) NOT IN ( DEFAULT ) ) NOT IN ( DEFAULT ) ) NOT IN ( DEFAULT ) ) NOT IN ( DEFAULT ) ) ) AS TABLE _sf'],
            '#1059' => ['CREATE LOCAL TEMP TABLE IF NOT EXISTS "a" ( JSON_SERIALIZE ) WITH ( _sqlfaker_identifier = _sqlfaker_identifier ( _sqlfaker_identifier :: INT ARRAY ) ) AS TABLE _sqlfaker_identifier'],
            '#1070' => ['CREATE OR REPLACE TEMPORARY RECURSIVE VIEW _sqlfaker_identifier . _sqlfaker_identifier ( "a" ) WITH ( _sqlfaker_identifier = SETOF INT ARRAY [ 7362 ] , ILIKE . AUTHORIZATION , _sqlfaker_identifier = _sqlfaker_identifier ( DEFAULT COLLATE _sfqQaaeafaVVaaaa7a ) ) AS TABLE _sf'],
            '#1082' => ['CREATE OR REPLACE TEMPORARY RECURSIVE VIEW _sqlfaker_identifier . _sqlfaker_identifier ( _sqlfaker_identifier ) WITH ( ILIKE = NATIONAL CHARACTER ARRAY [ 1 ] , BETWEEN = SETOF _sqlfaker_identifier ( DEFAULT ) , _sqlfaker_identifier ) AS TABLE " `a猫aaaaaaa aaa  a  a     a00aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa"'],
            '#1095' => ['CREATE TEMPORARY TABLE _sqlfaker_identifier WITH ( "aa" = "aa" ( _sf ) [ ] [ ] [ ] [ 1 ] [ ] [ ] [ ] [ ] [ ] [ 1 ] [ ] [ ] [ ] [ ] ) AS EXECUTE _sqlfaker_identifier'],
            '#1108' => ['CREATE UNLOGGED MATERIALIZED VIEW VALUES USING VALUES WITH ( SET = _sqlfaker_identifier ( DEFAULT ) ) AS TABLE _sqlfaker_identifier'],
            '#1120' => ['CREATE OR REPLACE RULE _sqlfaker_identifier AS ON SELECT TO _sf WHERE TIMESTAMP DO ( TABLE _sqlfaker_identifier ; ; ; ; ; ; ; ; ; ; ; ; ; ; )'],
            '#1133' => ['CREATE TEMPORARY TABLE _sqlfaker_identifier ( _sqlfaker_identifier , _sqlfaker_identifier ) USING _sfay WITH ( SEARCH = """" ( ( _sqlfaker_identifier ^ DEFAULT ) ^ DEFAULT ) ) AS TABLE _sqlfaker_identifier'],
            '#1144' => ['CREATE OR REPLACE TEMPORARY RECURSIVE VIEW _sqlfaker_identifier . _sqlfaker_identifier ( _sqlfaker_identifier ) WITH ( _sqlfaker_identifier = ABORT ( ROW ( ) ) [ ] [ ] [ ] [ ] [ ] [ ] [ ] [ ] [ ] [ ] ) AS TABLE _sf'],
            '#1158' => ["CREATE TEMP TABLE IF NOT EXISTS OVERLAY . _sqlfaker_identifier ( _sqlfaker_identifier ) USING _sqlfaker_identifier WITH ( _sqlfaker_identifier = SETOF _sqlfaker_identifier ( _sf ) ARRAY ) ON COMMIT DROP TABLESPACE _sf AS EXECUTE \"猫aaaaaa'Za aaa aaaé'Zaaaaa'\""],
            '#1170' => ['CREATE TEMPORARY TABLE FLOAT ( FLOAT ) USING FLOAT WITH ( BINARY . ABORT = _sqlfaker_identifier ( DEFAULT ) , _sqlfaker_identifier , _sqlfaker_identifier , _sqlfaker_identifier , _sqlfaker_identifier , _sqlfaker_identifier , _sqlfaker_identifier , _sqlfaker_identifier ) AS TABLE _sqlfaker_identifier'],
            '#1183' => ['CREATE OR REPLACE RULE BETWEEN AS ON SELECT TO _sqlfaker_identifier DO ALSO ( ; TABLE _sqlfaker_identifier )'],
            '#1202' => ['CREATE UNLOGGED MATERIALIZED VIEW LEAST ( BETWEEN ) USING _sqlfaker_identifier WITH ( _sqlfaker_identifier = _sqlfaker_identifier . XMLFOREST ( ( DEFAULT IS UNKNOWN ) IS UNKNOWN ) ) AS TABLE _sqlfaker_identifier'],
            '#1225' => ['CREATE TEMPORARY TABLE _sqlfaker_identifier USING BETWEEN WITH ( AUTHORIZATION = _sqlfaker_identifier ( 1 NOT LIKE _sqlfaker_identifier ESCAPE DEFAULT ) ) AS TABLE _sqlfaker_identifier'],
            '#1238' => ['CREATE TEMPORARY TABLE BIGINT USING _sqlfaker_identifier WITH ( OUTER = MATCHED ( _sqlfaker_identifier . * ) ) AS TABLE _sqlfaker_identifier'],
            '#1250' => ['CREATE TEMPORARY TABLE _sqlfaker_identifier ( _sqlfaker_identifier ) USING _sqlfaker_identifier WITH ( _sqlfaker_identifier = _sqlfaker_identifier ( DEFAULT ) ) AS TABLE _sqlfaker_identifier'],
            '#1266' => ['CREATE UNLOGGED MATERIALIZED VIEW TARGET ( _sqlfaker_identifier ) USING _sqlfaker_identifier WITH ( _sqlfaker_identifier = _sqlfaker_identifier ( _sqlfaker_identifier ) [ ] [ ] [ ] [ ] [ ] [ ] [ ] ) AS TABLE _sqlfaker_identifier'],
            '#1280' => ['CREATE UNLOGGED MATERIALIZED VIEW VALUES ( _sqlfaker_identifier ) USING _sqlfaker_identifier WITH ( TABLESPACE = SETOF _sqlfaker_identifier ( DEFAULT ) ARRAY [ 1 ] ) AS TABLE _sqlfaker_identifier'],
            '#1295' => ['CREATE UNLOGGED MATERIALIZED VIEW VALUES ( VALUES ) USING VALUES WITH ( BIGINT = BIT ( DEFAULT ) ) AS TABLE _sqlfaker_identifier'],
            '#1312' => ['CREATE TEMPORARY TABLE _sqlfaker_identifier ( _sf ) USING _sqlfaker_identifier WITH ( _sqlfaker_identifier = 1 , _sqlfaker_identifier = AUTHORIZATION ( 2147483648 ) ) AS TABLE _sqlfaker_identifier'],
            '#1326' => ['CREATE UNLOGGED MATERIALIZED VIEW VALUES ( VALUES ) USING XMLFOREST WITH ( GLOBAL = _sqlfaker_identifier ( _sqlfaker_identifier ) [ ] [ ] [ ] [ ] [ ] [ ] ) AS TABLE _sqlfaker_identifier'],
            '#1342' => ['CREATE SCHEMA _sqlfaker_identifier AUTHORIZATION _sqlfaker_identifier CREATE OR REPLACE RECURSIVE VIEW DECIMAL . _sqlfaker_identifier ( _sqlfaker_identifier ) WITH ( _sqlfaker_identifier = _sqlfaker_identifier ( DEFAULT ) ) AS TABLE _sqlfaker_identifier CREATE SEQUENCE _sqlfaker_identifier CREATE SEQUENCE _sqlfaker_identifier CREATE SEQUENCE _sqlfaker_identifier CREATE SEQUENCE _sqlfaker_identifier CREATE SEQUENCE _sqlfaker_identifier CREATE SEQUENCE _sqlfaker_identifier CREATE SEQUENCE _sqlfaker_identifier'],
            '#1356' => ['CREATE OR REPLACE TEMPORARY RECURSIVE VIEW BETWEEN ( _sqlfaker_identifier ) WITH ( "a" = _sqlfaker_identifier ( _sqlfaker_identifier , DEFAULT , DEFAULT ) , _sqlfaker_identifier , _sqlfaker_identifier , _sqlfaker_identifier , _sqlfaker_identifier , _sqlfaker_identifier ) AS TABLE "a"'],
            '#1372' => ['CREATE RULE BIGINT AS ON SELECT TO FIRST WHERE _sqlfaker_identifier DO INSTEAD ( SELECT ALL _sqlfaker_identifier AS ABORT ; )'],
            '#1388' => ['CREATE TEMPORARY TABLE SYSTEM ( SYSTEM ) USING SYSTEM WITH ( _sqlfaker_identifier = _sqlfaker_identifier ( DEFAULT ) , _sqlfaker_identifier ) AS TABLE _sqlfaker_identifier'],
            '#1404' => ['CREATE OR REPLACE RECURSIVE VIEW _sqlfaker_identifier ( _sqlfaker_identifier ) WITH ( _sqlfaker_identifier = _sqlfaker_identifier ( DEFAULT ) , " a猫aZaaZaZZZaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa" , _sqlfaker_identifier , _sqlfaker_identifier , _sqlfaker_identifier ) AS TABLE "`"'],
            '#1435' => ['CREATE TEMPORARY TABLE "a" ( _sqlfaker_identifier ) USING _sqlfaker_identifier WITH ( _sqlfaker_identifier = _sqlfaker_identifier ( _sqlfaker_identifier ) ) AS TABLE _sf'],
            '#1451' => ['CREATE TEMPORARY TABLE SAVEPOINT ( _sqlfaker_identifier ) WITH ( SAVEPOINT . _sqlfaker_identifier = _sqlfaker_identifier ( _sqlfaker_identifier ) ) AS TABLE _sqlfaker_identifier'],
            '#1465' => ['CREATE TEMPORARY TABLE _sqlfaker_identifier ( _sqlfaker_identifier ) USING _sqlfaker_identifier WITH ( _sqlfaker_identifier = _sqlfaker_identifier ( _sqlfaker_identifier ) [ ] [ ] [ ] [ ] [ ] [ ] [ ] [ ] [ ] [ ] [ ] ) AS TABLE _sf'],
            '#1481' => ['CREATE RULE CHARACTER AS ON INSERT TO BETWEEN WHERE $1 DO ( SELECT ALL 2147483648 AS _sqlfaker_identifier FROM _sqlfaker_identifier ; ; ; ; ; )'],
            '#1497' => ['CREATE OR REPLACE RULE _sqlfaker_identifier AS ON SELECT TO _sqlfaker_identifier WHERE XMLPI DO ( TABLE _sqlfaker_identifier FOR READ ONLY ; ; ; ; ; ; ; ; ; ; ; ; ; ; )'],
        ];
    }

    #[DataProvider('providerRoundTrips')]
    public function testRoundTripHoldsForStatementsTheFuzzerReported(string $sql): void
    {
        $semantics = new Semantics(grammarVersion: 'pg-17.2');

        (new RoundTripTarget($semantics, 'pg-17.2'))->verify($sql, '');

        self::assertSame($sql, $semantics->inspect($sql)->toString());
    }
}
