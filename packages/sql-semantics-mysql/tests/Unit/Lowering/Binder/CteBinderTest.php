<?php

declare(strict_types=1);

namespace Tests\Unit\Lowering\Binder;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Overlay\Binding\Field;
use SqlSemantics\Overlay\Binding\RowShape;
use SqlSemantics\Overlay\Diagnostic\DiagnosticCode;
use SqlSemantics\Overlay\Nullability;
use SqlSemantics\Overlay\Span;
use SqlSemantics\Overlay\TypeHint;
use SqlSemantics\Platform\MySql\Contract\GrammarRelease;
use SqlSemantics\Platform\MySql\Contract\LanguageProfile;
use SqlSemantics\Platform\MySql\Lowering\Binder\CteBinder;
use SqlSemantics\Platform\MySql\Lowering\Binder\DdlBinder;
use SqlSemantics\Platform\MySql\Lowering\Binder\Scope;
use SqlSemantics\Platform\MySql\Lowering\Binder\SelectBinder;
use SqlSemantics\Platform\MySql\Lowering\OverlayBuilder;
use SqlSemantics\Platform\MySql\Platform;

#[CoversClass(CteBinder::class)]
final class CteBinderTest extends TestCase
{
    public function testBindWithClauseRegistersCteInScope(): void
    {
        $platform = Platform::shared();
        $profile = new LanguageProfile(GrammarRelease::MySql8044);
        $withNode = DdlBinder::findDescendant($platform->parser($profile)->parse('WITH c (x, y) AS (SELECT 1, 2) SELECT x, y FROM c'), ['with_clause']);
        self::assertNotNull($withNode);

        $builder = new OverlayBuilder();
        $scope = (new SelectBinder($builder))->cteBinder()->bindWithClause($withNode, new Scope($platform->context($profile, null, [], true)->catalog));

        $cte = $scope->findCte('c');
        self::assertNotNull($cte);
        self::assertSame('x', $cte->shape->fields[0]->name);
        self::assertSame('y', $cte->shape->fields[1]->name);
    }

    public function testBindOneCteReportsColumnCountMismatch(): void
    {
        $platform = Platform::shared();
        $profile = new LanguageProfile(GrammarRelease::MySql8044);
        $cteNode = DdlBinder::findDescendant($platform->parser($profile)->parse('WITH c (only_one) AS (SELECT 1, 2) SELECT * FROM c'), ['common_table_expr']);
        self::assertNotNull($cteNode);

        $builder = new OverlayBuilder();
        (new SelectBinder($builder))->cteBinder()->bindOneCte($cteNode, new Scope($platform->context($profile, null, [], true)->catalog), false);

        self::assertSame(DiagnosticCode::ColumnCountMismatch, $builder->build()->diagnostics[0]->code);
    }

    public function testExtractDerivedColumnsReadsColumnAliasList(): void
    {
        $platform = Platform::shared();
        $profile = new LanguageProfile(GrammarRelease::MySql8044);
        $cteNode = DdlBinder::findDescendant($platform->parser($profile)->parse('WITH c (x, y) AS (SELECT 1, 2) SELECT x, y FROM c'), ['common_table_expr']);
        self::assertNotNull($cteNode);

        $cols = (new SelectBinder(new OverlayBuilder()))->cteBinder()->extractDerivedColumns($cteNode);

        self::assertSame(['x', 'y'], $cols);
    }

    public function testApplyColumnAliasesRenamesFields(): void
    {
        $renamed = (new SelectBinder(new OverlayBuilder()))->cteBinder()->applyColumnAliases(
            new RowShape([new Field('a', new Span(0, 1), TypeHint::unknown(), Nullability::Unknown)], true),
            ['renamed'],
        );

        self::assertSame('renamed', $renamed->fields[0]->name);
    }
}
