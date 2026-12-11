<?php

declare(strict_types=1);

namespace Tests\Unit\Lowering\Binder;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Overlay\Binding\Field;
use SqlSemantics\Overlay\Binding\RowShape;
use SqlSemantics\Overlay\Nullability;
use SqlSemantics\Overlay\Schema\Catalog;
use SqlSemantics\Overlay\Span;
use SqlSemantics\Overlay\TypeCategory;
use SqlSemantics\Overlay\TypeHint;
use SqlSemantics\Platform\Sqlite\Contract\ParameterStyle;
use SqlSemantics\Platform\Sqlite\Lowering\Binder\CteBinder;
use SqlSemantics\Platform\Sqlite\Lowering\Binder\Scope;
use SqlSemantics\Platform\Sqlite\Lowering\OverlayBuilder;
use SqlSemantics\Platform\Sqlite\Platform;

#[CoversClass(CteBinder::class)]
final class CteBinderTest extends TestCase
{
    public function testBindWithClauseRecordsRecursiveCte(): void
    {
        $platform = Platform::shared();
        $profile = $platform->profile(null, null, ParameterStyle::Native);
        $sql = 'WITH RECURSIVE cnt(n) AS (SELECT 1 UNION ALL SELECT n + 1 FROM cnt WHERE n < 5) DELETE FROM t WHERE id IN (SELECT n FROM cnt)';
        $with = $platform->parser($profile)->parse($sql)->find('with')[0] ?? null;
        self::assertNotNull($with);
        $builder = new OverlayBuilder();
        $scope = CteBinder::bindWithClause($with, new Scope(new Catalog([], ['main'], true, false, 'main')), $builder, $sql);

        self::assertNotNull($scope->findCte('cnt'));
        self::assertCount(1, $builder->build()->ctes);
    }

    public function testBindWqListBindsCteList(): void
    {
        $platform = Platform::shared();
        $profile = $platform->profile(null, null, ParameterStyle::Native);
        $sql = 'WITH RECURSIVE cnt(n) AS (SELECT 1 UNION ALL SELECT n + 1 FROM cnt WHERE n < 5) SELECT n FROM cnt';
        $wqList = $platform->parser($profile)->parse($sql)->find('wqlist')[0] ?? null;
        self::assertNotNull($wqList);
        $scope = CteBinder::bindWqList($wqList, true, new Scope(new Catalog([], ['main'], true, false, 'main')), new OverlayBuilder(), $sql);

        self::assertNotNull($scope->findCte('cnt'));
    }

    public function testBindWqItemBindsSingleCteItem(): void
    {
        $platform = Platform::shared();
        $profile = $platform->profile(null, null, ParameterStyle::Native);
        $sql = 'WITH RECURSIVE cnt(n) AS (SELECT 1 UNION ALL SELECT n + 1 FROM cnt WHERE n < 5) SELECT n FROM cnt';
        $wqItem = $platform->parser($profile)->parse($sql)->find('wqitem')[0] ?? null;
        self::assertNotNull($wqItem);
        $scope = CteBinder::bindWqItem($wqItem, true, new Scope(new Catalog([], ['main'], true, false, 'main')), new OverlayBuilder(), $sql);

        self::assertNotNull($scope->findCte('cnt'));
    }

    public function testExtractEidListNamesReturnsAliases(): void
    {
        $platform = Platform::shared();
        $profile = $platform->profile(null, null, ParameterStyle::Native);
        $eid = $platform->parser($profile)->parse('WITH c(a, b) AS (SELECT 1, 2) SELECT * FROM c')->find('eidlist_opt')[0] ?? null;
        self::assertSame(['a', 'b'], CteBinder::extractEidListNames($eid));
        self::assertSame([], CteBinder::extractEidListNames(null));
    }

    public function testApplyColumnAliasesRenamesAndChecksCount(): void
    {
        $shape = new RowShape([new Field('c1', new Span(0, 2), new TypeHint(TypeCategory::Integer), Nullability::NonNull)], true);
        $builder = new OverlayBuilder();
        $aliased = CteBinder::applyColumnAliases($shape, ['x'], new Span(0, 1), $builder, 'CTE');

        self::assertSame('x', $aliased->fields[0]->name);
        self::assertFalse($builder->build()->hasErrors());
    }
}
