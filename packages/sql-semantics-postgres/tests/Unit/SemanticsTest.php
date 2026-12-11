<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Binding\ColumnResolutionKind;
use SqlSemantics\Binding\TableResolutionKind;
use SqlSemantics\Binding\WriteKind;
use SqlSemantics\Diagnostic\DiagnosticCode;
use SqlSemantics\Platform\PostgreSql\Contract\SemanticException;
use SqlSemantics\Platform\PostgreSql\Semantics;
use SqlSemantics\Schema\SchemaEffectKind;
use SqlSemantics\StatementKind;

#[CoversClass(Semantics::class)]
final class SemanticsTest extends TestCase
{
    public function testProfileReturnsLanguageProfile(): void
    {
        $semantics = new Semantics('pg-16.6');

        self::assertSame('pg-16.6', $semantics->profile()->grammar->value);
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
}
