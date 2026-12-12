<?php

declare(strict_types=1);

namespace SqlFaker\MySql\Generation\Rewrite\View;

use Override;
use SqlFaker\Generation\Token\RewriteRule;
use SqlFaker\Generation\Token\TerminalSequence;

/**
 * sql_yacc.yy:view_tail aborts the parse when IF NOT EXISTS names a view that ALTER VIEW
 * or CREATE OR REPLACE VIEW writes, since both replace an existing view.
 * @see https://github.com/mysql/mysql-server/blob/mysql-9.1.0/sql/sql_yacc.yy
 */
final class IfNotExistsRule implements RewriteRule
{
    /**
     * Removes IF NOT EXISTS from views that are altered or replaced, keeping it on views that are only created.
     */
    #[Override]
    public function rewrite(TerminalSequence $sequence): TerminalSequence
    {
        foreach (array_reverse($sequence->occurrences('view_tail')) as $id) {
            $condition = $sequence->child($id, 'opt_if_not_exists');
            $range = $condition === null ? null : $sequence->range($condition->id);
            if ($range === null || $range[0] === $range[1] || !$this->replaces($sequence, $range[0])) {
                continue;
            }
            $sequence = $sequence->replace($range[0], $range[1] - $range[0], [], 'sql/sql_yacc.yy:view_tail');
        }

        return $sequence;
    }

    /**
     * Reports whether the view the terminal at an index belongs to is altered or replaced.
     */
    public function replaces(TerminalSequence $sequence, int $index): bool
    {
        $terminal = $sequence->terminals[$index];
        if ($terminal->ancestor('alter_view_stmt') !== null) {
            return true;
        }
        $create = $terminal->ancestor('view_or_trigger_or_sp_or_event');
        $mode = $create === null ? null : $sequence->child($create, 'view_replace_or_algorithm');
        $range = $mode === null ? null : $sequence->range($mode->id);

        return $range !== null && in_array('REPLACE_SYM', array_slice($sequence->names(), $range[0], $range[1] - $range[0]), true);
    }
}
