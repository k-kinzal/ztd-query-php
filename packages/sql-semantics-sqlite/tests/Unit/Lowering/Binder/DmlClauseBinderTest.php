<?php

declare(strict_types=1);

namespace Tests\Unit\Lowering\Binder;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Binding\Field;
use SqlSemantics\Binding\RowShape;
use SqlSemantics\Clause\InsertSourceKind;
use SqlSemantics\Clause\UpsertAction;
use SqlSemantics\Nullability;
use SqlSemantics\Platform\Sqlite\Contract\GrammarRelease;
use SqlSemantics\Platform\Sqlite\Contract\LanguageProfile;
use SqlSemantics\Platform\Sqlite\Contract\ParameterStyle;
use SqlSemantics\Platform\Sqlite\Lowering\Binder\DmlBinder;
use SqlSemantics\Platform\Sqlite\Lowering\Binder\DmlClauseBinder;
use SqlSemantics\Platform\Sqlite\Lowering\Binder\ExprBinder;
use SqlSemantics\Platform\Sqlite\Lowering\Binder\ExprClauseBinder;
use SqlSemantics\Platform\Sqlite\Lowering\Binder\FromBinder;
use SqlSemantics\Platform\Sqlite\Lowering\Binder\Scope;
use SqlSemantics\Platform\Sqlite\Lowering\Binder\SelectBinder;
use SqlSemantics\Platform\Sqlite\Lowering\Binder\TableConstraintBinder;
use SqlSemantics\Platform\Sqlite\Lowering\Binder\VisibleRelation;
use SqlSemantics\Platform\Sqlite\Lowering\NameCodec;
use SqlSemantics\Platform\Sqlite\Lowering\StatementAnalysisBuilder;
use SqlSemantics\Platform\Sqlite\Platform;
use SqlSemantics\Schema\Catalog;
use SqlSemantics\Span;
use SqlSemantics\TypeCategory;
use SqlSemantics\TypeHint;

#[CoversClass(DmlClauseBinder::class)]
#[UsesClass(GrammarRelease::class)]
#[UsesClass(LanguageProfile::class)]
#[UsesClass(DmlBinder::class)]
#[UsesClass(ExprBinder::class)]
#[UsesClass(ExprClauseBinder::class)]
#[UsesClass(FromBinder::class)]
#[UsesClass(Scope::class)]
#[UsesClass(TableConstraintBinder::class)]
#[UsesClass(VisibleRelation::class)]
#[UsesClass(NameCodec::class)]
#[UsesClass(StatementAnalysisBuilder::class)]
#[UsesClass(Platform::class)]
#[UsesClass(SelectBinder::class)]
final class DmlClauseBinderTest extends TestCase
{
    public function testExtractInsertSourceClassifiesValuesQueryAndDefaultValues(): void
    {
        $platform = Platform::shared();
        $profile = $platform->profile(null, null, ParameterStyle::Native);

        $sql1 = "INSERT INTO t (a, b) VALUES (1, 'x'), (2, 'y')";
        $cmd1 = $platform->parser($profile)->parse($sql1)->find('cmd')[0];
        [$kind1, $rows1, $src1] = DmlClauseBinder::extractInsertSource($cmd1, NameCodec::childNode($cmd1, 'select'));
        self::assertSame(InsertSourceKind::Values, $kind1);
        self::assertCount(2, $rows1);
        self::assertNull($src1);
        self::assertSame("'x'", trim($rows1[0]->valueSpans[1]->slice($sql1)));
        self::assertSame('2', trim($rows1[1]->valueSpans[0]->slice($sql1)));

        $sql2 = 'INSERT INTO t (a) SELECT a FROM s';
        $cmd2 = $platform->parser($profile)->parse($sql2)->find('cmd')[0];
        [$kind2, $rows2, $src2] = DmlClauseBinder::extractInsertSource($cmd2, NameCodec::childNode($cmd2, 'select'));
        self::assertSame(InsertSourceKind::Query, $kind2);
        self::assertSame([], $rows2);
        self::assertNotNull($src2);
        self::assertSame('SELECT a FROM s', trim($src2->slice($sql2)));

        $sql3 = 'INSERT INTO t DEFAULT VALUES';
        $cmd3 = $platform->parser($profile)->parse($sql3)->find('cmd')[0];
        [$kind3] = DmlClauseBinder::extractInsertSource($cmd3, NameCodec::childNode($cmd3, 'select'));
        self::assertSame(InsertSourceKind::DefaultValues, $kind3);
    }

    public function testExtractValuesRowsExtractsSingleTuple(): void
    {
        $platform = Platform::shared();
        $profile = $platform->profile(null, null, ParameterStyle::Native);
        $sql = 'INSERT INTO t (a, b) VALUES (10, 20)';
        $values = $platform->parser($profile)->parse($sql)->find('values')[0];

        $rows = DmlClauseBinder::extractValuesRows($values);

        self::assertCount(1, $rows);
        self::assertSame('10', trim($rows[0]->valueSpans[0]->slice($sql)));
        self::assertSame('20', trim($rows[0]->valueSpans[1]->slice($sql)));
    }

    public function testExtractMultiValuesRowsExtractsMultipleTuples(): void
    {
        $platform = Platform::shared();
        $profile = $platform->profile(null, null, ParameterStyle::Native);
        $sql = 'INSERT INTO t (a) VALUES (1), (2), (3)';
        $mvalues = $platform->parser($profile)->parse($sql)->find('mvalues')[0];

        $rows = DmlClauseBinder::extractMultiValuesRows($mvalues);

        self::assertCount(3, $rows);
        self::assertSame('3', trim($rows[2]->valueSpans[0]->slice($sql)));
    }

    public function testCollectExprSpansCollectsEachExpressionSpan(): void
    {
        $platform = Platform::shared();
        $profile = $platform->profile(null, null, ParameterStyle::Native);
        $sql = 'INSERT INTO t VALUES (1, 2, 3)';
        $list = $platform->parser($profile)->parse($sql)->find('nexprlist')[0];

        self::assertCount(3, DmlClauseBinder::collectExprSpans($list));
    }

    public function testBindAssignmentsReadsSetList(): void
    {
        $platform = Platform::shared();
        $profile = $platform->profile(null, null, ParameterStyle::Native);
        $sql = "UPDATE t SET a = 10, b = 'hi' WHERE a = 1";
        $setList = $platform->parser($profile)->parse($sql)->find('setlist')[0];
        $rel = new VisibleRelation('t', new RowShape([
            new Field('a', new Span(0, 1), new TypeHint(TypeCategory::Integer), Nullability::NonNull),
            new Field('b', new Span(0, 1), new TypeHint(TypeCategory::Text), Nullability::Nullable),
        ], true));
        $scope = (new Scope(new Catalog([], ['main'], true, false, 'main')))->withRelation($rel);

        [$cols, $assignments] = DmlClauseBinder::bindAssignments($setList, $rel, $scope, new StatementAnalysisBuilder(), $sql);

        self::assertSame(['a', 'b'], $cols);
        self::assertCount(2, $assignments);
        self::assertSame('10', trim($assignments[0]->valueSpan->slice($sql)));
        self::assertSame("'hi'", trim($assignments[1]->valueSpan->slice($sql)));
    }

    public function testBindUpsertClauseHandlesDoUpdateAndDoNothing(): void
    {
        $platform = Platform::shared();
        $profile = $platform->profile(null, null, ParameterStyle::Native);
        $rel = new VisibleRelation('t', new RowShape([
            new Field('id', new Span(0, 2), new TypeHint(TypeCategory::Integer), Nullability::NonNull),
            new Field('v', new Span(0, 1), new TypeHint(TypeCategory::Integer), Nullability::Nullable),
        ], true));
        $scope = new Scope(new Catalog([], ['main'], true, false, 'main'));

        $sql1 = 'INSERT INTO t (id, v) VALUES (1, 2) ON CONFLICT (id) DO UPDATE SET v = excluded.v WHERE t.v < excluded.v RETURNING id, v';
        $upsert1 = $platform->parser($profile)->parse($sql1)->find('upsert')[0];
        [$clause1, $ret1] = DmlClauseBinder::bindUpsertClause($upsert1, $scope, $rel, new StatementAnalysisBuilder(), $sql1);
        self::assertNotNull($clause1);
        self::assertSame(UpsertAction::DoUpdate, $clause1->action);
        self::assertSame(['id'], $clause1->conflictColumns);
        self::assertCount(1, $clause1->assignments);
        self::assertSame('v', $clause1->assignments[0]->column);
        self::assertNotNull($clause1->whereSpan);
        self::assertSame('t.v < excluded.v', trim($clause1->whereSpan->slice($sql1)));
        self::assertNotNull($ret1);
        self::assertSame('id, v', trim($ret1->slice($sql1)));

        $sql2 = 'INSERT INTO t (id) VALUES (1) ON CONFLICT (id) DO NOTHING';
        $upsert2 = $platform->parser($profile)->parse($sql2)->find('upsert')[0];
        [$clause2, $ret2] = DmlClauseBinder::bindUpsertClause($upsert2, $scope, $rel, new StatementAnalysisBuilder(), $sql2);
        self::assertNotNull($clause2);
        self::assertSame(UpsertAction::DoNothing, $clause2->action);
        self::assertNull($ret2);
    }

    public function testBindConflictBranchBindsConflictPredicate(): void
    {
        $platform = Platform::shared();
        $profile = $platform->profile(null, null, ParameterStyle::Native);
        $rel = new VisibleRelation('t', new RowShape([
            new Field('id', new Span(0, 2), new TypeHint(TypeCategory::Integer), Nullability::NonNull),
        ], true));
        $scope = new Scope(new Catalog([], ['main'], true, false, 'main'));
        $targetScope = $scope->withRelation($rel);
        $sql = 'INSERT INTO t (id) VALUES (1) ON CONFLICT (id) WHERE id > 0 DO NOTHING';
        $upsert = $platform->parser($profile)->parse($sql)->find('upsert')[0];

        [$clause] = DmlClauseBinder::bindConflictBranch($upsert, $scope, $targetScope, $rel, new StatementAnalysisBuilder(), $sql);

        self::assertNotNull($clause);
        self::assertNotNull($clause->conflictWhereSpan);
        self::assertSame('id > 0', trim($clause->conflictWhereSpan->slice($sql)));
    }

    public function testPartitionUpsertWheresSeparatesConflictAndUpdatePredicates(): void
    {
        $platform = Platform::shared();
        $profile = $platform->profile(null, null, ParameterStyle::Native);
        $omitted = $platform->parser($profile)->parse('INSERT INTO t VALUES (1) ON CONFLICT DO UPDATE SET v = excluded.v WHERE excluded.id > 0')->find('upsert')[0];
        [$conflictWhere, $updateWhere] = DmlClauseBinder::partitionUpsertWheres($omitted);

        self::assertNull($conflictWhere);
        self::assertNotNull($updateWhere);
    }

    public function testBindOptionalWhereReturnsPredicateSpanOrNull(): void
    {
        $platform = Platform::shared();
        $profile = $platform->profile(null, null, ParameterStyle::Native);
        $scope = new Scope(new Catalog([], ['main'], true, false, 'main'));
        $sql = 'SELECT 1 FROM t WHERE 1 = 1';
        $whereOpt = $platform->parser($profile)->parse($sql)->find('where_opt')[0];

        $span = DmlClauseBinder::bindOptionalWhere($whereOpt, $scope, new StatementAnalysisBuilder(), $sql);

        self::assertNotNull($span);
        self::assertSame('1 = 1', trim($span->slice($sql)));
        self::assertNull(DmlClauseBinder::bindOptionalWhere(null, $scope, new StatementAnalysisBuilder(), $sql));
    }

    public function testClassifyInsertCmdDetectsReplaceAndIgnore(): void
    {
        $platform = Platform::shared();
        $profile = $platform->profile(null, null, ParameterStyle::Native);

        $ignoreCmd = $platform->parser($profile)->parse('INSERT OR IGNORE INTO t VALUES (1)')->find('cmd')[0];
        $replaceCmd = $platform->parser($profile)->parse('REPLACE INTO t VALUES (1)')->find('cmd')[0];
        $plainCmd = $platform->parser($profile)->parse('INSERT INTO t VALUES (1)')->find('cmd')[0];

        self::assertSame([false, true], DmlClauseBinder::classifyInsertCmd(NameCodec::childNode($ignoreCmd, 'insert_cmd')));
        self::assertSame([true, false], DmlClauseBinder::classifyInsertCmd(NameCodec::childNode($replaceCmd, 'insert_cmd')));
        self::assertSame([false, false], DmlClauseBinder::classifyInsertCmd(NameCodec::childNode($plainCmd, 'insert_cmd')));
    }

    public function testFirstTokenAndLastTokenFindDirectTokens(): void
    {
        $platform = Platform::shared();
        $profile = $platform->profile(null, null, ParameterStyle::Native);
        $values = $platform->parser($profile)->parse('INSERT INTO t VALUES (1, 2)')->find('values')[0];

        self::assertNotNull(DmlClauseBinder::firstToken($values, 'LP'));
        self::assertNotNull(DmlClauseBinder::lastToken($values, 'RP'));
        self::assertNull(DmlClauseBinder::firstToken($values, 'NONEXISTENT'));
        self::assertNull(DmlClauseBinder::lastToken($values, 'NONEXISTENT'));
    }

    public function testLastTokenReturnsRightmostMatchingToken(): void
    {
        $platform = Platform::shared();
        $profile = $platform->profile(null, null, ParameterStyle::Native);
        $values = $platform->parser($profile)->parse('INSERT INTO t VALUES (1, 2)')->find('values')[0];

        self::assertSame(')', DmlClauseBinder::lastToken($values, 'RP')?->text);
    }

    public function testBindAssignmentBindsTheColumnsOneLevelAssigns(): void
    {
        $platform = Platform::shared();
        $sql = 'UPDATE t SET a = 1, (a, b) = (2, 3)';
        $setList = $platform->parser($platform->profile(null, null, ParameterStyle::Native))->parse($sql)->find('setlist')[0] ?? null;
        self::assertNotNull($setList);
        $rel = new VisibleRelation('t', new RowShape([
            new Field('a', new Span(0, 1), new TypeHint(TypeCategory::Integer), Nullability::NonNull),
            new Field('b', new Span(0, 1), new TypeHint(TypeCategory::Text), Nullability::Nullable),
        ], true));
        $scope = (new Scope(new Catalog([], ['main'], true, false, 'main')))->withRelation($rel);

        $assignments = DmlClauseBinder::bindAssignment($setList, $rel, $scope, new StatementAnalysisBuilder(), $sql);

        self::assertSame(['a', 'b'], array_map(static fn ($assignment): string => $assignment->column, $assignments));
        self::assertSame('(2, 3)', $assignments[0]->valueSpan->slice($sql));
    }
}
