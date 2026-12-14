<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Binding\QueryScopeKind;
use SqlSemantics\Clause\DeleteClause;
use SqlSemantics\Clause\InsertClause;
use SqlSemantics\Clause\InsertSourceKind;
use SqlSemantics\Clause\UpdateClause;
use SqlSemantics\Clause\UpsertAction;
use SqlSemantics\Diagnostic\DiagnosticCode;
use SqlSemantics\Diagnostic\DiagnosticSeverity;
use SqlSemantics\Platform\MySql\Contract\AnalysisContext;
use SqlSemantics\Platform\MySql\Contract\GrammarRelease;
use SqlSemantics\Platform\MySql\Contract\LanguageProfile;
use SqlSemantics\Platform\MySql\Contract\LexicalSettings;
use SqlSemantics\Platform\MySql\Contract\ParameterStyle;
use SqlSemantics\Platform\MySql\Contract\SearchPath;
use SqlSemantics\Platform\MySql\Contract\Splitter;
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
use SqlSemantics\Platform\MySql\Mode;
use SqlSemantics\Platform\MySql\Platform;
use SqlSemantics\Platform\MySql\Semantics;
use SqlSemantics\Platform\MySql\Statement;
use SqlSemantics\Schema\GeneratedStorage;
use SqlSemantics\Schema\ReferentialAction;
use SqlSemantics\StatementKind;

#[CoversClass(Semantics::class)]
#[UsesClass(AnalysisContext::class)]
#[UsesClass(GrammarRelease::class)]
#[UsesClass(LanguageProfile::class)]
#[UsesClass(LexicalSettings::class)]
#[UsesClass(SearchPath::class)]
#[UsesClass(Splitter::class)]
#[UsesClass(Analyzer::class)]
#[UsesClass(CteBinder::class)]
#[UsesClass(DdlBinder::class)]
#[UsesClass(ColumnAttributes::class)]
#[UsesClass(KeyColumnBinder::class)]
#[UsesClass(DmlBinder::class)]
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
#[UsesClass(Statement::class)]
#[UsesClass(Mode::class)]
#[UsesClass(\SqlSemantics\Platform\MySql\Lowering\Binder\Dml\DeleteTargets::class)]
final class SemanticsTest extends TestCase
{
    public function testProfileReflectsVersionAndMode(): void
    {
        $semantics = new Semantics('8.4.7', Mode::fromString('ANSI_QUOTES'));

        self::assertTrue($semantics->profile()->lexical->ansiQuotes);
    }

    public function testContextUsesCurrentDatabaseByDefault(): void
    {
        $semantics = new Semantics('8.4.7');

        self::assertSame('(current)', $semantics->context()->catalog->defaultSchema);
    }

    public function testAnalyzeBindsColumnsAndParameters(): void
    {
        $semantics = new Semantics('8.0.44');
        $ddl = $semantics->analyze('CREATE TABLE users (id INT PRIMARY KEY, name VARCHAR(64) NOT NULL)');
        $ctx = $semantics->context()->withTables(...$ddl->declarations());

        $op = $semantics->analyze('SELECT u.id, u.name FROM users u WHERE u.id = ?', $ctx);

        self::assertFalse($op->hasErrors());
        self::assertCount(2, $op->fields());
        self::assertCount(1, $op->parameters());
    }

    public function testInspectReturnsStatementWithoutThrowing(): void
    {
        $semantics = new Semantics('8.0.44');
        $ddl = $semantics->analyze('CREATE TABLE users (id INT PRIMARY KEY, name VARCHAR(64) NOT NULL)');
        $ctx = $semantics->context()->withTables(...$ddl->declarations());

        $op = $semantics->inspect('SELECT u.id, u.name FROM users u WHERE u.id = ?', $ctx);

        self::assertCount(1, $op->parameters());
        self::assertSame('users', $op->tableReferences()[0]->name->name);
    }

    public function testSplitBreaksScriptIntoStatements(): void
    {
        $semantics = new Semantics('8.0.44');
        $statements = $semantics->split('SELECT 1; SELECT 2');

        self::assertCount(2, $statements);
        self::assertSame('SELECT 1;', $statements[0]);
        self::assertSame(' SELECT 2', $statements[1]);
    }

    public function testApplyUpdatesContextImmutably(): void
    {
        $semantics = new Semantics('8.0.44');
        $base = $semantics->context([]);
        $create = $semantics->analyze('CREATE TABLE users (id INT PRIMARY KEY, name VARCHAR(64))');
        $afterCreate = $semantics->apply($create, $base);

        self::assertCount(0, $base->catalog->tables);
        self::assertCount(1, $afterCreate->catalog->tables);

        $drop = $semantics->analyze('DROP TABLE users');
        $afterDrop = $semantics->apply($drop, $afterCreate);

        self::assertCount(0, $afterDrop->catalog->tables);
    }

    public function testAnalyzeAllAnalyzesScriptStatements(): void
    {
        $semantics = new Semantics('8.0.44');
        $ddl = $semantics->analyze('CREATE TABLE users (id INT PRIMARY KEY)');
        $ops = $semantics->analyzeAll('SELECT id FROM users; SELECT 1', [$ddl]);

        self::assertCount(2, $ops);
        self::assertSame('id', $ops[0]->fields()[0]->name);
        self::assertSame('1', $ops[1]->fields()[0]->name);
    }

    public function testAnalyzeExposesScopedCteAndExternalReferencesWithoutRawTree(): void
    {
        $semantics = new Semantics('8.0.44');
        $ddl = $semantics->analyzeAll('CREATE TABLE users (id INT PRIMARY KEY, org_id INT); CREATE TABLE orgs (id INT PRIMARY KEY, active TINYINT)');
        $sql = 'WITH active_orgs AS (SELECT id FROM orgs WHERE active = 1) SELECT u.id FROM users u JOIN (SELECT id FROM active_orgs) sub ON u.org_id = sub.id';

        $stmt = $semantics->analyze($sql, $ddl);

        self::assertFalse($stmt->hasErrors());
        self::assertCount(1, $stmt->withClauses());
        self::assertSame('WITH active_orgs AS (SELECT id FROM orgs WHERE active = 1)', $stmt->withClauses()[0]->span->slice($sql));
        self::assertCount(3, $stmt->scopes());
        self::assertSame(QueryScopeKind::Root, $stmt->scopes()[0]->kind);
        self::assertSame(QueryScopeKind::CommonTable, $stmt->scopes()[1]->kind);
        self::assertSame(QueryScopeKind::DerivedTable, $stmt->scopes()[2]->kind);
        self::assertSame($stmt->scopes()[0]->id, $stmt->scopes()[1]->parentId);
        self::assertSame($stmt->scopes()[0]->id, $stmt->scopes()[2]->parentId);
        self::assertCount(2, $stmt->externalTableReferences());
        self::assertSame('orgs', $stmt->externalTableReferences()[0]->name->name);
        self::assertSame($stmt->scopes()[1]->id, $stmt->externalTableReferences()[0]->scopeId);
        self::assertSame('users', $stmt->externalTableReferences()[1]->name->name);
        self::assertSame($stmt->scopes()[0]->id, $stmt->externalTableReferences()[1]->scopeId);
    }

    public function testAnalyzeExposesStructuredDmlClausesWithoutRawTree(): void
    {
        $semantics = new Semantics('8.0.44');
        $ddl = $semantics->analyzeAll('CREATE TABLE users (id INT PRIMARY KEY, name VARCHAR(64), status VARCHAR(16)); CREATE TABLE orders (id INT PRIMARY KEY, user_id INT, total INT)');

        $insSql = "INSERT IGNORE INTO users (id, name) VALUES (1, 'alice'), (2, DEFAULT) ON DUPLICATE KEY UPDATE name = VALUES(name)";
        $insStmt = $semantics->analyze($insSql, $ddl);
        $insClause = $insStmt->writeClauses()[0];
        self::assertTrue($insClause instanceof InsertClause);
        self::assertTrue($insClause->ignore);
        self::assertSame(InsertSourceKind::Values, $insClause->sourceKind);
        self::assertSame(['id', 'name'], $insClause->targetColumns);
        self::assertCount(2, $insClause->valueRows);
        self::assertSame("'alice'", $insClause->valueRows[0]->valueSpans[1]->slice($insSql));
        self::assertSame('DEFAULT', $insClause->valueRows[1]->valueSpans[1]->slice($insSql));
        self::assertNotNull($insClause->upsert);
        self::assertSame(UpsertAction::DoUpdate, $insClause->upsert->action);
        self::assertSame('name', $insClause->upsert->assignments[0]->column);

        $setSql = "INSERT INTO users SET id = 3, name = 'carol'";
        $setClause = $semantics->analyze($setSql, $ddl)->writeClauses()[0];
        self::assertTrue($setClause instanceof InsertClause);
        self::assertSame(InsertSourceKind::Assignments, $setClause->sourceKind);
        self::assertSame('carol', trim($setClause->assignments[1]->valueSpan->slice($setSql), "'"));

        $updSql = "UPDATE users u JOIN orders o ON u.id = o.user_id SET u.status = 'vip' WHERE o.total > 100";
        $updClause = $semantics->analyze($updSql, $ddl)->writeClauses()[0];
        self::assertTrue($updClause instanceof UpdateClause);
        self::assertCount(1, $updClause->targets);
        self::assertSame('users', $updClause->targets[0]->name->name);
        self::assertSame('u', $updClause->assignments[0]->qualifier);
        self::assertSame('status', $updClause->assignments[0]->column);
        self::assertSame('o.total > 100', $updClause->whereSpan?->slice($updSql));

        $delSql = 'DELETE FROM users WHERE id = 1 ORDER BY id DESC LIMIT 1';
        $delClause = $semantics->analyze($delSql, $ddl)->writeClauses()[0];
        self::assertTrue($delClause instanceof DeleteClause);
        self::assertSame('id = 1', $delClause->whereSpan?->slice($delSql));
        self::assertSame('id DESC', $delClause->orderBySpan?->slice($delSql));
        self::assertSame('1', $delClause->limitSpan?->slice($delSql));
    }

    public function testAnalyzeExposesRichDdlSchemaAndIndexMetadataWithoutRawTree(): void
    {
        $semantics = new Semantics('8.0.44');
        $ddlSql = "CREATE TABLE orders (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, user_id INT NOT NULL, sku VARCHAR(32) NOT NULL UNIQUE, amount DECIMAL(10, 2) NOT NULL DEFAULT 0.00, state ENUM('draft', 'paid') NOT NULL DEFAULT 'draft', doubled DECIMAL(10, 2) GENERATED ALWAYS AS (amount * 2) STORED, CONSTRAINT fk_orders_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE ON UPDATE RESTRICT, CONSTRAINT chk_amount CHECK (amount >= 0))";
        $create = $semantics->analyze($ddlSql);
        $table = $create->declarations()[0];

        self::assertSame(['id'], $table->primaryKey);
        self::assertTrue($table->columns[0]->autoIncrement);
        self::assertTrue($table->columns[0]->type->unsigned);
        self::assertSame(32, $table->columns[2]->type->length);
        self::assertTrue($table->columns[2]->unique);
        self::assertSame(10, $table->columns[3]->type->precision);
        self::assertSame(2, $table->columns[3]->type->scale);
        self::assertSame('0.00', $table->columns[3]->defaultExpression);
        self::assertSame(['draft', 'paid'], $table->columns[4]->type->enumValues);
        self::assertSame("'draft'", $table->columns[4]->defaultExpression);
        self::assertSame(GeneratedStorage::Stored, $table->columns[5]->generatedStorage);
        self::assertSame('amount * 2', $table->columns[5]->generatedExpression);
        self::assertCount(1, $table->uniqueConstraints);
        self::assertCount(1, $table->foreignKeys);
        self::assertSame('users', $table->foreignKeys[0]->referencedTable->name);
        self::assertSame(ReferentialAction::Cascade, $table->foreignKeys[0]->onDelete);
        self::assertSame(ReferentialAction::Restrict, $table->foreignKeys[0]->onUpdate);
        self::assertCount(1, $table->checkConstraints);
        self::assertSame('amount >= 0', $table->checkConstraints[0]->expression);

        $idx = $semantics->analyze('CREATE UNIQUE INDEX idx_orders_user_sku ON orders (user_id, sku)', [$create]);
        $effect = $idx->schemaEffects()[0];
        self::assertNotNull($effect->index);
        self::assertSame('idx_orders_user_sku', $effect->index->name->name);
        self::assertTrue($effect->index->unique);
        self::assertSame(['user_id', 'sku'], $effect->index->columns);
    }

    #[TestWith(['5.6.51'])]
    #[TestWith(['5.7.44'])]
    public function testAnalyzeLegacyMySql56And57DdlAndDml(string $version): void
    {
        $ddlSql = 'CREATE TABLE users (id INT NOT NULL AUTO_INCREMENT, name VARCHAR(64) NOT NULL, PRIMARY KEY (id))';
        $semantics = new Semantics($version);
        $ddl = $semantics->analyze($ddlSql);
        self::assertSame(StatementKind::CreateTable, $ddl->kind());
        self::assertCount(1, $ddl->declarations());
        self::assertCount(2, $ddl->declarations()[0]->columns);
        self::assertSame(['id'], $ddl->declarations()[0]->primaryKey);

        $ins = $semantics->analyze("INSERT INTO users (id, name) VALUES (1, 'alice')", [$ddl]);
        self::assertSame(StatementKind::Insert, $ins->kind());
        self::assertCount(1, $ins->writeTargets());
        self::assertCount(1, $ins->writeClauses());
        self::assertSame([], $ins->diagnostics());

        $rep = $semantics->analyze("REPLACE INTO users (id, name) VALUES (1, 'bob')", [$ddl]);
        self::assertSame(StatementKind::Replace, $rep->kind());
        self::assertCount(1, $rep->writeTargets());
        self::assertSame([], $rep->diagnostics());

        $updSql = "UPDATE users SET name = 'carol' WHERE id = 1 ORDER BY id DESC LIMIT 2";
        $upd = $semantics->analyze($updSql, [$ddl]);
        self::assertSame(StatementKind::Update, $upd->kind());
        self::assertCount(1, $upd->writeTargets());
        $updClause = $upd->writeClauses()[0];
        self::assertTrue($updClause instanceof UpdateClause);
        self::assertSame('id DESC', $updClause->orderBySpan?->slice($updSql));
        self::assertSame('2', $updClause->limitSpan?->slice($updSql));
        self::assertSame([], $upd->diagnostics());

        $delSql = 'DELETE FROM users WHERE id = 1 ORDER BY id LIMIT 1';
        $del = $semantics->analyze($delSql, [$ddl]);
        self::assertSame(StatementKind::Delete, $del->kind());
        self::assertCount(1, $del->writeTargets());
        $delClause = $del->writeClauses()[0];
        self::assertTrue($delClause instanceof DeleteClause);
        self::assertSame('1', $delClause->limitSpan?->slice($delSql));
        self::assertSame([], $del->diagnostics());
    }

    #[TestWith(['5.6.51'])]
    #[TestWith(['5.7.44'])]
    #[TestWith(['8.0.44'])]
    public function testAnalyzeBindsFromClausesViewsDerivedTablesAndUnionsAlikeAcrossReleases(string $version): void
    {
        $semantics = new Semantics($version);
        $ddl = $semantics->analyze('CREATE TABLE users (id INT PRIMARY KEY, name VARCHAR(64), age INT)');

        $select = $semantics->analyze('SELECT u.id, name FROM users u WHERE age > 1 ORDER BY u.id', [$ddl]);
        self::assertSame(['id', 'name'], array_map(static fn ($f) => $f->name, $select->fields()));
        self::assertCount(1, $select->tableReferences());
        self::assertCount(4, $select->columnReferences());

        $view = $semantics->analyze('CREATE VIEW adults AS SELECT id, name FROM users WHERE age >= 18 UNION SELECT id, name FROM users', [$ddl]);
        self::assertSame(['id', 'name'], array_map(static fn ($c) => $c->name, $view->declarations()[0]->columns));

        $sql = 'SELECT d.id FROM (SELECT id FROM users WHERE age > 1 UNION SELECT 1 ORDER BY 1) AS d';
        $derived = $semantics->analyze($sql, [$ddl]);
        $derivedScope = array_values(array_filter($derived->scopes(), static fn ($s) => $s->kind === QueryScopeKind::DerivedTable))[0];
        self::assertSame('d', $derivedScope->label);
        self::assertSame('SELECT id FROM users WHERE age > 1 UNION SELECT 1 ORDER BY 1', $derivedScope->span->slice($sql));
        self::assertCount(2, array_filter($derived->scopes(), static fn ($s) => $s->kind === QueryScopeKind::SetOperationBranch));

        $joinList = $semantics->analyze('SELECT x.id FROM (users x, users y)', [$ddl]);
        self::assertCount(2, $joinList->tableReferences());

        $sibling = $semantics->inspect('SELECT * FROM users u, (SELECT u.id) d', [$ddl]);
        self::assertSame([DiagnosticCode::UnknownTable], array_map(static fn ($d) => $d->code, $sibling->diagnostics()));

        $union = $semantics->analyze('SELECT id FROM users UNION SELECT age FROM users', [$ddl]);
        self::assertCount(2, array_filter($union->scopes(), static fn ($s) => $s->kind === QueryScopeKind::SetOperationBranch));
    }

    #[TestWith(['5.7.44', 'SELECT * FROM (users)', 0])]
    #[TestWith(['8.0.44', 'SELECT * FROM (users)', 0])]
    #[TestWith(['8.0.44', 'SELECT * FROM ((users))', 0])]
    #[TestWith(['5.7.44', 'SELECT * FROM { OJ users }', 0])]
    #[TestWith(['8.0.44', 'SELECT * FROM { OJ users }', 0])]
    #[TestWith(['8.0.44', 'SELECT * FROM { OJ users LEFT JOIN users v ON 1 }', 0])]
    #[TestWith(['8.0.44', 'DELETE users FROM (users)', 1])]
    #[TestWith(['8.0.44', 'DELETE users FROM { OJ users }', 1])]
    #[TestWith(['8.0.44', 'UPDATE (users) SET age = 1', 1])]
    #[TestWith(['8.0.44', 'UPDATE { OJ users } SET age = 1', 1])]
    public function testAnalyzeBindsParenthesizedAndEscapedTableReferences(string $version, string $sql, int $writes): void
    {
        $semantics = new Semantics($version);
        $ddl = $semantics->analyze('CREATE TABLE users (id INT PRIMARY KEY, age INT)');

        $statement = $semantics->analyze($sql, [$ddl]);

        self::assertSame('users', $statement->tableReferences()[0]->name->name);
        self::assertCount($writes, $statement->writeTargets());
    }

    public function testAnalyzeStripsCommentsFromIdentifiersAndFlagsGeneratedColumnWrites(): void
    {
        $semantics = new Semantics('8.0.44');
        $ddl = $semantics->analyze("CREATE TABLE users (id INT PRIMARY KEY, first_name VARCHAR(50), full_name VARCHAR(100) GENERATED ALWAYS AS (CONCAT(first_name, '!')) STORED)");
        $ctx = $semantics->context()->withTables(...$ddl->declarations());

        $commented = $semantics->analyze('SELECT /* c1 */ first_name FROM /* c2 */ users', $ctx);
        self::assertSame([], $commented->diagnostics());
        self::assertSame('users', $commented->tableReferences()[0]->name->name);
        self::assertSame('first_name', $commented->columnReferences()[0]->column?->name);

        $badUpdate = $semantics->inspect("UPDATE users SET full_name = 'x' WHERE id = 1", $ctx);
        self::assertSame([DiagnosticCode::GeneratedColumnWrite], array_map(static fn ($d) => $d->code, $badUpdate->diagnostics()));

        $okDefault = $semantics->analyze('UPDATE users SET full_name = DEFAULT WHERE id = 1', $ctx);
        self::assertSame([], $okDefault->diagnostics());

        $badInsert = $semantics->inspect("INSERT INTO users (id, full_name) VALUES (1, 'x')", $ctx);
        self::assertSame([DiagnosticCode::GeneratedColumnWrite], array_map(static fn ($d) => $d->code, $badInsert->diagnostics()));

        $okInsertDefault = $semantics->analyze('INSERT INTO users (id, full_name) VALUES (1, DEFAULT)', $ctx);
        self::assertSame([], $okInsertDefault->diagnostics());
    }

    #[TestWith(['WITH `` AS (SELECT 1) SELECT 2', 1])]
    #[TestWith(['WITH RECURSIVE `` AS (SELECT 1) SELECT 2', 1])]
    #[TestWith(['WITH c AS (SELECT 1), `` AS (SELECT 2) SELECT * FROM c', 2])]
    #[TestWith(['INSERT INTO t WITH `` AS (SELECT 1) SELECT 2', 1])]
    #[TestWith(['CREATE VIEW v AS WITH `` AS (SELECT 1) SELECT 2', 1])]
    public function testInspectAcceptsACteNamedByAZeroLengthNameAsMySqlDoes(string $sql, int $ctes): void
    {
        $statement = (new Semantics())->inspect($sql);

        self::assertCount($ctes, $statement->ctes());
        self::assertSame('', $statement->ctes()[$ctes - 1]->name);
        $labels = array_values(array_map(
            static fn ($scope): ?string => $scope->label,
            array_filter($statement->scopes(), static fn ($scope): bool => $scope->kind === QueryScopeKind::CommonTable),
        ));
        self::assertSame('', $labels[$ctes - 1] ?? null);
    }

    public function testAnalyzeIsolatesNonLateralDerivedTablesExcludesCteFromUpdateTargetsAndPopulatesScopeLabels(): void
    {
        $semantics = new Semantics('8.0.44');
        $ddl = $semantics->analyze('CREATE TABLE users (id INT PRIMARY KEY, name VARCHAR(64))');
        $ctx = $semantics->context()->withTables(...$ddl->declarations());

        $nonLateral = $semantics->inspect('SELECT * FROM users u, (SELECT u.id) d', $ctx);
        self::assertSame([DiagnosticCode::UnknownTable], array_map(static fn ($d) => $d->code, $nonLateral->diagnostics()));

        $lateral = $semantics->analyze('SELECT * FROM users u, LATERAL (SELECT u.id) d', $ctx);
        self::assertSame([], $lateral->diagnostics());

        $cteUpdate = $semantics->analyze("WITH c AS (SELECT id FROM users) UPDATE users u JOIN c ON u.id = c.id SET u.name = 'z'", $ctx);
        self::assertSame([], $cteUpdate->diagnostics());
        self::assertCount(1, $cteUpdate->writeTargets());
        self::assertSame('users', $cteUpdate->writeTargets()[0]->table->name->name);
        $cteUpdateClause = $cteUpdate->writeClauses()[0];
        self::assertTrue($cteUpdateClause instanceof UpdateClause);
        self::assertCount(1, $cteUpdateClause->targets);
        self::assertSame('users', $cteUpdateClause->targets[0]->name->name);

        $sql = 'WITH c AS (SELECT id FROM users) SELECT * FROM (SELECT id FROM c) sub';
        $scoped = $semantics->analyze($sql, $ctx);
        $cteScope = array_values(array_filter($scoped->scopes(), static fn ($s) => $s->kind === QueryScopeKind::CommonTable))[0];
        $derivedScope = array_values(array_filter($scoped->scopes(), static fn ($s) => $s->kind === QueryScopeKind::DerivedTable))[0];
        self::assertSame('c', $cteScope->label);
        self::assertSame('SELECT id FROM users', $cteScope->span->slice($sql));
        self::assertSame('sub', $derivedScope->label);
        self::assertSame('SELECT id FROM c', $derivedScope->span->slice($sql));
    }

    public function testAnalyzeRespectsNoBackslashEscapesInEnumDeclarations(): void
    {
        $defaultSemantics = new Semantics('8.0.44');
        $withBackslash = $defaultSemantics->analyze("CREATE TABLE t (s ENUM('a\\\\b', 'in\\'active'))");
        self::assertSame(['a\\b', "in'active"], $withBackslash->declarations()[0]->columns[0]->type->enumValues);

        $noBsSemantics = new Semantics('8.0.44', Mode::fromString('NO_BACKSLASH_ESCAPES'));
        $withoutBackslash = $noBsSemantics->analyze("CREATE TABLE t (s ENUM('a\\\\b', 'in''active'))");
        self::assertSame(['a\\\\b', "in'active"], $withoutBackslash->declarations()[0]->columns[0]->type->enumValues);
    }

    #[TestWith(["WITH u AS (SELECT id, name FROM users) UPDATE u SET name = 'x'", 'The target table u of the UPDATE is not updatable.'])]
    #[TestWith(['WITH c AS (SELECT id FROM users) DELETE FROM c', 'The target table c of the DELETE is not updatable.'])]
    #[TestWith(['WITH c AS (SELECT id FROM users) DELETE c FROM c JOIN users ON c.id = users.id', 'The target table c of the DELETE is not updatable.'])]
    #[TestWith(['UPDATE (SELECT id FROM users) d SET d.id = 3', 'The target table d of the UPDATE is not updatable.'])]
    public function testInspectReportsCteAndDerivedWriteTargetsAsNotUpdatable(string $sql, string $message): void
    {
        $semantics = new Semantics('8.0.44');
        $ddl = $semantics->analyze('CREATE TABLE users (id INT PRIMARY KEY, name VARCHAR(10))');

        $stmt = $semantics->inspect($sql, [$ddl]);

        self::assertSame([$message], array_map(static fn ($d) => $d->message, $stmt->diagnostics()));
        self::assertSame(DiagnosticCode::NonUpdatableTarget, $stmt->diagnostics()[0]->code);
        self::assertSame([], $stmt->writeTargets());
    }

    #[TestWith(['DELETE u FROM users u JOIN orders o ON u.id = o.user_id'])]
    #[TestWith(["UPDATE users u JOIN orders o ON u.id = o.user_id SET u.name = 'x'"])]
    public function testAnalyzeMarksOnlyTheWrittenTablesOfMultiTableWrites(string $sql): void
    {
        $semantics = new Semantics('8.0.44');
        $users = $semantics->analyze('CREATE TABLE users (id INT PRIMARY KEY, name VARCHAR(10))');
        $orders = $semantics->analyze('CREATE TABLE orders (id INT PRIMARY KEY, user_id INT)', [$users]);

        $stmt = $semantics->analyze($sql, [$users, $orders]);

        self::assertSame([['u', true], ['o', false]], array_map(static fn ($t) => [$t->alias, $t->writeTarget], $stmt->tableReferences()));
        self::assertSame([$stmt->tableReferences()[0]], array_map(static fn ($w) => $w->table, $stmt->writeTargets()));
    }

    /**
     * @param list<DiagnosticCode> $cteCodes
     */
    #[TestWith(['8.0.44', []])]
    #[TestWith(['9.0.1', []])]
    #[TestWith(['9.1.0', [DiagnosticCode::UnknownTable]])]
    public function testAnalyzeComparesTheDatabaseOfThreePartColumnReferences(string $version, array $cteCodes): void
    {
        $semantics = new Semantics($version, null, ParameterStyle::Native, new SearchPath('shop'));
        $ddl = $semantics->analyze('CREATE TABLE users (id INT PRIMARY KEY)');

        self::assertSame([], $semantics->analyze('SELECT shop.users.id FROM users', [$ddl])->diagnostics());
        self::assertSame([], $semantics->analyze('SELECT shop.u.id FROM users u', [$ddl])->diagnostics());
        $cte = $semantics->inspect('WITH c AS (SELECT 1 AS a) SELECT other.c.a FROM c', [$ddl]);
        self::assertSame($cteCodes, array_map(static fn ($d) => $d->code, $cte->diagnostics()));
        $other = $semantics->inspect('SELECT other.users.id FROM users', [$ddl]);
        self::assertSame(["Unknown table qualifier 'other.users'."], array_map(static fn ($d) => $d->message, $other->diagnostics()));
        $star = $semantics->inspect('SELECT other.users.* FROM users', [$ddl]);
        self::assertSame([DiagnosticCode::UnknownTable], array_map(static fn ($d) => $d->code, $star->diagnostics()));
    }

    #[TestWith(['CREATE TABLE bad (id INT, ID INT)', "Duplicate column name 'ID'."])]
    #[TestWith(['CREATE TABLE bad AS SELECT 1 AS a, 2 AS a', "Duplicate column name 'a'."])]
    #[TestWith(['CREATE VIEW v (a, a) AS SELECT 1, 2', "Duplicate column name 'a'."])]
    #[TestWith(['CREATE VIEW v AS SELECT id, id FROM users', "Duplicate column name 'id'."])]
    #[TestWith(['SELECT * FROM (SELECT 1, 1) d', "Duplicate column name '1'."])]
    #[TestWith(['WITH c (a, a) AS (SELECT 1, 2) SELECT * FROM c', "Duplicate column name 'a'."])]
    #[TestWith(['INSERT INTO users (id, id) VALUES (1, 2)', "Column 'id' specified twice."])]
    #[TestWith(['INSERT INTO users SET id = 1, id = 2', "Column 'id' specified twice."])]
    public function testInspectReportsDuplicateColumns(string $sql, string $message): void
    {
        $semantics = new Semantics('8.0.44');
        $ddl = $semantics->analyze('CREATE TABLE users (id INT PRIMARY KEY, name VARCHAR(10))');

        $stmt = $semantics->inspect($sql, [$ddl]);

        self::assertSame([$message], array_map(static fn ($d) => $d->message, $stmt->diagnostics()));
        self::assertSame(DiagnosticCode::DuplicateColumn, $stmt->diagnostics()[0]->code);
        self::assertSame([], $semantics->analyze("UPDATE users SET name = 'a', name = 'b'", [$ddl])->diagnostics());
        self::assertSame([], $semantics->analyze('CREATE TABLE t (a INT) AS SELECT 1 AS a', [$ddl])->diagnostics());
    }

    /**
     * @param list<string> $columns
     * @param list<DiagnosticCode> $codes
     */
    #[TestWith(['5.7.44', ['id', 'owner'], []])]
    #[TestWith(['8.0.44', ['id', 'owner', 'owner'], [DiagnosticCode::UnknownColumn]])]
    #[TestWith(['9.1.0', ['id', 'owner', 'owner'], [DiagnosticCode::UnknownColumn]])]
    public function testInspectBindsCreateTableReferencesChecksAndGeneratedColumns(string $version, array $columns, array $codes): void
    {
        $semantics = new Semantics($version);
        $users = $semantics->analyze('CREATE TABLE users (id INT PRIMARY KEY)');

        $child = $semantics->analyze('CREATE TABLE child (id INT, owner INT, g INT AS (id * 2), CHECK (owner > 0), FOREIGN KEY (owner) REFERENCES users (id))', [$users]);
        $unknown = $semantics->inspect('CREATE TABLE child (id INT, CHECK (nosuch > 0))', [$users]);

        self::assertSame(['users'], array_map(static fn ($t) => $t->name->name, $child->tableReferences()));
        self::assertEqualsCanonicalizing($columns, array_map(static fn ($c) => $c->name, $child->columnReferences()));
        self::assertSame($codes, array_map(static fn ($d) => $d->code, $unknown->diagnostics()));
    }

    /**
     * @param list<string> $messages
     */
    #[TestWith(['WITH RECURSIVE r AS (TABLE r) SELECT * FROM r', ["Recursive Common Table Expression 'r' should contain a UNION."]])]
    #[TestWith(['WITH RECURSIVE r AS ((SELECT id FROM r)) SELECT * FROM r', ["Recursive Common Table Expression 'r' should contain a UNION."]])]
    #[TestWith(['WITH RECURSIVE r AS (SELECT users.nosuch FROM r JOIN users) SELECT * FROM r', ["Recursive Common Table Expression 'r' should contain a UNION.", "Unknown column 'users.nosuch'."]])]
    #[TestWith(['WITH RECURSIVE users AS (TABLE users) DELETE FROM users', ["Recursive Common Table Expression 'users' should contain a UNION.", 'The target table users of the DELETE is not updatable.']])]
    #[TestWith(["WITH RECURSIVE users AS (SELECT * FROM users) UPDATE users SET name = 'x'", ["Recursive Common Table Expression 'users' should contain a UNION.", 'The target table users of the UPDATE is not updatable.']])]
    #[TestWith(['INSERT INTO users WITH RECURSIVE r AS (SELECT id, name FROM r) SELECT * FROM r', ["Recursive Common Table Expression 'r' should contain a UNION."]])]
    #[TestWith(['WITH RECURSIVE r AS (SELECT id FROM r UNION ALL SELECT 1) SELECT * FROM r', ["Recursive Common Table Expression 'r' should have one or more non-recursive query blocks followed by one or more recursive ones."]])]
    #[TestWith(['WITH RECURSIVE r AS (SELECT id FROM r UNION ALL SELECT id FROM r) SELECT * FROM r', ["Recursive Common Table Expression 'r' should have one or more non-recursive query blocks followed by one or more recursive ones."]])]
    public function testInspectReportsARecursiveCteMySqlCannotEvaluateBeforeTheErrorsInIt(string $sql, array $messages): void
    {
        $semantics = new Semantics('8.0.44');
        $ddl = $semantics->analyze('CREATE TABLE users (id INT PRIMARY KEY, name VARCHAR(10))');

        $stmt = $semantics->inspect($sql, [$ddl]);

        self::assertSame($messages, array_map(static fn ($d) => $d->message, $stmt->diagnostics()));
        self::assertSame(DiagnosticCode::InvalidRecursion, $stmt->diagnostics()[0]->code);
        self::assertSame(DiagnosticSeverity::Error, $stmt->diagnostics()[0]->severity);
    }

    #[TestWith(['WITH RECURSIVE r AS (SELECT 1 AS id UNION ALL SELECT id + 1 FROM r WHERE id < 3) SELECT * FROM r'])]
    #[TestWith(['WITH RECURSIVE r AS ((SELECT 1 AS id UNION ALL SELECT 2) UNION ALL SELECT id + 2 FROM r WHERE id < 3) SELECT * FROM r'])]
    #[TestWith(['WITH RECURSIVE r AS (SELECT 1 AS id) SELECT * FROM r'])]
    #[TestWith(['WITH RECURSIVE r AS (SELECT * FROM (SELECT id FROM r) d) SELECT * FROM r'])]
    #[TestWith(['WITH RECURSIVE r AS (SELECT 1 AS id UNION ALL SELECT r.id FROM r, r AS r2) SELECT * FROM r'])]
    #[TestWith(['WITH users AS (TABLE users) SELECT * FROM users'])]
    public function testInspectLeavesRecursiveCtesItDoesNotRejectToTheServer(string $sql): void
    {
        $semantics = new Semantics('8.0.44');
        $ddl = $semantics->analyze('CREATE TABLE users (id INT PRIMARY KEY, name VARCHAR(10))');

        self::assertSame([], $semantics->inspect($sql, [$ddl])->diagnostics());
    }

    public function testAnalyzeKeepsARecursiveCteTheStatementNeverReadsAsAWarning(): void
    {
        $semantics = new Semantics('8.0.44');
        $ddl = $semantics->analyze('CREATE TABLE users (id INT PRIMARY KEY, name VARCHAR(10))');

        $stmt = $semantics->analyze('WITH RECURSIVE r AS (SELECT id FROM r) DELETE FROM users', [$ddl]);

        self::assertSame([[DiagnosticCode::InvalidRecursion, DiagnosticSeverity::Warning]], array_map(static fn ($d) => [$d->code, $d->severity], $stmt->diagnostics()));
    }

    #[TestWith(['CREATE TABLE users LIKE users', 'users'])]
    #[TestWith(['CREATE TABLE IF NOT EXISTS users LIKE users', 'users'])]
    #[TestWith(['CREATE TEMPORARY TABLE users LIKE users', 'users'])]
    #[TestWith(['CREATE TABLE nosuch LIKE nosuch', 'nosuch'])]
    #[TestWith(['CREATE TABLE shop.users LIKE users', 'users'])]
    #[TestWith(['CREATE TABLE users LIKE shop.users', 'users'])]
    #[TestWith(['CREATE TABLE other.users LIKE other.users', 'users'])]
    public function testInspectReportsACreateTableLikeOfItself(string $sql, string $table): void
    {
        $semantics = new Semantics('8.0.44', null, ParameterStyle::Native, new SearchPath('shop'));
        $ddl = $semantics->analyze('CREATE TABLE users (id INT PRIMARY KEY, name VARCHAR(10))');

        $stmt = $semantics->inspect($sql, [$ddl]);

        self::assertSame([[DiagnosticCode::DuplicateAlias, "Not unique table/alias: '{$table}'."]], array_map(static fn ($d) => [$d->code, $d->message], $stmt->diagnostics()));
    }

    #[TestWith(['CREATE TABLE copy LIKE users'])]
    #[TestWith(['CREATE TABLE other.users LIKE users'])]
    #[TestWith(['CREATE TABLE users LIKE other.users'])]
    #[TestWith(['CREATE TABLE Users LIKE users'])]
    public function testInspectAcceptsACreateTableLikeOfAnotherTable(string $sql): void
    {
        $semantics = new Semantics('8.0.44', null, ParameterStyle::Native, new SearchPath('shop'));
        $ddl = $semantics->analyze('CREATE TABLE users (id INT PRIMARY KEY, name VARCHAR(10))');

        self::assertSame([], $semantics->inspect($sql, [$ddl])->diagnostics());
    }

    public function testAnalyzeDowngradesDiagnosticsOfCtesTheStatementNeverReads(): void
    {
        $semantics = new Semantics('8.0.44');

        $unread = $semantics->analyze('WITH a AS (SELECT nosuch FROM nosuch), b AS (SELECT * FROM a) SELECT 1', $semantics->context([]));
        $read = $semantics->inspect('WITH a AS (SELECT nosuch FROM nosuch), b AS (SELECT * FROM a) SELECT * FROM b', $semantics->context([]));

        self::assertSame([DiagnosticSeverity::Warning], array_map(static fn ($d) => $d->severity, $unread->diagnostics()));
        self::assertSame([DiagnosticSeverity::Error], array_map(static fn ($d) => $d->severity, $read->diagnostics()));
    }

    /**
     * @param list<string> $columns
     */
    #[TestWith(['8.0.44', 'SELECT j.v FROM JSON_TABLE(\'[0]\', \'$[*]\' COLUMNS (v INT PATH \'$\')) AS j', ['v']])]
    #[TestWith(['8.0.44', 'SELECT v FROM JSON_TABLE(\'[0]\', \'$[*]\' COLUMNS (v INT PATH \'$\')) AS j', ['v']])]
    #[TestWith(['8.0.44', 'SELECT v FROM (SELECT j.v FROM JSON_TABLE(\'[0]\', \'$[*]\' COLUMNS (v INT PATH \'$\')) AS j) AS d', ['v']])]
    #[TestWith(['8.0.44', 'WITH r (v) AS (SELECT j.v FROM JSON_TABLE(\'[0]\', \'$[*]\' COLUMNS (v INT PATH \'$\')) AS j) SELECT v FROM r', ['v']])]
    #[TestWith(['8.0.44', 'SELECT v FROM (WITH r AS (SELECT v FROM JSON_TABLE(\'[0]\', \'$[*]\' COLUMNS (v INT PATH \'$\')) AS j) SELECT v FROM r) AS d', ['v']])]
    #[TestWith(['8.0.44', 'SELECT x FROM (SELECT (WITH r AS (SELECT v FROM JSON_TABLE(\'[0]\', \'$[*]\' COLUMNS (v INT PATH \'$\')) AS j) SELECT v FROM r) AS x) AS d', ['x']])]
    #[TestWith(['8.0.44', 'SELECT x FROM (SELECT 0 IN (WITH r AS (SELECT v FROM JSON_TABLE(\'[0]\', \'$[*]\' COLUMNS (v INT PATH \'$\')) AS j) SELECT v FROM r) AS x) AS d', ['x']])]
    #[TestWith(['8.0.44', 'SELECT x FROM (SELECT (WITH r AS (SELECT id FROM t) SELECT id FROM r) AS x) AS d', ['x']])]
    #[TestWith(['8.0.44', 'SELECT (WITH r AS (SELECT v FROM JSON_TABLE(\'[0]\', \'$[*]\' COLUMNS (v INT PATH \'$\')) AS j) SELECT v FROM r) AS x', ['x']])]
    #[TestWith(['8.0.44', 'WITH d AS (SELECT (WITH r AS (SELECT v FROM JSON_TABLE(\'[0]\', \'$[*]\' COLUMNS (v INT PATH \'$\')) AS j) SELECT v FROM r) AS x) SELECT x FROM d', ['x']])]
    #[TestWith(['8.0.44', 'SELECT v FROM (SELECT v FROM JSON_TABLE(\'[0]\', \'$[*]\' COLUMNS (v INT PATH \'$\')) AS j) AS d', ['v']])]
    #[TestWith(['8.0.44', 'SELECT x FROM (SELECT (WITH RECURSIVE r (n) AS (SELECT v FROM JSON_TABLE(\'[0]\', \'$[*]\' COLUMNS (v INT PATH \'$\')) AS j UNION ALL SELECT n + 1 FROM r WHERE n < 3) SELECT MAX(n) FROM r) AS x) AS d', ['x']])]
    #[TestWith(['8.0.44', 'SELECT n FROM (WITH RECURSIVE r (n) AS (SELECT j.v FROM JSON_TABLE(\'[0]\', \'$[*]\' COLUMNS (v INT PATH \'$\')) AS j UNION ALL SELECT n + 1 FROM r WHERE n < 3) SELECT n FROM r) AS d', ['n']])]
    #[TestWith(['8.0.44', 'WITH RECURSIVE r (n) AS (SELECT j.v FROM JSON_TABLE(\'[0]\', \'$[*]\' COLUMNS (v INT PATH \'$\')) AS j UNION ALL SELECT n + 1 FROM r WHERE n < 3) SELECT n FROM r', ['n']])]
    #[TestWith(['8.4.7', 'SELECT j.v FROM JSON_TABLE(\'[0]\', \'$[*]\' COLUMNS (v INT PATH \'$\')) AS j', ['v']])]
    #[TestWith(['8.4.7', 'SELECT v FROM JSON_TABLE(\'[0]\', \'$[*]\' COLUMNS (v INT PATH \'$\')) AS j', ['v']])]
    #[TestWith(['8.4.7', 'SELECT v FROM (SELECT j.v FROM JSON_TABLE(\'[0]\', \'$[*]\' COLUMNS (v INT PATH \'$\')) AS j) AS d', ['v']])]
    #[TestWith(['8.4.7', 'WITH r (v) AS (SELECT j.v FROM JSON_TABLE(\'[0]\', \'$[*]\' COLUMNS (v INT PATH \'$\')) AS j) SELECT v FROM r', ['v']])]
    #[TestWith(['8.4.7', 'SELECT v FROM (WITH r AS (SELECT v FROM JSON_TABLE(\'[0]\', \'$[*]\' COLUMNS (v INT PATH \'$\')) AS j) SELECT v FROM r) AS d', ['v']])]
    #[TestWith(['8.4.7', 'SELECT x FROM (SELECT (WITH r AS (SELECT v FROM JSON_TABLE(\'[0]\', \'$[*]\' COLUMNS (v INT PATH \'$\')) AS j) SELECT v FROM r) AS x) AS d', ['x']])]
    #[TestWith(['8.4.7', 'SELECT x FROM (SELECT 0 IN (WITH r AS (SELECT v FROM JSON_TABLE(\'[0]\', \'$[*]\' COLUMNS (v INT PATH \'$\')) AS j) SELECT v FROM r) AS x) AS d', ['x']])]
    #[TestWith(['8.4.7', 'SELECT x FROM (SELECT (WITH r AS (SELECT id FROM t) SELECT id FROM r) AS x) AS d', ['x']])]
    #[TestWith(['8.4.7', 'SELECT (WITH r AS (SELECT v FROM JSON_TABLE(\'[0]\', \'$[*]\' COLUMNS (v INT PATH \'$\')) AS j) SELECT v FROM r) AS x', ['x']])]
    #[TestWith(['8.4.7', 'WITH d AS (SELECT (WITH r AS (SELECT v FROM JSON_TABLE(\'[0]\', \'$[*]\' COLUMNS (v INT PATH \'$\')) AS j) SELECT v FROM r) AS x) SELECT x FROM d', ['x']])]
    #[TestWith(['8.4.7', 'SELECT v FROM (SELECT v FROM JSON_TABLE(\'[0]\', \'$[*]\' COLUMNS (v INT PATH \'$\')) AS j) AS d', ['v']])]
    #[TestWith(['8.4.7', 'SELECT x FROM (SELECT (WITH RECURSIVE r (n) AS (SELECT v FROM JSON_TABLE(\'[0]\', \'$[*]\' COLUMNS (v INT PATH \'$\')) AS j UNION ALL SELECT n + 1 FROM r WHERE n < 3) SELECT MAX(n) FROM r) AS x) AS d', ['x']])]
    #[TestWith(['8.4.7', 'SELECT n FROM (WITH RECURSIVE r (n) AS (SELECT j.v FROM JSON_TABLE(\'[0]\', \'$[*]\' COLUMNS (v INT PATH \'$\')) AS j UNION ALL SELECT n + 1 FROM r WHERE n < 3) SELECT n FROM r) AS d', ['n']])]
    #[TestWith(['8.4.7', 'WITH RECURSIVE r (n) AS (SELECT j.v FROM JSON_TABLE(\'[0]\', \'$[*]\' COLUMNS (v INT PATH \'$\')) AS j UNION ALL SELECT n + 1 FROM r WHERE n < 3) SELECT n FROM r', ['n']])]
    #[TestWith(['9.1.0', 'SELECT j.v FROM JSON_TABLE(\'[0]\', \'$[*]\' COLUMNS (v INT PATH \'$\')) AS j', ['v']])]
    #[TestWith(['9.1.0', 'SELECT v FROM JSON_TABLE(\'[0]\', \'$[*]\' COLUMNS (v INT PATH \'$\')) AS j', ['v']])]
    #[TestWith(['9.1.0', 'SELECT v FROM (SELECT j.v FROM JSON_TABLE(\'[0]\', \'$[*]\' COLUMNS (v INT PATH \'$\')) AS j) AS d', ['v']])]
    #[TestWith(['9.1.0', 'WITH r (v) AS (SELECT j.v FROM JSON_TABLE(\'[0]\', \'$[*]\' COLUMNS (v INT PATH \'$\')) AS j) SELECT v FROM r', ['v']])]
    #[TestWith(['9.1.0', 'SELECT v FROM (WITH r AS (SELECT v FROM JSON_TABLE(\'[0]\', \'$[*]\' COLUMNS (v INT PATH \'$\')) AS j) SELECT v FROM r) AS d', ['v']])]
    #[TestWith(['9.1.0', 'SELECT x FROM (SELECT (WITH r AS (SELECT v FROM JSON_TABLE(\'[0]\', \'$[*]\' COLUMNS (v INT PATH \'$\')) AS j) SELECT v FROM r) AS x) AS d', ['x']])]
    #[TestWith(['9.1.0', 'SELECT x FROM (SELECT 0 IN (WITH r AS (SELECT v FROM JSON_TABLE(\'[0]\', \'$[*]\' COLUMNS (v INT PATH \'$\')) AS j) SELECT v FROM r) AS x) AS d', ['x']])]
    #[TestWith(['9.1.0', 'SELECT x FROM (SELECT (WITH r AS (SELECT id FROM t) SELECT id FROM r) AS x) AS d', ['x']])]
    #[TestWith(['9.1.0', 'SELECT (WITH r AS (SELECT v FROM JSON_TABLE(\'[0]\', \'$[*]\' COLUMNS (v INT PATH \'$\')) AS j) SELECT v FROM r) AS x', ['x']])]
    #[TestWith(['9.1.0', 'WITH d AS (SELECT (WITH r AS (SELECT v FROM JSON_TABLE(\'[0]\', \'$[*]\' COLUMNS (v INT PATH \'$\')) AS j) SELECT v FROM r) AS x) SELECT x FROM d', ['x']])]
    #[TestWith(['9.1.0', 'SELECT v FROM (SELECT v FROM JSON_TABLE(\'[0]\', \'$[*]\' COLUMNS (v INT PATH \'$\')) AS j) AS d', ['v']])]
    #[TestWith(['9.1.0', 'SELECT x FROM (SELECT (WITH RECURSIVE r (n) AS (SELECT v FROM JSON_TABLE(\'[0]\', \'$[*]\' COLUMNS (v INT PATH \'$\')) AS j UNION ALL SELECT n + 1 FROM r WHERE n < 3) SELECT MAX(n) FROM r) AS x) AS d', ['x']])]
    #[TestWith(['9.1.0', 'SELECT n FROM (WITH RECURSIVE r (n) AS (SELECT j.v FROM JSON_TABLE(\'[0]\', \'$[*]\' COLUMNS (v INT PATH \'$\')) AS j UNION ALL SELECT n + 1 FROM r WHERE n < 3) SELECT n FROM r) AS d', ['n']])]
    #[TestWith(['9.1.0', 'WITH RECURSIVE r (n) AS (SELECT j.v FROM JSON_TABLE(\'[0]\', \'$[*]\' COLUMNS (v INT PATH \'$\')) AS j UNION ALL SELECT n + 1 FROM r WHERE n < 3) SELECT n FROM r', ['n']])]
    public function testAnalyzeBindsJsonTableInEveryQueryBlock(string $version, string $sql, array $columns): void
    {
        $semantics = new Semantics($version);
        $ddl = $semantics->analyze('CREATE TABLE t (id INT PRIMARY KEY, doc JSON)');

        $statement = $semantics->analyze($sql, [$ddl]);

        self::assertSame([], $statement->diagnostics());
        self::assertSame($columns, array_map(static fn ($field) => $field->name, $statement->fields()));
        self::assertCount(substr_count($sql, 'WITH'), $statement->withClauses());
    }

    #[TestWith(['SELECT nope FROM (SELECT j.nope FROM JSON_TABLE(\'[0]\', \'$[*]\' COLUMNS (v INT PATH \'$\')) AS j) AS d', 'Unknown column \'j.nope\'.'])]
    #[TestWith(['SELECT nope FROM JSON_TABLE(\'[0]\', \'$[*]\' COLUMNS (v INT PATH \'$\')) AS j', 'Unknown column \'nope\'.'])]
    #[TestWith(['SELECT * FROM JSON_TABLE(\'[1]\', \'$[*]\' COLUMNS (v INT PATH \'$\', NESTED PATH \'$\' COLUMNS (v INT PATH \'$\'))) AS j', 'Duplicate column name \'v\'.'])]
    #[TestWith(['SELECT * FROM JSON_TABLE(\'[0]\', \'$[*]\' COLUMNS (v INT PATH \'$\')) AS j, JSON_TABLE(\'[0]\', \'$[*]\' COLUMNS (v INT PATH \'$\')) AS j', 'Not unique table/alias: \'j\'.'])]
    #[TestWith(['SELECT t.id FROM t RIGHT JOIN JSON_TABLE(t.doc, \'$[*]\' COLUMNS (v INT PATH \'$\')) AS j ON TRUE', 'Unknown table qualifier \'t\'.'])]
    #[TestWith(['SELECT v FROM t, JSON_TABLE(t.doc, \'$[*]\' COLUMNS (v INT PATH \'$\')) AS j', 'Column \'v\' is ambiguous.'])]
    public function testInspectReportsWhatMySqlRejectsInJsonTable(string $sql, string $message): void
    {
        $semantics = new Semantics('8.0.44');
        $ddl = $semantics->analyze('CREATE TABLE t (id INT PRIMARY KEY, doc JSON, v INT)');

        self::assertSame([$message], array_map(static fn ($d) => $d->message, $semantics->inspect($sql, [$ddl])->diagnostics()));
    }

    #[TestWith(['SELECT t.id, j.v FROM t, JSON_TABLE(t.doc, \'$[*]\' COLUMNS (v INT PATH \'$\')) AS j', 't.doc'])]
    #[TestWith(['SELECT t.id, j.v FROM t JOIN JSON_TABLE(t.doc, \'$[*]\' COLUMNS (v INT PATH \'$\')) AS j ON TRUE', 't.doc'])]
    #[TestWith(['SELECT t.id, j.v FROM t LEFT JOIN JSON_TABLE(t.doc, \'$[*]\' COLUMNS (v INT PATH \'$\')) AS j ON TRUE', 't.doc'])]
    #[TestWith(['SELECT t.id, j.v FROM t CROSS JOIN JSON_TABLE(t.doc, \'$[*]\' COLUMNS (v INT PATH \'$\')) AS j', 't.doc'])]
    #[TestWith(['SELECT (SELECT j.v FROM JSON_TABLE(t.doc, \'$[*]\' COLUMNS (v INT PATH \'$\')) AS j LIMIT 1) AS x FROM t', 't.doc'])]
    #[TestWith(['SELECT t.id, d.x FROM t JOIN LATERAL (SELECT t.id AS x) AS d ON TRUE', 't.id'])]
    #[TestWith(['SELECT t.id, d.x FROM t LEFT JOIN LATERAL (SELECT t.id AS x) AS d ON TRUE', 't.id'])]
    public function testAnalyzeLetsJsonTableAndLateralDerivedTablesReadTheTablesBeforeThem(string $sql, string $reference): void
    {
        $semantics = new Semantics('8.0.44');
        $ddl = $semantics->analyze('CREATE TABLE t (id INT PRIMARY KEY, doc JSON, v INT)');

        $statement = $semantics->analyze($sql, [$ddl]);

        self::assertSame([], $statement->diagnostics());
        self::assertContains($reference, array_map(static fn ($column) => $column->qualifier . '.' . $column->name, $statement->columnReferences()));
    }

    #[TestWith(['UPDATE t JOIN o ON 1 SET v = 2'])]
    #[TestWith(['UPDATE t, o SET v = w WHERE o.t_id = t.id'])]
    public function testInspectKeepsTheUpdateClauseWhenNoAssignmentNamesATableWithKnownColumns(string $sql): void
    {
        $statement = (new Semantics())->inspect($sql);

        $update = $statement->writeClauses()[0] ?? null;
        self::assertInstanceOf(UpdateClause::class, $update);
        self::assertSame([], $update->targets);
        self::assertCount(1, $update->assignments);
    }
}
