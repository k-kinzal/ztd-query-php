<?php

declare(strict_types=1);

namespace SqlFaker\MySql\Generation\Rewrite\Name;

use Override;
use SqlFaker\Generation\Token\RewriteRule;
use SqlFaker\Generation\Token\TerminalSequence;

/**
 * LEX_USER::init aborts the parse when the host part of an account or role name holds an at sign.
 *
 * The parser builds every `user@host` and `role@host` with LEX_USER::alloc, which calls
 * check_host_name: a host string containing `@` raises "Malformed hostname (illegal symbol: '@')".
 * @see https://github.com/mysql/mysql-server/blob/mysql-9.1.0/sql/table.cc
 * @see https://github.com/mysql/mysql-server/blob/mysql-9.1.0/sql/sql_parse.cc
 */
final class AccountHostRule implements RewriteRule
{
    /**
     * The rules that hold an account or role name with an optional host part.
     */
    public const ACCOUNT_RULES = ['user', 'user_ident_or_text', 'role', 'role_or_privilege'];

    /**
     * Gives a quoted host part the string domain without an at sign.
     */
    #[Override]
    public function rewrite(TerminalSequence $sequence): TerminalSequence
    {
        foreach ($sequence->terminals as $index => $terminal) {
            if ($this->isHost($sequence, $index)) {
                $sequence = $sequence->replace($index, 1, [
                    $terminal->replaced('ACCOUNT_HOST_STRING', 'sql/sql_parse.cc:check_host_name'),
                ], 'sql/sql_parse.cc:check_host_name');
            }
        }

        return $sequence;
    }

    /**
     * Recognizes a quoted string after the single at sign of an account or role name.
     */
    public function isHost(TerminalSequence $sequence, int $index): bool
    {
        $terminal = $sequence->terminals[$index] ?? null;
        if ($terminal === null || $terminal->name !== 'TEXT_STRING' || $sequence->nameAt($index - 1) !== '@'
            || $sequence->nameAt($index - 2) === '@') {
            return false;
        }
        foreach (self::ACCOUNT_RULES as $rule) {
            if ($terminal->within($rule)) {
                return true;
            }
        }

        return false;
    }
}
