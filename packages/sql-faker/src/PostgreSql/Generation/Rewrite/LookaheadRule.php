<?php

declare(strict_types=1);

namespace SqlFaker\PostgreSql\Generation\Rewrite;

use Override;
use SqlFaker\Generation\Token\RewriteRule;
use SqlFaker\Generation\Token\TerminalOccurrence;
use SqlFaker\Generation\Token\TerminalSequence;
use SqlFaker\PostgreSql\Generation\Lookahead\PgLookahead;

/**
 * Settles parser.c/base_yylex aliases after the grammar's otherwise ambiguous followers have been selected.
 * @see https://github.com/postgres/postgres/blob/REL_17_2/src/backend/parser/parser.c
 */
final class LookaheadRule implements RewriteRule
{
    /**
     * Records each changed lookahead token instead of silently normalizing it during serialization.
     */
    #[Override]
    public function rewrite(TerminalSequence $sequence): TerminalSequence
    {
        foreach ($sequence->occurrences('grant_role_opt') as $id) {
            $name = $sequence->child($id, 'ColLabel');
            $range = $name === null ? null : $sequence->range($name->id);
            if ($range !== null && in_array($sequence->nameAt($range[0] - 1), ['WITH', 'WITH_LA'], true)
                && in_array($sequence->nameAt($range[0]), ['TIME', 'ORDINALITY'], true)) {
                $sequence = $sequence->replace($range[0], 1, [
                    $sequence->terminals[$range[0]]->replaced('IDENT', 'parser.c:WITH-lookahead-before-option-name'),
                ], 'parser.c:WITH-lookahead-before-option-name');
            }
        }
        $sequence = $this->namesSpelledAsIdentifiers($sequence);
        foreach ($sequence->terminals as $index => $terminal) {
            foreach (PgLookahead::definitions() as $base => $rule) {
                if (!in_array($terminal->name, [$base, $rule['token']], true)) {
                    continue;
                }
                $name = in_array($sequence->nameAt($index + 1), $rule['followed_by'], true) ? $rule['token'] : $base;
                if ($name !== $terminal->name) {
                    $sequence = $sequence->replace($index, 1, [$terminal->replaced($name, 'postgresql.parser-lookahead')], 'postgresql.parser-lookahead');
                }
            }
        }
        return $sequence;
    }

    /**
     * Spells as an identifier a keyword that stands for a name when the token after it would make parser.c
     * substitute it: the substituted token belongs to no keyword category, so it can never be read as a name, and
     * the text would not read back as the derivation.
     */
    public function namesSpelledAsIdentifiers(TerminalSequence $sequence): TerminalSequence
    {
        $rules = PgLookahead::definitions();
        foreach ($sequence->terminals as $index => $terminal) {
            $rule = $rules[$terminal->name] ?? null;
            if ($rule === null || !in_array($sequence->nameAt($index + 1), $rule['followed_by'], true) || !self::standsForName($terminal)) {
                continue;
            }
            $sequence = $sequence->replace($index, 1, [
                $terminal->replaced('IDENT', 'parser.c:lookahead-after-keyword-used-as-name'),
            ], 'parser.c:lookahead-after-keyword-used-as-name');
        }

        return $sequence;
    }

    /**
     * Reports whether a keyword stands for a name: gram.y lets a keyword be a name only through its keyword categories.
     */
    public static function standsForName(TerminalOccurrence $terminal): bool
    {
        foreach (['unreserved_keyword', 'col_name_keyword', 'type_func_name_keyword', 'reserved_keyword', 'bare_label_keyword'] as $category) {
            if ($terminal->within($category)) {
                return true;
            }
        }

        return false;
    }
}
