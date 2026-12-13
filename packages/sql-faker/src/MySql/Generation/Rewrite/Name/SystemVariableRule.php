<?php

declare(strict_types=1);

namespace SqlFaker\MySql\Generation\Rewrite\Name;

use SqlFaker\Generation\Token\RewriteRule;
use SqlFaker\Generation\Token\TerminalSequence;

/**
 * sql_lex.cc/MY_LEX_SYSTEM_VAR accepts an identifier or backtick immediately after the second at-sign.
 *
 * A variable named GLOBAL, LOCAL or SESSION, or in SET also PERSIST or PERSIST_ONLY, is read as the
 * scope prefix of the optional `opt_rvalue_system_variable_type`, `opt_set_var_ident_type` or
 * `opt_var_ident_type` that precedes the name: the parser shifts the keyword and then requires the
 * dot, so `@@GLOBAL` alone is a syntax error and the name has to be quoted.
 * @see https://github.com/mysql/mysql-server/blob/mysql-8.4.7/sql/sql_lex.cc
 * @see https://github.com/mysql/mysql-server/blob/mysql-8.4.7/sql/sql_yacc.yy
 */
final class SystemVariableRule implements RewriteRule
{
    /**
     * The keywords every scope prefix accepts.
     */
    public const SCOPES = ['GLOBAL_SYM', 'LOCAL_SYM', 'SESSION_SYM'];

    /**
     * The keywords only the scope prefix of an assigned variable accepts.
     */
    public const ASSIGNMENT_SCOPES = ['PERSIST_SYM', 'PERSIST_ONLY_SYM'];

    /**
     * The rules holding the name of an assigned system variable.
     */
    public const ASSIGNMENT_RULES = ['lvalue_variable', 'internal_variable_name'];

    /**
     * Keeps string spellings in ordinary user variables and names after a namespace dot.
     */
    public function rewrite(TerminalSequence $sequence): TerminalSequence
    {
        foreach ($sequence->terminals as $index => $terminal) {
            if ($terminal->name === 'TEXT_STRING' && $sequence->nameAt($index - 1) === '@'
                && $sequence->nameAt($index - 2) === '@') {
                $sequence = $sequence->replace($index, 1, [
                    $terminal->replaced('IDENT_QUOTED', 'sql/sql_lex.cc:MY_LEX_SYSTEM_VAR'),
                ], 'sql/sql_lex.cc:MY_LEX_SYSTEM_VAR');
            }
        }
        foreach ($sequence->terminals as $index => $terminal) {
            if ($this->isScopeKeywordUsedAsName($sequence, $index)) {
                $sequence = $sequence->replace($index, 1, [
                    $terminal->replaced('IDENT_QUOTED', 'sql/sql_yacc.yy:opt_rvalue_system_variable_type'),
                ], 'sql/sql_yacc.yy:opt_rvalue_system_variable_type');
            }
        }
        foreach (['rvalue_system_variable', 'lvalue_variable'] as $rule) {
            foreach ($sequence->occurrences($rule) as $id) {
                $range = $sequence->range($id);
                if ($range !== null && $sequence->nameAt($range[0] + 1) === '.'
                    && in_array($sequence->nameAt($range[0]), ['GLOBAL_SYM', 'LOCAL_SYM', 'SESSION_SYM'], true)) {
                    $sequence = $sequence->replace($range[0], 1, [
                        $sequence->terminals[$range[0]]->replaced('IDENT_QUOTED', 'sql/sql_yacc.yy:check_reserved_words'),
                    ], 'sql/sql_yacc.yy:check_reserved_words');
                }
            }
        }
        return $sequence;
    }

    /**
     * Recognizes a scope keyword after `@@` that is not followed by the dot of a scope prefix.
     */
    public function isScopeKeywordUsedAsName(TerminalSequence $sequence, int $index): bool
    {
        $terminal = $sequence->terminals[$index] ?? null;
        if ($terminal === null || $sequence->nameAt($index - 1) !== '@' || $sequence->nameAt($index - 2) !== '@'
            || $sequence->nameAt($index + 1) === '.') {
            return false;
        }
        if (in_array($terminal->name, self::SCOPES, true)) {
            return true;
        }
        if (!in_array($terminal->name, self::ASSIGNMENT_SCOPES, true)) {
            return false;
        }
        foreach (self::ASSIGNMENT_RULES as $rule) {
            if ($terminal->within($rule)) {
                return true;
            }
        }
        return false;
    }
}
