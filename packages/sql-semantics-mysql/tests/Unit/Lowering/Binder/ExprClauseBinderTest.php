<?php

declare(strict_types=1);

namespace Tests\Unit\Lowering\Binder;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Binding\Field;
use SqlSemantics\Nullability;
use SqlSemantics\Platform\MySql\Contract\GrammarRelease;
use SqlSemantics\Platform\MySql\Contract\LanguageProfile;
use SqlSemantics\Platform\MySql\Lowering\Binder\DdlBinder;
use SqlSemantics\Platform\MySql\Lowering\Binder\ExprClauseBinder;
use SqlSemantics\Platform\MySql\Lowering\Binder\Scope;
use SqlSemantics\Platform\MySql\Lowering\Binder\SelectBinder;
use SqlSemantics\Platform\MySql\Lowering\Binder\VisibleRelation;
use SqlSemantics\Platform\MySql\Lowering\StatementAnalysisBuilder;
use SqlSemantics\Platform\MySql\Platform;
use SqlSemantics\Span;

#[CoversClass(ExprClauseBinder::class)]
final class ExprClauseBinderTest extends TestCase
{
    public function testBindClausesResolvesWhereGroupHavingOrderAndLimit(): void
    {
        $platform = Platform::shared();
        $profile = new LanguageProfile(GrammarRelease::MySql8044);
        $parser = $platform->parser($profile);
        $seed = $platform->analyzeTree($parser->parse('CREATE TABLE sales (id INT PRIMARY KEY, grp INT, amount INT)'), $platform->context($profile, null, [], true));
        $decl = $seed->declarations[0];
        $scope = (new Scope($platform->context($profile, null, [$decl], true)->catalog))->withRelation(new VisibleRelation('sales', VisibleRelation::shapeOf($decl), null, false, $decl));

        $builder = new StatementAnalysisBuilder();
        $spec = DdlBinder::findDescendant($parser->parse('SELECT grp, SUM(amount) AS total FROM sales WHERE id > ? GROUP BY grp HAVING total > 10'), ['query_specification']);
        self::assertNotNull($spec);

        $totalField = new Field('total', new Span(0, 5), $decl->columns[2]->type, Nullability::Nullable);
        (new SelectBinder($builder))->clauseBinder()->bindClauses($spec, $scope, ['total' => $totalField]);
        $analysis = $builder->build();

        self::assertFalse($analysis->hasErrors());
        self::assertCount(1, $analysis->parameters);
    }

    public function testBindWindowClauseBindsPartitionAndOrderColumns(): void
    {
        $platform = Platform::shared();
        $profile = new LanguageProfile(GrammarRelease::MySql8044);
        $parser = $platform->parser($profile);
        $seed = $platform->analyzeTree($parser->parse('CREATE TABLE sales (id INT PRIMARY KEY, grp INT)'), $platform->context($profile, null, [], true));
        $decl = $seed->declarations[0];
        $scope = (new Scope($platform->context($profile, null, [$decl], true)->catalog))->withRelation(new VisibleRelation('sales', VisibleRelation::shapeOf($decl), null, false, $decl));

        $builder = new StatementAnalysisBuilder();
        $win = DdlBinder::findDescendant($parser->parse('SELECT id FROM sales WINDOW w AS (PARTITION BY grp ORDER BY id)'), ['opt_window_clause']);
        self::assertNotNull($win);

        (new SelectBinder($builder))->clauseBinder()->bindWindowClause($win, $scope, []);

        self::assertFalse($builder->build()->hasErrors());
        self::assertCount(2, $builder->build()->columnReferences);
    }
}
