<?php

declare(strict_types=1);

namespace SqlFaker\MySql\Generation\Rewrite\Partition;

use Override;
use SqlFaker\Generation\Token\RewriteRule;
use SqlFaker\Generation\Token\TerminalSequence;

/**
 * A subpartition name written as a string holds at most 64 characters.
 *
 * `sub_part_definition` takes `ident_or_text`, so the name may be a string literal. The `sub_name`
 * action (MySQL 5.x) and PT_subpartition::do_contextualize (MySQL 8.0 and later) check its length
 * against NAME_CHAR_LEN and raise ER_TOO_LONG_IDENT while parsing.
 * @see https://github.com/mysql/mysql-server/blob/mysql-9.1.0/sql/parse_tree_partitions.cc
 * @see https://github.com/mysql/mysql-server/blob/mysql-5.7.44/sql/sql_yacc.yy
 */
final class SubpartitionNameRule implements RewriteRule
{
    /**
     * Gives a string subpartition name the domain of an identifier.
     */
    #[Override]
    public function rewrite(TerminalSequence $sequence): TerminalSequence
    {
        foreach ($sequence->terminals as $index => $terminal) {
            if ($terminal->name === 'TEXT_STRING' && $sequence->nameAt($index - 1) === 'SUBPARTITION_SYM' && $terminal->within('sub_part_definition')) {
                $sequence = $sequence->replace($index, 1, [
                    $terminal->replaced('PARTITION_NAME_STRING', 'sql/parse_tree_partitions.cc:PT_subpartition'),
                ], 'sql/parse_tree_partitions.cc:PT_subpartition');
            }
        }

        return $sequence;
    }
}
