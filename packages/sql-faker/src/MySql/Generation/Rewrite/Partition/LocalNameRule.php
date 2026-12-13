<?php

declare(strict_types=1);

namespace SqlFaker\MySql\Generation\Rewrite\Partition;

use Override;
use SqlFaker\Generation\Token\RewriteRule;
use SqlFaker\Generation\Token\TerminalSequence;

/**
 * A partition named LOCAL cannot directly follow an omitted `opt_no_write_to_binlog`.
 *
 * ANALYZE, OPTIMIZE, REBUILD, REPAIR and REORGANIZE PARTITION take an optional NO_WRITE_TO_BINLOG
 * or LOCAL before the partition names. When the option is omitted and the first name is LOCAL, the
 * parser shifts LOCAL as the option, and the statement then lacks its partition names. The name is
 * quoted, as a server reads it as a name then.
 * @see https://github.com/mysql/mysql-server/blob/mysql-8.4.7/sql/sql_yacc.yy
 */
final class LocalNameRule implements RewriteRule
{
    /**
     * Quotes a first partition name that the parser would read as the omitted option.
     */
    #[Override]
    public function rewrite(TerminalSequence $sequence): TerminalSequence
    {
        foreach ($sequence->terminals as $index => $terminal) {
            if ($this->followsOmittedOption($sequence, $index)) {
                $sequence = $sequence->replace($index, 1, [
                    $terminal->replaced('IDENT_QUOTED', 'sql/sql_yacc.yy:opt_no_write_to_binlog'),
                ], 'sql/sql_yacc.yy:opt_no_write_to_binlog');
            }
        }
        return $sequence;
    }

    /**
     * Recognizes LOCAL used as a name right after PARTITION, where an enclosing production left its option empty.
     */
    public function followsOmittedOption(TerminalSequence $sequence, int $index): bool
    {
        $terminal = $sequence->terminals[$index] ?? null;
        if ($terminal === null || $terminal->name !== 'LOCAL_SYM' || $terminal->within('opt_no_write_to_binlog')
            || $sequence->nameAt($index - 1) !== 'PARTITION_SYM') {
            return false;
        }
        foreach ($terminal->ancestors as $ancestor) {
            $option = $sequence->child($ancestor, 'opt_no_write_to_binlog');
            if ($option !== null && $sequence->range($option->id) === null) {
                return true;
            }
        }
        return false;
    }
}
