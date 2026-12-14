<?php

declare(strict_types=1);

namespace Tests\Unit\Lowering\Binder;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Binding\CteDefinition;
use SqlSemantics\Binding\Field;
use SqlSemantics\Binding\RowShape;
use SqlSemantics\Nullability;
use SqlSemantics\Platform\Sqlite\Contract\AnalysisException;
use SqlSemantics\Platform\Sqlite\Contract\GrammarRelease;
use SqlSemantics\Platform\Sqlite\Contract\LanguageProfile;
use SqlSemantics\Platform\Sqlite\Contract\ParameterStyle;
use SqlSemantics\Platform\Sqlite\Lowering\Binder\CteBinder;
use SqlSemantics\Platform\Sqlite\Lowering\Binder\ExprBinder;
use SqlSemantics\Platform\Sqlite\Lowering\Binder\FromBinder;
use SqlSemantics\Platform\Sqlite\Lowering\Binder\Scope;
use SqlSemantics\Platform\Sqlite\Lowering\Binder\SelectBinder;
use SqlSemantics\Platform\Sqlite\Lowering\Binder\VisibleRelation;
use SqlSemantics\Platform\Sqlite\Lowering\NameCodec;
use SqlSemantics\Platform\Sqlite\Lowering\StatementAnalysisBuilder;
use SqlSemantics\Platform\Sqlite\Platform;
use SqlSemantics\Schema\Catalog;
use SqlSemantics\Span;
use SqlSemantics\TypeCategory;
use SqlSemantics\TypeHint;

#[CoversClass(CteBinder::class)]
#[UsesClass(GrammarRelease::class)]
#[UsesClass(LanguageProfile::class)]
#[UsesClass(ExprBinder::class)]
#[UsesClass(FromBinder::class)]
#[UsesClass(Scope::class)]
#[UsesClass(SelectBinder::class)]
#[UsesClass(VisibleRelation::class)]
#[UsesClass(NameCodec::class)]
#[UsesClass(StatementAnalysisBuilder::class)]
#[UsesClass(Platform::class)]
final class CteBinderTest extends TestCase
{
    public function testBindWithClauseRecordsRecursiveCte(): void
    {
        $platform = Platform::shared();
        $profile = $platform->profile(null, null, ParameterStyle::Native);
        $sql = 'WITH RECURSIVE cnt(n) AS (SELECT 1 UNION ALL SELECT n + 1 FROM cnt WHERE n < 5) DELETE FROM t WHERE id IN (SELECT n FROM cnt)';
        $with = $platform->parser($profile)->parse($sql)->find('with')[0] ?? null;
        self::assertNotNull($with);
        $builder = new StatementAnalysisBuilder();
        $scope = CteBinder::bindWithClause($with, new Scope(new Catalog([], ['main'], true, false, 'main')), $builder, $sql);

        self::assertNotNull($scope->findCte('cnt'));
        self::assertCount(1, $builder->build()->ctes);
    }

    public function testOwnCtesKeepsTheCtesOfTheClauseScope(): void
    {
        $shape = new RowShape([], false);
        $outer = new CteDefinition(new Span(5, 40), new Span(11, 39), 'c', false, [], $shape, scopeId: 1);
        $nested = new CteDefinition(new Span(20, 30), new Span(26, 29), 'd', false, [], $shape, scopeId: 3);

        self::assertSame([$outer], CteBinder::ownCtes([$nested, $outer], 1));
        self::assertSame([], CteBinder::ownCtes([$nested], 1));
    }

    public function testBindWqListBindsCteList(): void
    {
        $platform = Platform::shared();
        $profile = $platform->profile(null, null, ParameterStyle::Native);
        $sql = 'WITH RECURSIVE cnt(n) AS (SELECT 1 UNION ALL SELECT n + 1 FROM cnt WHERE n < 5) SELECT n FROM cnt';
        $wqList = $platform->parser($profile)->parse($sql)->find('wqlist')[0] ?? null;
        self::assertNotNull($wqList);
        $scope = CteBinder::bindWqList($wqList, true, new Scope(new Catalog([], ['main'], true, false, 'main')), new StatementAnalysisBuilder(), $sql);

        self::assertNotNull($scope->findCte('cnt'));
    }

    public function testBindWqItemBindsSingleCteItem(): void
    {
        $platform = Platform::shared();
        $profile = $platform->profile(null, null, ParameterStyle::Native);
        $sql = 'WITH RECURSIVE cnt(n) AS (SELECT 1 UNION ALL SELECT n + 1 FROM cnt WHERE n < 5) SELECT n FROM cnt';
        $wqItem = $platform->parser($profile)->parse($sql)->find('wqitem')[0] ?? null;
        self::assertNotNull($wqItem);
        $scope = CteBinder::bindWqItem($wqItem, true, new Scope(new Catalog([], ['main'], true, false, 'main')), new StatementAnalysisBuilder(), $sql);

        self::assertNotNull($scope->findCte('cnt'));
    }

    public function testCteNameReturnsTheUnquotedName(): void
    {
        $platform = Platform::shared();
        $sql = 'WITH "c d" AS (SELECT 1) SELECT 2';
        $wqItem = $platform->parser($platform->profile(null, null, ParameterStyle::Native))->parse($sql)->find('wqitem')[0] ?? null;
        self::assertNotNull($wqItem);

        self::assertSame('c d', CteBinder::cteName($wqItem));
    }

    public function testCteNameRefusesAZeroLengthName(): void
    {
        $platform = Platform::shared();
        $sql = "WITH '' AS (SELECT 1) SELECT 2";
        $wqItem = $platform->parser($platform->profile(null, null, ParameterStyle::Native))->parse($sql)->find('wqitem')[0] ?? null;
        self::assertNotNull($wqItem);

        $this->expectException(AnalysisException::class);
        $this->expectExceptionMessage('zero-length name');
        CteBinder::cteName($wqItem);
    }

    public function testExtractEidListNamesReturnsAliases(): void
    {
        $platform = Platform::shared();
        $profile = $platform->profile(null, null, ParameterStyle::Native);
        $eid = $platform->parser($profile)->parse('WITH c(a, b) AS (SELECT 1, 2) SELECT * FROM c')->find('eidlist_opt')[0] ?? null;
        self::assertSame(['a', 'b'], CteBinder::extractEidListNames($eid));
        self::assertSame([], CteBinder::extractEidListNames(null));
    }

    public function testCollectWqItemsFlattensLeftRecursiveWqList(): void
    {
        $platform = Platform::shared();
        $profile = $platform->profile(null, null, ParameterStyle::Native);
        $sql = 'WITH a AS (SELECT * FROM b), b AS (SELECT 1 AS v) SELECT * FROM a';
        $wqList = $platform->parser($profile)->parse($sql)->find('wqlist')[0] ?? null;
        self::assertNotNull($wqList);

        self::assertCount(2, CteBinder::collectWqItems($wqList));
    }

    public function testPreseedForwardCtesResolvesForwardReferences(): void
    {
        $platform = Platform::shared();
        $profile = $platform->profile(null, null, ParameterStyle::Native);
        $sql = 'WITH a AS (SELECT * FROM b), b AS (SELECT 1 AS v) SELECT * FROM a';
        $wqList = $platform->parser($profile)->parse($sql)->find('wqlist')[0] ?? null;
        self::assertNotNull($wqList);
        $seeded = CteBinder::preseedForwardCtes(CteBinder::collectWqItems($wqList), false, new Scope(new Catalog([], ['main'], true, false, 'main')), $sql);

        self::assertNotNull($seeded->findCte('b'));
        self::assertSame(['v'], array_map(static fn ($f): ?string => $f->name, $seeded->findCte('b')->shape->fields));
    }

    public function testApplyColumnAliasesRenamesAndChecksCount(): void
    {
        $shape = new RowShape([new Field('c1', new Span(0, 2), new TypeHint(TypeCategory::Integer), Nullability::NonNull)], true);
        $builder = new StatementAnalysisBuilder();
        $aliased = CteBinder::applyColumnAliases($shape, ['x'], new Span(0, 1), $builder, 'CTE');

        self::assertSame('x', $aliased->fields[0]->name);
        self::assertFalse($builder->build()->hasErrors());
    }
}
