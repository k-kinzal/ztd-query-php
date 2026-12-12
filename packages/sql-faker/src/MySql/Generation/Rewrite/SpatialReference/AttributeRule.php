<?php

declare(strict_types=1);

namespace SqlFaker\MySql\Generation\Rewrite\SpatialReference;

use Override;
use SqlFaker\Generation\Token\RewriteRule;
use SqlFaker\Generation\Token\TerminalSequence;

/**
 * PT_create_srs::make_cmd checks the attribute strings of CREATE SPATIAL REFERENCE SYSTEM while parsing.
 *
 * No attribute may contain a control character. NAME and ORGANIZATION must not be empty or begin or
 * end with whitespace, and NAME holds at most 80 characters.
 * @see https://github.com/mysql/mysql-server/blob/mysql-9.1.0/sql/parse_tree_nodes.cc
 * @see https://github.com/mysql/mysql-server/blob/mysql-9.1.0/sql/parse_tree_nodes.h
 */
final class AttributeRule implements RewriteRule
{
    /**
     * The string domain of each attribute, by the keyword that introduces it.
     */
    public const DOMAINS = [
        'NAME_SYM' => 'SRS_NAME_STRING',
        'ORGANIZATION_SYM' => 'SRS_NAME_STRING',
        'DEFINITION_SYM' => 'SRS_TEXT_STRING',
        'DESCRIPTION_SYM' => 'SRS_TEXT_STRING',
    ];

    /**
     * Gives each attribute string the domain the statement accepts.
     */
    #[Override]
    public function rewrite(TerminalSequence $sequence): TerminalSequence
    {
        foreach ($sequence->terminals as $index => $terminal) {
            $domain = self::DOMAINS[$sequence->nameAt($index - 1) ?? ''] ?? null;
            if ($domain !== null && $terminal->name === 'TEXT_STRING' && $terminal->within('srs_attributes')) {
                $sequence = $sequence->replace($index, 1, [
                    $terminal->replaced($domain, 'sql/parse_tree_nodes.cc:PT_create_srs::make_cmd'),
                ], 'sql/parse_tree_nodes.cc:PT_create_srs::make_cmd');
            }
        }

        return $sequence;
    }
}
