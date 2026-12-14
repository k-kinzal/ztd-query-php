<?php

declare(strict_types=1);

namespace Tests\Unit\Lowering\Binder;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SqlParser\Lexer\Token;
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

#[CoversClass(SelectItemBinder::class)]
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
#[UsesClass(ExprClauseBinder::class)]
#[UsesClass(FromBinder::class)]
#[UsesClass(LegacySelectBinder::class)]
#[UsesClass(Scope::class)]
#[UsesClass(SelectBinder::class)]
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
final class SelectItemBinderTest extends TestCase
{
    public function testBindSelectItemListExpandsStarsAndRespectsHiddenColumns(): void
    {
        $platform = Platform::shared();
        $profile = new LanguageProfile(GrammarRelease::MySql8044);
        $parser = $platform->parser($profile);
        $seed = $platform->analyzeTree($parser->parse('CREATE TABLE users (id INT PRIMARY KEY, name VARCHAR(50))'), $platform->context($profile, null, [], true));
        $decl = $seed->declarations[0];
        $rel = (new VisibleRelation('u', VisibleRelation::shapeOf($decl), null, false, $decl))->hidingUnqualified(['id' => true]);
        $scope = (new Scope($platform->context($profile, null, [$decl], true)->catalog))->withRelation($rel);

        $builder = new StatementAnalysisBuilder();
        $itemBinder = new SelectItemBinder($builder, (new SelectBinder($builder))->exprBinder());
        $list = DdlBinder::findDescendant($parser->parse('SELECT *, u.* FROM users u'), ['select_item_list']);
        self::assertNotNull($list);

        $shape = $itemBinder->bindSelectItemList($list, $scope);

        self::assertCount(3, $shape->fields);
        self::assertSame('name', $shape->fields[0]->name);
        self::assertSame('id', $shape->fields[1]->name);
    }

    public function testCollectSelectItemsAppendsProjectedFields(): void
    {
        $platform = Platform::shared();
        $profile = new LanguageProfile(GrammarRelease::MySql8044);
        $list = DdlBinder::findDescendant($platform->parser($profile)->parse('SELECT 1 AS a, 2 AS b'), ['select_item_list']);
        self::assertNotNull($list);

        $builder = new StatementAnalysisBuilder();
        $fields = [];
        $complete = true;
        (new SelectItemBinder($builder, (new SelectBinder($builder))->exprBinder()))->collectSelectItems($list, new Scope($platform->context($profile, null, [], true)->catalog), $fields, $complete);

        self::assertCount(2, $fields);
    }

    public function testExpandUnqualifiedStarEmitsVisibleFields(): void
    {
        $platform = Platform::shared();
        $profile = new LanguageProfile(GrammarRelease::MySql8044);
        $parser = $platform->parser($profile);
        $seed = $platform->analyzeTree($parser->parse('CREATE TABLE users (id INT PRIMARY KEY, name VARCHAR(50))'), $platform->context($profile, null, [], true));
        $decl = $seed->declarations[0];
        $scope = (new Scope($platform->context($profile, null, [$decl], true)->catalog))->withRelation(new VisibleRelation('u', VisibleRelation::shapeOf($decl), null, false, $decl));

        $builder = new StatementAnalysisBuilder();
        $fields = [];
        $complete = true;
        (new SelectItemBinder($builder, (new SelectBinder($builder))->exprBinder()))->expandUnqualifiedStar(new Token(1, 'STAR', '*', 7), $scope, $fields, $complete);

        self::assertCount(2, $fields);
    }

    public function testBindSelectItemExtractsAlias(): void
    {
        $platform = Platform::shared();
        $profile = new LanguageProfile(GrammarRelease::MySql8044);
        $item = DdlBinder::findDescendant($platform->parser($profile)->parse('SELECT 1 AS one'), ['select_item']);
        self::assertNotNull($item);

        $builder = new StatementAnalysisBuilder();
        $fields = [];
        $complete = true;
        (new SelectItemBinder($builder, (new SelectBinder($builder))->exprBinder()))->bindSelectItem($item, new Scope($platform->context($profile, null, [], true)->catalog), $fields, $complete);

        self::assertSame('one', $fields[0]->name);
    }

    public function testExpandQualifiedStarEmitsQualifiedRelationFields(): void
    {
        $platform = Platform::shared();
        $profile = new LanguageProfile(GrammarRelease::MySql8044);
        $parser = $platform->parser($profile);
        $seed = $platform->analyzeTree($parser->parse('CREATE TABLE users (id INT PRIMARY KEY, name VARCHAR(50))'), $platform->context($profile, null, [], true));
        $decl = $seed->declarations[0];
        $scope = (new Scope($platform->context($profile, null, [$decl], true)->catalog))->withRelation(new VisibleRelation('u', VisibleRelation::shapeOf($decl), null, false, $decl));

        $wild = DdlBinder::findDescendant($parser->parse('SELECT u.* FROM users u'), ['table_wild']);
        self::assertNotNull($wild);

        $builder = new StatementAnalysisBuilder();
        $fields = [];
        $complete = true;
        (new SelectItemBinder($builder, (new SelectBinder($builder))->exprBinder()))->expandQualifiedStar($wild, $scope, $fields, $complete);

        self::assertCount(2, $fields);
    }
}
