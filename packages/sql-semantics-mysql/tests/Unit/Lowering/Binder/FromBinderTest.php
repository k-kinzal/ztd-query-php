<?php

declare(strict_types=1);

namespace Tests\Unit\Lowering\Binder;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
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

#[CoversClass(FromBinder::class)]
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
final class FromBinderTest extends TestCase
{
    public function testBindFromClauseHandlesUsingCoalescing(): void
    {
        $platform = Platform::shared();
        $profile = new LanguageProfile(GrammarRelease::MySql8044);
        $parser = $platform->parser($profile);
        $empty = $platform->context($profile, null, [], true);
        $u = $platform->analyzeTree($parser->parse('CREATE TABLE users (id INT PRIMARY KEY, name VARCHAR(50))'), $empty);
        $o = $platform->analyzeTree($parser->parse('CREATE TABLE orders (id INT PRIMARY KEY, user_id INT)'), $empty);
        $catalog = $platform->context($profile, null, [...$u->declarations, ...$o->declarations], true)->catalog;

        $builder = new StatementAnalysisBuilder();
        $fromBinder = (new SelectBinder($builder))->fromBinder();
        $fromNode = DdlBinder::findDescendant($parser->parse('SELECT * FROM users JOIN orders USING (id)'), ['from_clause']);
        self::assertNotNull($fromNode);

        $scope = $fromBinder->bindFromClause($fromNode, new Scope($catalog));

        self::assertCount(2, $scope->relations);
        self::assertTrue($scope->relations[1]->hiddenUnqualified['id'] ?? false);
        self::assertSame('unique', $scope->resolveUnqualifiedColumn('id')['status']);
    }

    public function testBindTableItemHandlesTableReference(): void
    {
        $platform = Platform::shared();
        $profile = new LanguageProfile(GrammarRelease::MySql8044);
        $parser = $platform->parser($profile);
        $u = $platform->analyzeTree($parser->parse('CREATE TABLE users (id INT PRIMARY KEY)'), $platform->context($profile, null, [], true));
        $catalog = $platform->context($profile, null, $u->declarations, true)->catalog;

        $ref = DdlBinder::findDescendant($parser->parse('SELECT id FROM users'), ['table_reference']);
        self::assertNotNull($ref);
        $scope = (new SelectBinder(new StatementAnalysisBuilder()))->fromBinder()->bindTableItem($ref, new Scope($catalog));

        self::assertTrue($scope->hasLocalAlias('users'));
    }

    public function testBindWrapperDescendsIntoWrappedTableFactor(): void
    {
        $platform = Platform::shared();
        $profile = new LanguageProfile(GrammarRelease::MySql8044);
        $parser = $platform->parser($profile);
        $u = $platform->analyzeTree($parser->parse('CREATE TABLE users (id INT PRIMARY KEY)'), $platform->context($profile, null, [], true));
        $catalog = $platform->context($profile, null, $u->declarations, true)->catalog;

        $node = DdlBinder::findDescendant($parser->parse('SELECT id FROM users'), ['table_reference_list']);
        self::assertNotNull($node);
        $scope = (new SelectBinder(new StatementAnalysisBuilder()))->fromBinder()->bindWrapper($node, new Scope($catalog), false);

        self::assertTrue($scope->hasLocalAlias('users'));
    }

    public function testBindSingleTableResolvesAliasedTable(): void
    {
        $platform = Platform::shared();
        $profile = new LanguageProfile(GrammarRelease::MySql8044);
        $parser = $platform->parser($profile);
        $u = $platform->analyzeTree($parser->parse('CREATE TABLE users (id INT PRIMARY KEY)'), $platform->context($profile, null, [], true));
        $catalog = $platform->context($profile, null, $u->declarations, true)->catalog;

        $node = DdlBinder::findDescendant($parser->parse('SELECT u.id FROM users u'), ['single_table']);
        self::assertNotNull($node);
        $scope = (new SelectBinder(new StatementAnalysisBuilder()))->fromBinder()->bindSingleTable($node, new Scope($catalog), false);

        self::assertTrue($scope->hasLocalAlias('u'));
    }

    public function testBindBareTableIdentRegistersRelationAndWriteTarget(): void
    {
        $platform = Platform::shared();
        $profile = new LanguageProfile(GrammarRelease::MySql8044);
        $parser = $platform->parser($profile);
        $u = $platform->analyzeTree($parser->parse('CREATE TABLE users (id INT PRIMARY KEY)'), $platform->context($profile, null, [], true));
        $catalog = $platform->context($profile, null, $u->declarations, true)->catalog;

        $builder = new StatementAnalysisBuilder();
        $ident = DdlBinder::findDescendant($parser->parse('SELECT id FROM users'), ['table_ident']);
        self::assertNotNull($ident);
        $scope = (new SelectBinder($builder))->fromBinder()->bindBareTableIdent($ident, new Scope($catalog), 'u', true);

        self::assertTrue($scope->hasLocalAlias('u'));
        self::assertTrue($builder->build()->tableReferences[0]->writeTarget);
    }

    public function testBindDerivedTableBindsSubqueryAlias(): void
    {
        $platform = Platform::shared();
        $profile = new LanguageProfile(GrammarRelease::MySql8044);
        $node = DdlBinder::findDescendant($platform->parser($profile)->parse('SELECT d.x FROM (SELECT 1 AS x) d'), ['derived_table']);
        self::assertNotNull($node);

        $scope = (new SelectBinder(new StatementAnalysisBuilder()))->fromBinder()->bindDerivedTable($node, new Scope($platform->context($profile, null, [], true)->catalog));

        self::assertTrue($scope->hasLocalAlias('d'));
    }

    public function testBindJsonTableExtractsColumnsAndAlias(): void
    {
        $platform = Platform::shared();
        $profile = new LanguageProfile(GrammarRelease::MySql8044);
        $node = DdlBinder::findDescendant(
            $platform->parser($profile)->parse("SELECT jt.id FROM JSON_TABLE('[1]', '$[*]' COLUMNS (id INT PATH '$')) AS jt"),
            ['table_function'],
        );
        self::assertNotNull($node);

        $scope = (new SelectBinder(new StatementAnalysisBuilder()))->fromBinder()->bindJsonTable($node, new Scope($platform->context($profile, null, [], true)->catalog));

        self::assertTrue($scope->hasLocalAlias('jt'));
    }

    public function testBindJoinedTableMarksLeftJoinRightSideNullable(): void
    {
        $platform = Platform::shared();
        $profile = new LanguageProfile(GrammarRelease::MySql8044);
        $parser = $platform->parser($profile);
        $empty = $platform->context($profile, null, [], true);
        $u = $platform->analyzeTree($parser->parse('CREATE TABLE users (id INT PRIMARY KEY)'), $empty);
        $o = $platform->analyzeTree($parser->parse('CREATE TABLE orders (id INT PRIMARY KEY, user_id INT)'), $empty);
        $catalog = $platform->context($profile, null, [...$u->declarations, ...$o->declarations], true)->catalog;

        $node = DdlBinder::findDescendant($parser->parse('SELECT * FROM users LEFT JOIN orders ON users.id = orders.user_id'), ['joined_table']);
        self::assertNotNull($node);
        $scope = (new SelectBinder(new StatementAnalysisBuilder()))->fromBinder()->bindJoinedTable($node, new Scope($catalog), false);

        self::assertFalse($scope->relations[0]->nullable);
        self::assertTrue($scope->relations[1]->nullable);
    }

    public function testCommonColumnNamesFindsSharedColumns(): void
    {
        $platform = Platform::shared();
        $profile = new LanguageProfile(GrammarRelease::MySql8044);
        $parser = $platform->parser($profile);
        $empty = $platform->context($profile, null, [], true);
        $u = $platform->analyzeTree($parser->parse('CREATE TABLE users (id INT PRIMARY KEY, name VARCHAR(50))'), $empty)->declarations[0];
        $o = $platform->analyzeTree($parser->parse('CREATE TABLE orders (id INT PRIMARY KEY, total INT)'), $empty)->declarations[0];

        $left = (new Scope($empty->catalog))->withRelation(new VisibleRelation('users', VisibleRelation::shapeOf($u)));
        $right = (new Scope($empty->catalog))->withRelation(new VisibleRelation('orders', VisibleRelation::shapeOf($o)));
        $common = (new SelectBinder(new StatementAnalysisBuilder()))->fromBinder()->commonColumnNames($left, $right);

        self::assertSame(['id' => true], $common);
    }

    public function testBindUsingColumnsReturnsLowercasedJoinColumns(): void
    {
        $platform = Platform::shared();
        $profile = new LanguageProfile(GrammarRelease::MySql8044);
        $parser = $platform->parser($profile);
        $empty = $platform->context($profile, null, [], true);
        $u = $platform->analyzeTree($parser->parse('CREATE TABLE users (id INT PRIMARY KEY)'), $empty)->declarations[0];
        $o = $platform->analyzeTree($parser->parse('CREATE TABLE orders (id INT PRIMARY KEY)'), $empty)->declarations[0];

        $using = DdlBinder::findDescendant($parser->parse('SELECT * FROM users JOIN orders USING (id)'), ['using_list']);
        self::assertNotNull($using);

        $left = (new Scope($empty->catalog))->withRelation(new VisibleRelation('users', VisibleRelation::shapeOf($u)));
        $right = (new Scope($empty->catalog))->withRelation(new VisibleRelation('orders', VisibleRelation::shapeOf($o)));
        $cols = (new SelectBinder(new StatementAnalysisBuilder()))->fromBinder()->bindUsingColumns($using, $left, $right);

        self::assertSame(['id' => true], $cols);
    }
}
