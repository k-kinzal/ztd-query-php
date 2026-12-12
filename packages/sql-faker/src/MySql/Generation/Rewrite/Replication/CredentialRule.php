<?php

declare(strict_types=1);

namespace SqlFaker\MySql\Generation\Rewrite\Replication;

use Override;
use SqlFaker\Generation\Token\RewriteRule;
use SqlFaker\Generation\Token\TerminalSequence;

/**
 * sql_yacc.yy aborts the parse when a replication source password or a group replication
 * recovery password holds more than 32 bytes, or a group replication recovery user is empty.
 * @see https://github.com/mysql/mysql-server/blob/mysql-9.1.0/sql/sql_yacc.yy
 * @see https://github.com/mysql/mysql-server/blob/mysql-5.7.44/sql/sql_yacc.yy
 */
final class CredentialRule implements RewriteRule
{
    /**
     * Options whose value is checked, by the rule they are written in and their first terminal.
     */
    private const CHECKED = [
        'source_def' => ['SOURCE_PASSWORD_SYM' => 'REPLICATION_PASSWORD_STRING', 'MASTER_PASSWORD_SYM' => 'REPLICATION_PASSWORD_STRING'],
        'master_def' => ['MASTER_PASSWORD_SYM' => 'REPLICATION_PASSWORD_STRING'],
        'group_replication_password' => ['PASSWORD' => 'REPLICATION_PASSWORD_STRING'],
        'group_replication_user' => ['USER' => 'REPLICATION_USER_STRING'],
    ];

    /**
     * Gives each checked credential the string domain the parser accepts, leaving other options unchanged.
     */
    #[Override]
    public function rewrite(TerminalSequence $sequence): TerminalSequence
    {
        foreach (self::CHECKED as $rule => $options) {
            foreach ($sequence->occurrences($rule) as $id) {
                $range = $sequence->range($id);
                $domain = $range === null ? null : ($options[$sequence->nameAt($range[0]) ?? ''] ?? null);
                if ($range === null || $domain === null) {
                    continue;
                }
                for ($index = $range[0]; $index < $range[1]; $index++) {
                    $terminal = $sequence->terminals[$index];
                    if ($terminal->name === 'TEXT_STRING') {
                        $sequence = $sequence->replace($index, 1, [$terminal->replaced($domain, "sql/sql_yacc.yy:{$rule}")], "sql/sql_yacc.yy:{$rule}");
                    }
                }
            }
        }

        return $sequence;
    }
}
