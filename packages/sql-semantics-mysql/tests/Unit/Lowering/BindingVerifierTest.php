<?php

declare(strict_types=1);

namespace Tests\Unit\Lowering;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use SqlSemantics\Binding\QueryScope;
use SqlSemantics\Binding\QueryScopeKind;
use SqlSemantics\Binding\TableReference;
use SqlSemantics\Binding\TableResolutionKind;
use SqlSemantics\Binding\WriteKind;
use SqlSemantics\Binding\WriteTarget;
use SqlSemantics\Platform\MySql\Lowering\BindingVerifier;
use SqlSemantics\Platform\MySql\Semantics;
use SqlSemantics\QualifiedName;
use SqlSemantics\Span;
use SqlSemantics\StatementAnalysis;
use SqlSemantics\StatementKind;

#[CoversClass(BindingVerifier::class)]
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
}
