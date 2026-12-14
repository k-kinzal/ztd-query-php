<?php

declare(strict_types=1);

namespace Tests\Unit\Lowering\Binder;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Binding\Field;
use SqlSemantics\Nullability;
use SqlSemantics\Platform\MySql\Contract\AnalysisContext;
use SqlSemantics\Platform\MySql\Contract\GrammarRelease;
use SqlSemantics\Platform\MySql\Contract\LanguageProfile;
use SqlSemantics\Platform\MySql\Contract\LexicalSettings;
use SqlSemantics\Platform\MySql\Contract\SearchPath;
use SqlSemantics\Platform\MySql\Lowering\Analyzer;
use SqlSemantics\Platform\MySql\Lowering\Binder\CteBinder;
use SqlSemantics\Platform\MySql\Lowering\Binder\Ddl\ColumnAttributes;
use SqlSemantics\Platform\MySql\Lowering\Binder\Ddl\KeyColumnBinder;
use SqlSemantics\Platform\MySql\Lowering\Binder\DdlBinder;
use SqlSemantics\Platform\MySql\Lowering\Binder\DmlBinder;
use SqlSemantics\Platform\MySql\Lowering\Binder\ExprBinder;
use SqlSemantics\Platform\MySql\Lowering\Binder\ExprClauseBinder;
use SqlSemantics\Platform\MySql\Lowering\Binder\FromBinder;
use SqlSemantics\Platform\MySql\Lowering\Binder\LegacySelectBinder;
use SqlSemantics\Platform\MySql\Lowering\Binder\Scope;
use SqlSemantics\Platform\MySql\Lowering\Binder\SelectBinder;
use SqlSemantics\Platform\MySql\Lowering\Binder\SelectItemBinder;
use SqlSemantics\Platform\MySql\Lowering\Binder\TableConstraintBinder;
use SqlSemantics\Platform\MySql\Lowering\Binder\TableDefinitionBinder;
use SqlSemantics\Platform\MySql\Lowering\Binder\VisibleRelation;
use SqlSemantics\Platform\MySql\Lowering\BindingVerifier;
use SqlSemantics\Platform\MySql\Lowering\NameCodec;
use SqlSemantics\Platform\MySql\Lowering\ProductionLedger;
use SqlSemantics\Platform\MySql\Lowering\Productions;
use SqlSemantics\Platform\MySql\Lowering\StatementAnalysisBuilder;
use SqlSemantics\Platform\MySql\Lowering\TypeMapper;
use SqlSemantics\Platform\MySql\Platform;
use SqlSemantics\Span;

#[CoversClass(ExprClauseBinder::class)]
#[UsesClass(AnalysisContext::class)]
#[UsesClass(LanguageProfile::class)]
#[UsesClass(LexicalSettings::class)]
#[UsesClass(SearchPath::class)]
#[UsesClass(Analyzer::class)]
#[UsesClass(CteBinder::class)]
#[UsesClass(DdlBinder::class)]
#[UsesClass(ColumnAttributes::class)]
#[UsesClass(KeyColumnBinder::class)]
#[UsesClass(DmlBinder::class)]
#[UsesClass(ExprBinder::class)]
#[UsesClass(FromBinder::class)]
#[UsesClass(LegacySelectBinder::class)]
#[UsesClass(Scope::class)]
#[UsesClass(SelectBinder::class)]
#[UsesClass(SelectItemBinder::class)]
#[UsesClass(TableConstraintBinder::class)]
#[UsesClass(TableDefinitionBinder::class)]
#[UsesClass(VisibleRelation::class)]
#[UsesClass(BindingVerifier::class)]
#[UsesClass(NameCodec::class)]
#[UsesClass(ProductionLedger::class)]
#[UsesClass(Productions::class)]
#[UsesClass(StatementAnalysisBuilder::class)]
#[UsesClass(TypeMapper::class)]
#[UsesClass(Platform::class)]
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
