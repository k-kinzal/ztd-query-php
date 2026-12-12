<?php

declare(strict_types=1);

namespace Tests\Unit\Lowering\Binder;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SqlParser\PostgreSql\PostgreSqlParser;
use SqlSemantics\Binding\TableReference;
use SqlSemantics\Binding\TableResolutionKind;
use SqlSemantics\Clause\MergeActionKind;
use SqlSemantics\Platform\PostgreSql\Lowering\Binder\MergeClauseBinder;
use SqlSemantics\QualifiedName;
use SqlSemantics\Span;

#[CoversClass(MergeClauseBinder::class)]
final class MergeClauseBinderTest extends TestCase
{
    public function testBuildMergeClauseExtractsSourceOnAndWhenClauses(): void
    {
        $sql = 'MERGE INTO users u USING staging s ON u.id = s.id WHEN MATCHED AND s.deleted THEN DELETE WHEN MATCHED THEN UPDATE SET name = s.name WHEN NOT MATCHED THEN INSERT (id, name) VALUES (s.id, s.name) RETURNING u.id';
        $stmt = (new PostgreSqlParser('pg-17.2'))->parse($sql)->find('MergeStmt')[0];
        $target = new TableReference(new Span(11, 18), new QualifiedName('public', 'users'), 'u', TableResolutionKind::Declared, null, null, true, 0);
        $source = new TableReference(new Span(25, 34), new QualifiedName('public', 'staging'), 's', TableResolutionKind::Declared, null, null, false, 0);
        $clause = MergeClauseBinder::buildMergeClause($stmt, $target, $source, null, 0);

        self::assertSame('staging s', $clause->sourceSpan->slice($sql));
        self::assertSame($source, $clause->sourceTable);
        self::assertSame('u.id = s.id', $clause->onSpan->slice($sql));
        self::assertCount(3, $clause->whenClauses);
        self::assertSame(MergeActionKind::Delete, $clause->whenClauses[0]->action);
        self::assertTrue($clause->whenClauses[0]->matched);
        self::assertSame('s.deleted', $clause->whenClauses[0]->conditionSpan?->slice($sql));
        self::assertSame(MergeActionKind::Update, $clause->whenClauses[1]->action);
        self::assertSame('s.name', $clause->whenClauses[1]->assignments[0]->valueSpan->slice($sql));
        self::assertSame(MergeActionKind::Insert, $clause->whenClauses[2]->action);
        self::assertFalse($clause->whenClauses[2]->matched);
        self::assertSame(['id', 'name'], $clause->whenClauses[2]->targetColumns);
        self::assertSame('s.id', $clause->whenClauses[2]->valueSpans[0]->slice($sql));
        self::assertSame('u.id', $clause->returningSpan?->slice($sql));
    }

    public function testCollectMergeWhenClausesFlattensList(): void
    {
        $sql = 'MERGE INTO t USING s ON t.id = s.id WHEN MATCHED THEN DO NOTHING WHEN NOT MATCHED THEN DO NOTHING';
        $list = (new PostgreSqlParser('pg-17.2'))->parse($sql)->find('merge_when_list')[0];

        self::assertCount(2, MergeClauseBinder::collectMergeWhenClauses($list));
        self::assertSame([], MergeClauseBinder::collectMergeWhenClauses(null));
    }

    public function testBindMergeWhenClauseHandlesDoNothing(): void
    {
        $sql = 'MERGE INTO t USING s ON t.id = s.id WHEN MATCHED THEN DO NOTHING';
        $when = (new PostgreSqlParser('pg-17.2'))->parse($sql)->find('merge_when_clause')[0];
        $bound = MergeClauseBinder::bindMergeWhenClause($when);

        self::assertTrue($bound->matched);
        self::assertSame(MergeActionKind::DoNothing, $bound->action);
    }
}
