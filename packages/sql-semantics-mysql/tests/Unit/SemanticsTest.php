<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Binding\QueryScopeKind;
use SqlSemantics\Clause\DeleteClause;
use SqlSemantics\Clause\InsertClause;
use SqlSemantics\Clause\InsertSourceKind;
use SqlSemantics\Clause\UpdateClause;
use SqlSemantics\Clause\UpsertAction;
use SqlSemantics\Platform\MySql\Mode;
use SqlSemantics\Platform\MySql\Semantics;
use SqlSemantics\Schema\GeneratedStorage;
use SqlSemantics\Schema\ReferentialAction;

#[CoversClass(Semantics::class)]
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
        self::assertCount(2, $updClause->targets);
        self::assertSame('u', $updClause->assignments[0]->qualifier);
        self::assertSame('status', $updClause->assignments[0]->column);
        self::assertSame('o.total > 100', $updClause->whereSpan?->slice($updSql));

        $delSql = 'DELETE FROM users WHERE id = 1 ORDER BY id DESC LIMIT 1';
        $delClause = $semantics->analyze($delSql, $ddl)->writeClauses()[0];
        self::assertTrue($delClause instanceof DeleteClause);
        self::assertSame('id = 1', $delClause->whereSpan?->slice($delSql));
        self::assertSame('ORDER BY id DESC', $delClause->orderBySpan?->slice($delSql));
        self::assertSame('LIMIT 1', $delClause->limitSpan?->slice($delSql));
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
}
