<?php

declare(strict_types=1);

namespace Tests\Unit\Lowering;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Platform\MySql\Contract\GrammarRelease;
use SqlSemantics\Platform\MySql\Contract\LanguageProfile;
use SqlSemantics\Platform\MySql\Contract\LexicalSettings;
use SqlSemantics\Platform\MySql\Lowering\Binder\DdlBinder;
use SqlSemantics\Platform\MySql\Lowering\NameCodec;
use SqlSemantics\Platform\MySql\Platform;

#[CoversClass(NameCodec::class)]
#[UsesClass(LanguageProfile::class)]
#[UsesClass(LexicalSettings::class)]
#[UsesClass(DdlBinder::class)]
#[UsesClass(Platform::class)]
final class NameCodecTest extends TestCase
{
    public function testSpanOfComputesByteBounds(): void
    {
        $tree = Platform::shared()->parser(new LanguageProfile(GrammarRelease::MySql8044))->parse('SELECT 1');
        $span = NameCodec::spanOf($tree);

        self::assertSame(0, $span->start);
        self::assertSame(8, $span->end);
    }

    public function testQualifiedTableNameSplitsSchemaAndTable(): void
    {
        $tree = Platform::shared()->parser(new LanguageProfile(GrammarRelease::MySql8044))->parse('SELECT 1 FROM app.users');
        $ident = DdlBinder::findDescendant($tree, ['table_ident']);
        self::assertNotNull($ident);

        $qname = NameCodec::qualifiedTableName($ident);
        self::assertSame('app', $qname->schema);
        self::assertSame('users', $qname->name);
    }

    public function testUnquoteStripsBackticksAndDoubleQuotes(): void
    {
        self::assertSame('a`b', NameCodec::unquote('`a``b`'));
        self::assertSame('a"b', NameCodec::unquote('"a""b"'));
        self::assertSame('plain', NameCodec::unquote('plain'));
    }

    public function testChildrenReturnsChildNodesOnly(): void
    {
        $tree = Platform::shared()->parser(new LanguageProfile(GrammarRelease::MySql8044))->parse('SELECT 1');

        self::assertNotEmpty(NameCodec::children($tree));
    }

    public function testFirstChildFindsDirectMatchingChild(): void
    {
        $tree = Platform::shared()->parser(new LanguageProfile(GrammarRelease::MySql8044))->parse('SELECT 1');
        $list = DdlBinder::findDescendant($tree, ['select_item_list']);
        self::assertNotNull($list);

        self::assertNotNull(NameCodec::firstChild($list, ['select_item']));
    }

    public function testDirectChildrenReturnsAllMatchingDirectChildren(): void
    {
        $tree = Platform::shared()->parser(new LanguageProfile(GrammarRelease::MySql8044))->parse('SELECT 1');
        $list = DdlBinder::findDescendant($tree, ['select_item_list']);
        self::assertNotNull($list);

        self::assertCount(1, NameCodec::directChildren($list, ['select_item']));
    }

    public function testFlattenListCollectsLeftRecursiveItems(): void
    {
        $tree = Platform::shared()->parser(new LanguageProfile(GrammarRelease::MySql8044))->parse('SELECT 1, 2, 3');
        $list = DdlBinder::findDescendant($tree, ['select_item_list']);
        self::assertNotNull($list);

        self::assertCount(3, NameCodec::flattenList($list, ['select_item']));
    }

    public function testTokensCollectsLeafTokens(): void
    {
        $tree = Platform::shared()->parser(new LanguageProfile(GrammarRelease::MySql8044))->parse('SELECT 1');

        self::assertNotEmpty(NameCodec::tokens($tree));
    }

    public function testIdentDecodesIdentifierNode(): void
    {
        $tree = Platform::shared()->parser(new LanguageProfile(GrammarRelease::MySql8044))->parse('SELECT `my_col` FROM t');
        $ident = DdlBinder::findDescendant($tree, ['ident']);
        self::assertNotNull($ident);

        self::assertSame('my_col', NameCodec::ident($ident));
    }

    public function testTableIdentReturnsSchemaAndTablePair(): void
    {
        $tree = Platform::shared()->parser(new LanguageProfile(GrammarRelease::MySql8044))->parse('SELECT 1 FROM db.tbl');
        $ident = DdlBinder::findDescendant($tree, ['table_ident']);
        self::assertNotNull($ident);

        self::assertSame(['db', 'tbl'], NameCodec::tableIdent($ident));
    }

    public function testIdentPartsSplitsQualifiedColumn(): void
    {
        $tree = Platform::shared()->parser(new LanguageProfile(GrammarRelease::MySql8044))->parse('SELECT u.id FROM users u');
        $col = DdlBinder::findDescendant($tree, ['simple_ident_q']);
        self::assertNotNull($col);

        self::assertSame(['u', 'id'], NameCodec::identParts($col));
    }

    public function testAliasExtractsSelectItemAlias(): void
    {
        $tree = Platform::shared()->parser(new LanguageProfile(GrammarRelease::MySql8044))->parse('SELECT 1 AS one');
        $item = DdlBinder::findDescendant($tree, ['select_item']);
        self::assertNotNull($item);

        self::assertSame('one', NameCodec::alias($item));
    }

    public function testHasKeywordChecksDirectTokenKeywords(): void
    {
        $tree = Platform::shared()->parser(new LanguageProfile(GrammarRelease::MySql8044))->parse('SELECT 1');
        $spec = DdlBinder::findDescendant($tree, ['query_specification']);
        self::assertNotNull($spec);

        self::assertTrue(NameCodec::hasKeyword($spec, 'SELECT'));
        self::assertFalse(NameCodec::hasKeyword($spec, 'DELETE'));
    }

    public function testImplicitColumnNameUsesTrailingColumnOrExpressionText(): void
    {
        $tree = Platform::shared()->parser(new LanguageProfile(GrammarRelease::MySql8044))->parse('SELECT u.id FROM users u');
        $col = DdlBinder::findDescendant($tree, ['simple_ident_q']);
        self::assertNotNull($col);

        self::assertSame('id', NameCodec::implicitColumnName($col));
    }

    public function testTokenTextStripsCommentTrivia(): void
    {
        $tree = Platform::shared()->parser(new LanguageProfile(GrammarRelease::MySql8044))->parse('SELECT /* c */ name FROM /* t */ users');
        $ident = DdlBinder::findDescendant($tree, ['table_ident']);
        self::assertNotNull($ident);

        self::assertSame('users', NameCodec::tokenText($ident));
    }

    public function testUnwrapQueryBodyStripsOuterParentheses(): void
    {
        $sql = 'SELECT * FROM (SELECT 1) sub';
        $tree = Platform::shared()->parser(new LanguageProfile(GrammarRelease::MySql8044))->parse($sql);
        $subquery = DdlBinder::findDescendant($tree, ['table_subquery']);
        self::assertNotNull($subquery);

        $body = NameCodec::unwrapQueryBody($subquery);
        self::assertSame('SELECT 1', NameCodec::spanOf($body)->slice($sql));
    }

    /**
     * @param list<string> $names
     */
    #[TestWith([['id', 'name', 'ID'], 'ID'])]
    #[TestWith([['id', 'name'], null])]
    #[TestWith([['Ä', 'ä'], 'ä'])]
    public function testFirstDuplicateComparesNamesIgnoringCase(array $names, ?string $expected): void
    {
        self::assertSame($expected, NameCodec::firstDuplicate($names));
    }
}
