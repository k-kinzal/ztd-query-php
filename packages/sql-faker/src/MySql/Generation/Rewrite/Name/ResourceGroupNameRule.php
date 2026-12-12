<?php

declare(strict_types=1);

namespace SqlFaker\MySql\Generation\Rewrite\Name;

use Override;
use SqlFaker\Generation\Token\RewriteRule;
use SqlFaker\Generation\Token\TerminalSequence;

/**
 * check_resource_group_name_len limits a resource group name to 64 bytes, not 64 characters.
 *
 * PT_create_resource_group, PT_alter_resource_group, PT_drop_resource_group and
 * PT_set_resource_group compare the byte length of the name with NAME_CHAR_LEN while the
 * statement is parsed, so a quoted name of 64 multibyte characters raises ER_TOO_LONG_IDENT.
 * @see https://github.com/mysql/mysql-server/blob/mysql-9.1.0/sql/parse_tree_helpers.cc
 * @see https://github.com/mysql/mysql-server/blob/mysql-9.1.0/sql/parse_tree_nodes.cc
 */
final class ResourceGroupNameRule implements RewriteRule
{
    /**
     * The statements that name a resource group with `ident`.
     */
    public const STATEMENTS = ['create_resource_group_stmt', 'alter_resource_group_stmt', 'drop_resource_group_stmt', 'set_resource_group_stmt'];

    /**
     * Gives a quoted resource group name a single-byte alphabet.
     */
    #[Override]
    public function rewrite(TerminalSequence $sequence): TerminalSequence
    {
        foreach (self::STATEMENTS as $statement) {
            foreach ($sequence->occurrences($statement) as $id) {
                $name = $sequence->child($id, 'ident');
                $range = $name === null ? null : $sequence->range($name->id);
                if ($range === null) {
                    continue;
                }
                for ($index = $range[0]; $index < $range[1]; ++$index) {
                    $terminal = $sequence->terminals[$index];
                    if ($terminal->name === 'IDENT_QUOTED') {
                        $sequence = $sequence->replace($index, 1, [
                            $terminal->replaced('RESOURCE_GROUP_IDENT_QUOTED', 'sql/parse_tree_helpers.cc:check_resource_group_name_len'),
                        ], 'sql/parse_tree_helpers.cc:check_resource_group_name_len');
                    }
                }
            }
        }

        return $sequence;
    }
}
