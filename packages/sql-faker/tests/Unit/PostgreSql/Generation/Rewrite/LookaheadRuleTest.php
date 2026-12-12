<?php

declare(strict_types=1);

namespace Tests\Unit\PostgreSql\Generation\Rewrite;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SqlFaker\Generation\Token\ProductionOccurrence;
use SqlFaker\Generation\Token\TerminalOccurrence;
use SqlFaker\Generation\Token\TerminalSequence;
use SqlFaker\PostgreSql\Generation\Rewrite\LookaheadRule;

#[CoversClass(LookaheadRule::class)]
#[UsesClass(TerminalSequence::class)]
#[UsesClass(TerminalOccurrence::class)]
#[UsesClass(\SqlFaker\PostgreSql\Generation\Lookahead\PgLookahead::class)]
#[UsesClass(ProductionOccurrence::class)]
final class LookaheadRuleTest extends TestCase
{
    #[DataProvider('providerOptionNames')]
    public function testRewriteKeepsWithBeforeOptionNamesAsTheGrammarRequires(string $name, string $prefix, string $scope, string $expected): void
    {
        $input = new TerminalSequence([
            new TerminalOccurrence($prefix, 10, [0], ['GrantRoleStmt']),
            new TerminalOccurrence($name, 11, [0, 1, 2], ['GrantRoleStmt', $scope, 'ColLabel']),
            new TerminalOccurrence('OPTION', 12, [0, 1], ['GrantRoleStmt', $scope]),
        ], productions: [new ProductionOccurrence(0, null, 'GrantRoleStmt', 0), new ProductionOccurrence(1, 0, $scope, 0), new ProductionOccurrence(2, 1, 'ColLabel', 0)]);
        $result = (new LookaheadRule())->rewrite($input);
        self::assertSame($expected, $result->terminals[1]->name);
        self::assertSame($input->terminals[1]->id, $result->terminals[1]->id);
        self::assertSame($input->productions, $result->productions);
        self::assertSame($result, (new LookaheadRule())->rewrite($result));
    }

    /**
     * @return list<array{string, string, string, string}>
     */
    public static function providerOptionNames(): array
    {
        return [['ORDINALITY', 'WITH', 'grant_role_opt', 'IDENT'], ['TIME', 'WITH_LA', 'grant_role_opt', 'IDENT'], ['IDENT', 'WITH', 'grant_role_opt', 'IDENT'], ['TIME', ',', 'grant_role_opt', 'TIME'], ['ORDINALITY', 'WITH', 'ordinary', 'ORDINALITY']];
    }

    /**
     * @param list<string> $first
     * @param list<string> $second
     * @param list<string> $expected
     */
    #[DataProvider('providerKeywordsUsedAsNames')]
    public function testRewriteSpellsAKeywordUsedAsANameAsAnIdentifierBeforeAFollowerThatWouldSubstituteIt(string $base, array $first, string $follower, array $second, array $expected): void
    {
        $input = new TerminalSequence([
            new TerminalOccurrence($base, 10, [0], $first),
            new TerminalOccurrence($follower, 11, [0], $second),
        ]);

        $result = (new LookaheadRule())->rewrite($input);

        self::assertSame($expected, $result->names());
        self::assertSame($result, (new LookaheadRule())->rewrite($result));
    }

    /**
     * @return array<string, array{string, list<string>, string, list<string>, list<string>}>
     */
    public static function providerKeywordsUsedAsNames(): array
    {
        return [
            'a column named format of type json' => ['FORMAT', ['columnDef', 'ColId', 'unreserved_keyword'], 'JSON', ['columnDef', 'Typename', 'JsonType'], ['IDENT', 'JSON']],
            'a copy option named format' => ['FORMAT', ['copy_generic_opt_elem', 'ColLabel', 'unreserved_keyword'], 'JSON', ['copy_generic_opt_arg', 'NonReservedWord', 'col_name_keyword'], ['IDENT', 'JSON']],
            'a column named nulls before a label named first' => ['NULLS_P', ['columnref', 'ColId', 'unreserved_keyword'], 'FIRST_P', ['target_el', 'BareColLabel', 'bare_label_keyword'], ['IDENT', 'FIRST_P']],
            'a label named not before a column named between' => ['NOT', ['target_el', 'BareColLabel', 'bare_label_keyword'], 'BETWEEN', ['columnref', 'ColId', 'col_name_keyword'], ['IDENT', 'BETWEEN']],
            'a common table expression named ordinality' => ['WITH', ['with_clause'], 'ORDINALITY', ['common_table_expr', 'name', 'ColId', 'unreserved_keyword'], ['WITH_LA', 'ORDINALITY']],
            'a json format clause' => ['FORMAT', ['json_format_clause'], 'JSON', ['json_format_clause'], ['FORMAT_LA', 'JSON']],
            'a column named format of type text' => ['FORMAT', ['columnDef', 'ColId', 'unreserved_keyword'], 'TEXT_P', ['columnDef', 'Typename'], ['FORMAT', 'TEXT_P']],
        ];
    }

    public function testNamesSpelledAsIdentifiersReplacesOnlyTheKeywordAndRecordsTheRewrite(): void
    {
        $input = new TerminalSequence([
            new TerminalOccurrence('(', 9, [0], ['columnDef']),
            new TerminalOccurrence('FORMAT', 10, [0], ['columnDef', 'ColId', 'unreserved_keyword']),
            new TerminalOccurrence('JSON', 11, [0], ['columnDef', 'Typename', 'JsonType']),
        ]);

        $result = (new LookaheadRule())->namesSpelledAsIdentifiers($input);

        self::assertSame(['(', 'IDENT', 'JSON'], $result->names());
        self::assertSame(10, $result->terminals[1]->id);
        self::assertSame(['columnDef', 'ColId', 'unreserved_keyword'], $result->terminals[1]->rules);
        self::assertCount(1, $result->rewrites);
    }

    public function testStandsForNameRecognisesEveryKeywordCategory(): void
    {
        self::assertTrue(LookaheadRule::standsForName(new TerminalOccurrence('FORMAT', 1, [0], ['ColId', 'unreserved_keyword'])));
        self::assertTrue(LookaheadRule::standsForName(new TerminalOccurrence('JSON', 1, [0], ['ColId', 'col_name_keyword'])));
        self::assertTrue(LookaheadRule::standsForName(new TerminalOccurrence('LIKE', 1, [0], ['ColLabel', 'type_func_name_keyword'])));
        self::assertTrue(LookaheadRule::standsForName(new TerminalOccurrence('WITH', 1, [0], ['ColLabel', 'reserved_keyword'])));
        self::assertTrue(LookaheadRule::standsForName(new TerminalOccurrence('NOT', 1, [0], ['BareColLabel', 'bare_label_keyword'])));
        self::assertFalse(LookaheadRule::standsForName(new TerminalOccurrence('FORMAT', 1, [0], ['json_format_clause'])));
    }

    public function testRewriteResolvesAliasesFromTheActualFollowersAndRecordsChanges(): void
    {
        $input = TerminalSequence::fromNames(['WITH_LA', 'IDENT', 'WITH', 'ORDINALITY']);
        $result = (new LookaheadRule())->rewrite($input);
        self::assertSame(['WITH', 'IDENT', 'WITH_LA', 'ORDINALITY'], $result->names());
        self::assertSame($input->original, $result->original);
        self::assertCount(count($result->terminals), array_unique(array_map(static fn ($terminal): int => $terminal->id, $result->terminals)));
        self::assertCount(2, $result->rewrites);
        self::assertSame($result, (new LookaheadRule())->rewrite($result));
    }
}
