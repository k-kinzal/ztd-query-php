<?php

declare(strict_types=1);

namespace SqlFaker\MySql\Generation\Rewrite\Routine;

use Override;
use SqlFaker\Generation\Token\RewriteRule;
use SqlFaker\Generation\Token\TerminalSequence;

/**
 * LOAD DATA and LOAD XML are refused in the body of a stored program.
 *
 * PT_load_table::make_cmd (MySQL 8.0 and later) and the `load` action of sql_yacc.yy (MySQL 5.x)
 * raise ER_SP_BADSTATEMENT while the routine, trigger or event body is parsed.
 * @see https://github.com/mysql/mysql-server/blob/mysql-9.1.0/sql/parse_tree_nodes.cc
 * @see https://github.com/mysql/mysql-server/blob/mysql-5.7.44/sql/sql_yacc.yy
 */
final class LoadRule implements RewriteRule
{
    /**
     * The rules that derive LOAD DATA and LOAD XML.
     */
    public const RULES = ['load_stmt', 'load'];

    /**
     * Replaces a LOAD statement in a stored program body with `DO <number>`.
     */
    #[Override]
    public function rewrite(TerminalSequence $sequence): TerminalSequence
    {
        foreach (self::RULES as $rule) {
            foreach ($sequence->occurrences($rule) as $id) {
                $range = $sequence->range($id);
                $first = $range === null ? null : $sequence->terminals[$range[0]];
                if ($range === null || $first === null || $first->name !== 'LOAD' || !$first->within('sp_proc_stmt_statement')) {
                    continue;
                }
                $source = 'sql/parse_tree_nodes.cc:PT_load_table::make_cmd';
                $sequence = $sequence->replace($range[0], $range[1] - $range[0], [
                    $first->replaced('DO_SYM', $source),
                    $sequence->inserted('NUM', $first, $source),
                ], $source);
            }
        }

        return $sequence;
    }
}
