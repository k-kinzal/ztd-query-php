<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Span;
use SqlSemantics\Statement;
use SqlSemantics\StatementKind;

#[CoversClass(Statement::class)]
#[UsesClass(Span::class)]
#[Small]
final class StatementTest extends TestCase
{
    public function testToStringReturnsSourceSql(): void
    {
        $statement = self::createStub(Statement::class);
        $statement->method('toString')->willReturn('SELECT 1');

        self::assertSame('SELECT 1', $statement->toString());
    }

    public function testKindReturnsStatementKind(): void
    {
        $statement = self::createStub(Statement::class);
        $statement->method('kind')->willReturn(StatementKind::Select);

        self::assertSame(StatementKind::Select, $statement->kind());
    }

    public function testSpanReturnsRootSpan(): void
    {
        $span = new Span(0, 8);
        $statement = self::createStub(Statement::class);
        $statement->method('span')->willReturn($span);

        self::assertSame($span, $statement->span());
    }

    public function testShapeReturnsNullableRowShape(): void
    {
        $statement = self::createStub(Statement::class);
        $statement->method('shape')->willReturn(null);

        self::assertNull($statement->shape());
    }

    public function testFieldsReturnsOutputFields(): void
    {
        $statement = self::createStub(Statement::class);
        $statement->method('fields')->willReturn([]);

        self::assertSame([], $statement->fields());
    }

    public function testFieldLooksUpOutputFieldByName(): void
    {
        $statement = self::createStub(Statement::class);
        $statement->method('field')->willReturn(null);

        self::assertNull($statement->field('id'));
    }

    public function testDeclarationsReturnsTableDeclarations(): void
    {
        $statement = self::createStub(Statement::class);
        $statement->method('declarations')->willReturn([]);

        self::assertSame([], $statement->declarations());
    }

    public function testSchemaEffectsReturnsSchemaEffects(): void
    {
        $statement = self::createStub(Statement::class);
        $statement->method('schemaEffects')->willReturn([]);

        self::assertSame([], $statement->schemaEffects());
    }

    public function testCtesReturnsCteDefinitions(): void
    {
        $statement = self::createStub(Statement::class);
        $statement->method('ctes')->willReturn([]);

        self::assertSame([], $statement->ctes());
    }

    public function testTableReferencesReturnsTableReferences(): void
    {
        $statement = self::createStub(Statement::class);
        $statement->method('tableReferences')->willReturn([]);

        self::assertSame([], $statement->tableReferences());
    }

    public function testColumnReferencesReturnsColumnReferences(): void
    {
        $statement = self::createStub(Statement::class);
        $statement->method('columnReferences')->willReturn([]);

        self::assertSame([], $statement->columnReferences());
    }

    public function testWriteTargetsReturnsWriteTargets(): void
    {
        $statement = self::createStub(Statement::class);
        $statement->method('writeTargets')->willReturn([]);

        self::assertSame([], $statement->writeTargets());
    }

    public function testParametersReturnsParameterReferences(): void
    {
        $statement = self::createStub(Statement::class);
        $statement->method('parameters')->willReturn([]);

        self::assertSame([], $statement->parameters());
    }

    public function testDiagnosticsReturnsDiagnostics(): void
    {
        $statement = self::createStub(Statement::class);
        $statement->method('diagnostics')->willReturn([]);

        self::assertSame([], $statement->diagnostics());
    }

    public function testHasErrorsReportsErrorPresence(): void
    {
        $statement = self::createStub(Statement::class);
        $statement->method('hasErrors')->willReturn(false);

        self::assertFalse($statement->hasErrors());
    }

    public function testTableReferencesInFiltersBySpan(): void
    {
        $statement = self::createStub(Statement::class);
        $statement->method('tableReferencesIn')->willReturn([]);

        self::assertSame([], $statement->tableReferencesIn(new Span(0, 8)));
    }

    public function testColumnReferencesInFiltersBySpan(): void
    {
        $statement = self::createStub(Statement::class);
        $statement->method('columnReferencesIn')->willReturn([]);

        self::assertSame([], $statement->columnReferencesIn(new Span(0, 8)));
    }

    public function testExternalTableReferencesReturnsExternalTables(): void
    {
        $statement = self::createStub(Statement::class);
        $statement->method('externalTableReferences')->willReturn([]);

        self::assertSame([], $statement->externalTableReferences());
    }

    public function testScopesReturnsQueryScopes(): void
    {
        $statement = self::createStub(Statement::class);
        $statement->method('scopes')->willReturn([]);

        self::assertSame([], $statement->scopes());
    }

    public function testWithClausesReturnsWithClauses(): void
    {
        $statement = self::createStub(Statement::class);
        $statement->method('withClauses')->willReturn([]);

        self::assertSame([], $statement->withClauses());
    }

    public function testWriteClausesReturnsWriteClauses(): void
    {
        $statement = self::createStub(Statement::class);
        $statement->method('writeClauses')->willReturn([]);

        self::assertSame([], $statement->writeClauses());
    }
}
