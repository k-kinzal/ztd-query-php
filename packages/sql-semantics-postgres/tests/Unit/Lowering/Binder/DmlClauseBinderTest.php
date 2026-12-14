<?php

declare(strict_types=1);

namespace Tests\Unit\Lowering\Binder;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SqlParser\PostgreSql\PostgreSqlParser;
use SqlSemantics\Binding\TableReference;
use SqlSemantics\Binding\TableResolutionKind;
use SqlSemantics\Clause\InsertSourceKind;
use SqlSemantics\Clause\UpsertAction;
use SqlSemantics\Platform\PostgreSql\Lowering\Binder\DmlClauseBinder;
use SqlSemantics\Platform\PostgreSql\Lowering\Binder\SelectBinder;
use SqlSemantics\Platform\PostgreSql\Lowering\NameCodec;
use SqlSemantics\QualifiedName;
use SqlSemantics\Span;

#[CoversClass(DmlClauseBinder::class)]
#[UsesClass(SelectBinder::class)]
#[UsesClass(NameCodec::class)]
final class DmlClauseBinderTest extends TestCase
{
    public function testBuildInsertClauseHandlesValuesUpsertAndReturning(): void
    {
        $sql = "INSERT INTO users (id, name) VALUES (1, 'a'), (2, 'b') ON CONFLICT (id) WHERE id > 0 DO UPDATE SET name = EXCLUDED.name WHERE users.name <> EXCLUDED.name RETURNING id";
        $stmt = (new PostgreSqlParser('pg-17.2'))->parse($sql)->find('InsertStmt')[0];
        $target = new TableReference(new Span(12, 17), new QualifiedName('public', 'users'), null, TableResolutionKind::Declared, null, null, true, 0);
        $clause = DmlClauseBinder::buildInsertClause($stmt, $target, ['id', 'name'], null, 0);

        self::assertSame(InsertSourceKind::Values, $clause->sourceKind);
        self::assertCount(2, $clause->valueRows);
        self::assertSame('1', $clause->valueRows[0]->valueSpans[0]->slice($sql));
        self::assertSame("'b'", $clause->valueRows[1]->valueSpans[1]->slice($sql));
        self::assertNotNull($clause->upsert);
        self::assertSame(UpsertAction::DoUpdate, $clause->upsert->action);
        self::assertSame(['id'], $clause->upsert->conflictColumns);
        self::assertSame('id > 0', $clause->upsert->conflictWhereSpan?->slice($sql));
        self::assertCount(1, $clause->upsert->assignments);
        self::assertSame('EXCLUDED.name', $clause->upsert->assignments[0]->valueSpan->slice($sql));
        self::assertSame('users.name <> EXCLUDED.name', $clause->upsert->whereSpan?->slice($sql));
        self::assertSame('id', $clause->returningSpan?->slice($sql));
    }

    public function testBuildUpdateClauseExtractsAssignmentsFromWhereAndReturning(): void
    {
        $sql = 'UPDATE users u SET (name, score) = (s.name, s.score) FROM staging s WHERE u.id = s.id RETURNING u.id';
        $stmt = (new PostgreSqlParser('pg-17.2'))->parse($sql)->find('UpdateStmt')[0];
        $target = new TableReference(new Span(7, 14), new QualifiedName('public', 'users'), 'u', TableResolutionKind::Declared, null, null, true, 0);
        $clause = DmlClauseBinder::buildUpdateClause($stmt, $target, null, 0);

        self::assertCount(2, $clause->assignments);
        self::assertSame('name', $clause->assignments[0]->column);
        self::assertSame('s.name', $clause->assignments[0]->valueSpan->slice($sql));
        self::assertSame('score', $clause->assignments[1]->column);
        self::assertSame('s.score', $clause->assignments[1]->valueSpan->slice($sql));
        self::assertSame('staging s', $clause->fromSpan?->slice($sql));
        self::assertSame('u.id = s.id', $clause->whereSpan?->slice($sql));
        self::assertSame('u.id', $clause->returningSpan?->slice($sql));
    }

    public function testBuildDeleteClauseExtractsUsingWhereAndReturning(): void
    {
        $sql = 'DELETE FROM users u USING banned b WHERE u.id = b.user_id RETURNING u.id';
        $stmt = (new PostgreSqlParser('pg-17.2'))->parse($sql)->find('DeleteStmt')[0];
        $target = new TableReference(new Span(12, 19), new QualifiedName('public', 'users'), 'u', TableResolutionKind::Declared, null, null, true, 0);
        $clause = DmlClauseBinder::buildDeleteClause($stmt, $target, null, 0);

        self::assertSame('banned b', $clause->fromSpan?->slice($sql));
        self::assertSame('u.id = b.user_id', $clause->whereSpan?->slice($sql));
        self::assertSame('u.id', $clause->returningSpan?->slice($sql));
    }

    public function testDirectValuesClauseDetectsPureValuesVsQuery(): void
    {
        $parser = new PostgreSqlParser('pg-17.2');

        self::assertNotNull(DmlClauseBinder::directValuesClause($parser->parse('INSERT INTO t VALUES (1)')->find('SelectStmt')[0]));
        self::assertNull(DmlClauseBinder::directValuesClause($parser->parse('INSERT INTO t SELECT 1')->find('SelectStmt')[0]));
    }

    public function testCollectValueRowsFlattensLeftRecursiveValues(): void
    {
        $sql = 'VALUES (1, 2), (3, 4), (5, 6)';
        $values = (new PostgreSqlParser('pg-17.2'))->parse($sql)->find('values_clause')[0];
        $rows = DmlClauseBinder::collectValueRows($values);

        self::assertCount(3, $rows);
        self::assertSame('1', $rows[0]->valueSpans[0]->slice($sql));
        self::assertSame('6', $rows[2]->valueSpans[1]->slice($sql));
    }

    public function testBindUpsertHandlesOnConstraintDoNothing(): void
    {
        $sql = 'INSERT INTO users (id) VALUES (1) ON CONFLICT ON CONSTRAINT pk_users DO NOTHING';
        $conflict = (new PostgreSqlParser('pg-17.2'))->parse($sql)->find('opt_on_conflict')[0];
        $upsert = DmlClauseBinder::bindUpsert($conflict);

        self::assertNotNull($upsert);
        self::assertSame(UpsertAction::DoNothing, $upsert->action);
        self::assertSame('pk_users', $upsert->conflictConstraint);
        self::assertNull(DmlClauseBinder::bindUpsert(null));
    }

    public function testCollectAssignmentsHandlesDefaultAndMultipleClauses(): void
    {
        $sql = 'UPDATE t SET a = DEFAULT, b = 2';
        $setList = (new PostgreSqlParser('pg-17.2'))->parse($sql)->find('set_clause_list')[0];
        $assignments = DmlClauseBinder::collectAssignments($setList);

        self::assertCount(2, $assignments);
        self::assertTrue($assignments[0]->isDefault);
        self::assertSame('2', $assignments[1]->valueSpan->slice($sql));
        self::assertSame([], DmlClauseBinder::collectAssignments(null));
    }

    public function testCollectSetClausesFlattensSetClauseList(): void
    {
        $setList = (new PostgreSqlParser('pg-17.2'))->parse('UPDATE t SET a = 1, b = 2, c = 3')->find('set_clause_list')[0];

        self::assertCount(3, DmlClauseBinder::collectSetClauses($setList));
    }

    public function testExtractTupleValuesExtractsImplicitRowElements(): void
    {
        $sql = 'UPDATE t SET (a, b) = (10, 20)';
        $clause = (new PostgreSqlParser('pg-17.2'))->parse($sql)->find('set_clause')[0];
        $rhs = $clause->find('c_expr')[0];
        $spans = DmlClauseBinder::extractTupleValues($rhs);

        self::assertCount(2, $spans);
        self::assertSame('10', $spans[0]->slice($sql));
        self::assertSame('20', $spans[1]->slice($sql));
        self::assertSame([], DmlClauseBinder::extractTupleValues(null));
    }

    public function testExtractWhereSpanExtractsPredicateSpan(): void
    {
        $sql = 'DELETE FROM t WHERE id = 5';
        $where = (new PostgreSqlParser('pg-17.2'))->parse($sql)->find('where_or_current_clause')[0];

        self::assertSame('id = 5', DmlClauseBinder::extractWhereSpan($where)?->slice($sql));
        self::assertNull(DmlClauseBinder::extractWhereSpan(null));
    }

    public function testExtractReturningSpanExtractsProjectionSpan(): void
    {
        $sql = 'DELETE FROM t RETURNING id, name';
        $stmt = (new PostgreSqlParser('pg-17.2'))->parse($sql)->find('DeleteStmt')[0];

        self::assertSame('id, name', DmlClauseBinder::extractReturningSpan($stmt)?->slice($sql));
    }
}
