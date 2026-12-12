<?php

declare(strict_types=1);

namespace Tests\Unit\Rewrite;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Clause\InsertClause;
use SqlSemantics\Clause\MergeClause;
use Tests\Fake\AnalyzedSql;
use Tests\Fake\SeededRewriter;
use ZtdQuery\Exception\InvalidStatementException;
use ZtdQuery\Exception\UnknownSchemaException;
use ZtdQuery\Exception\UnsupportedSqlException;
use ZtdQuery\Platform\Postgres\Rewrite\StatementRewriter;
use ZtdQuery\Platform\Postgres\Sql\Analysis\StatementTokens;
use ZtdQuery\Rewrite\AffectedRowsMode;
use ZtdQuery\Rewrite\QueryKind;
use ZtdQuery\Shadow\Mutation\Row\UpdateMutation;
use ZtdQuery\Shadow\Mutation\Table\CreateTableAsSelectMutation;
use ZtdQuery\Shadow\Mutation\Table\SynchronizeMutation;
use ZtdQuery\Shadow\Mutation\Table\TruncateMutation;

#[CoversClass(StatementRewriter::class)]
final class StatementRewriterTest extends TestCase
{
    private const SHADOW = 'WITH "users" AS MATERIALIZED (SELECT CAST(\'7\' AS INTEGER) AS "id", CAST(\'Ada\' AS TEXT) AS "name")';

    public function testRewriteStatementReadsTheShadowRows(): void
    {
        [$rewriter] = SeededRewriter::withUsers();

        $plan = $rewriter->rewriteStatement('SELECT id FROM users WHERE id > 0', 'SELECT id FROM users WHERE id > 0');

        self::assertSame(QueryKind::READ, $plan->kind());
        self::assertSame(self::SHADOW . "\nSELECT id FROM users WHERE id > 0", $plan->sql());
        self::assertNull($plan->mutation());
    }

    public function testRewriteStatementSimulatesWritesWithoutApplyingThem(): void
    {
        [$rewriter, , $store] = SeededRewriter::withUsers();

        $plan = $rewriter->rewriteStatement('UPDATE users SET id = id + 1', 'UPDATE users SET id = id + 1');

        self::assertSame(QueryKind::WRITE_SIMULATED, $plan->kind());
        self::assertInstanceOf(UpdateMutation::class, $plan->mutation());
        self::assertSame([['id' => 7, 'name' => 'Ada']], $store->get('users'));
    }

    public function testRewriteStatementRejectsUnknownReadSources(): void
    {
        [$rewriter] = SeededRewriter::withUsers();

        $this->expectException(UnknownSchemaException::class);

        $rewriter->rewriteStatement('SELECT * FROM missing', 'SELECT * FROM missing');
    }

    public function testRewriteStatementRejectsWritesTheDatabaseWouldReject(): void
    {
        [$rewriter] = SeededRewriter::withUsers();

        $this->expectException(InvalidStatementException::class);
        $this->expectExceptionMessage('Column "nope" of relation "users" does not exist');

        $rewriter->rewriteStatement('UPDATE users SET nope = 1', 'UPDATE users SET nope = 1');
    }

    public function testRewriteStatementRunsExplainAsWritten(): void
    {
        [$rewriter] = SeededRewriter::withUsers();

        $plan = $rewriter->rewriteStatement('EXPLAIN SELECT 1', 'EXPLAIN SELECT 1');

        self::assertSame(QueryKind::READ, $plan->kind());
        self::assertSame('EXPLAIN SELECT 1', $plan->sql());
    }

    public function testRewriteStatementRefusesAStatementItCannotAnalyze(): void
    {
        [$rewriter] = SeededRewriter::withUsers();

        $this->expectException(UnsupportedSqlException::class);
        $this->expectExceptionMessage('Cannot analyze');

        $rewriter->rewriteStatement('SELEC 1', 'SELEC 1');
    }

    public function testReadReturnsSqlReadingTheShadowRows(): void
    {
        [$rewriter] = SeededRewriter::withUsers();

        $sql = $rewriter->read(AnalyzedSql::onUsers('SELECT public.users.id FROM public.users'));

        self::assertSame(self::SHADOW . "\nSELECT users.id FROM users", $sql);
    }

    public function testWriteReturnsTheRowsAnUpdateWouldWrite(): void
    {
        [$rewriter] = SeededRewriter::withUsers();
        $sql = 'UPDATE users SET id = id + 1 RETURNING id';

        $plan = $rewriter->write(AnalyzedSql::onUsers($sql), $sql);

        self::assertSame(QueryKind::WRITE_SIMULATED, $plan->kind());
        self::assertNotNull($plan->returningProjection());
        self::assertSame(AffectedRowsMode::Matched, $plan->affectedRowsMode());
        self::assertSame(self::SHADOW . "\n" . 'SELECT id + 1 AS "id", "users"."name", "users"."id" AS "__ztd_original_id" FROM "users"', $plan->sql());
    }

    public function testWriteRefusesADataModifyingWith(): void
    {
        [$rewriter] = SeededRewriter::withUsers();
        $sql = 'WITH d AS (DELETE FROM users RETURNING id) UPDATE users SET name = \'x\' WHERE id IN (SELECT id FROM d)';

        $this->expectException(UnsupportedSqlException::class);

        $rewriter->write(AnalyzedSql::onUsers($sql), $sql);
    }

    public function testInsertProjectsTheInsertedRow(): void
    {
        [$rewriter] = SeededRewriter::withUsers();
        $sql = "INSERT INTO users VALUES (8, 'Bo')";
        $statement = AnalyzedSql::onUsers($sql);
        $insert = $statement->writeClauses()[0];
        self::assertInstanceOf(InsertClause::class, $insert);
        [$relations, , $source] = $rewriter->shadowed($statement);

        $select = $rewriter->insert($statement, $insert, $relations, $source, $sql);

        self::assertSame('SELECT CAST(8 AS INTEGER) AS "id", CAST(\'Bo\' AS TEXT) AS "name"', $select->select);
    }

    public function testSchemaChangeReadsTheRowsOfCreateTableAsSelect(): void
    {
        [$rewriter] = SeededRewriter::withUsers();
        $sql = 'CREATE TABLE copy AS SELECT id FROM users';

        $plan = $rewriter->schemaChange(AnalyzedSql::onUsers($sql), $sql, $sql);

        self::assertSame(QueryKind::DDL_SIMULATED, $plan->kind());
        self::assertInstanceOf(CreateTableAsSelectMutation::class, $plan->mutation());
        self::assertSame(self::SHADOW . "\nSELECT id FROM users", $plan->sql());
    }

    public function testSchemaChangeRefusesAlterTable(): void
    {
        [$rewriter] = SeededRewriter::withUsers();
        $sql = 'ALTER TABLE users ADD COLUMN age INTEGER';

        $this->expectException(UnsupportedSqlException::class);
        $this->expectExceptionMessage('ALTER TABLE');

        $rewriter->schemaChange(AnalyzedSql::onUsers($sql), $sql, $sql);
    }

    public function testShadowedEditsTheSourceToReadTheShadow(): void
    {
        [$rewriter] = SeededRewriter::withUsers();

        [$relations, $shadowed] = $rewriter->shadowed(AnalyzedSql::onUsers('SELECT public.users.id FROM public.users'));

        self::assertTrue($relations->has('users'));
        self::assertSame([], $shadowed->declaredNames());
        self::assertSame('SELECT users.id FROM users', $shadowed->read([]));
    }

    public function testMergeSelectsTheRowsAMergeLeavesInItsTarget(): void
    {
        [$rewriter] = SeededRewriter::withUsers();
        $sql = "MERGE INTO users t USING (SELECT 7 AS id) s ON t.id = s.id WHEN MATCHED THEN UPDATE SET name = 'Bo'";
        $statement = AnalyzedSql::onUsers($sql);
        $merge = $statement->writeClauses()[0];
        self::assertInstanceOf(MergeClause::class, $merge);
        [$relations, , $source] = $rewriter->shadowed($statement);

        $select = $rewriter->merge($merge, $relations, $source, new StatementTokens($statement), $sql);

        self::assertStringContainsString('\'Bo\' AS "name" FROM "users" AS "t" JOIN (SELECT 7 AS id) s ON (t.id = s.id)', $select->select);
    }

    public function testMergeIsPlannedAsASynchronizationCountingChangedRows(): void
    {
        [$rewriter] = SeededRewriter::withUsers();
        $sql = "MERGE INTO users t USING (SELECT 7 AS id) s ON t.id = s.id WHEN MATCHED THEN UPDATE SET name = 'Bo'";

        $plan = $rewriter->write(AnalyzedSql::onUsers($sql), $sql);

        self::assertInstanceOf(SynchronizeMutation::class, $plan->mutation());
        self::assertSame(AffectedRowsMode::Changed, $plan->affectedRowsMode());
    }

    public function testTruncateEmptiesTheTableWithoutReadingRows(): void
    {
        [$rewriter] = SeededRewriter::withUsers();
        $sql = 'TRUNCATE users';

        $plan = $rewriter->truncate(AnalyzedSql::onUsers($sql), $sql);

        self::assertSame('SELECT 1 WHERE FALSE', $plan->sql());
        self::assertInstanceOf(TruncateMutation::class, $plan->mutation());
    }
}
