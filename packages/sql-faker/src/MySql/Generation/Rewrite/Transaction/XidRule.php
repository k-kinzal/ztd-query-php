<?php

declare(strict_types=1);

namespace SqlFaker\MySql\Generation\Rewrite\Transaction;

use Override;
use SqlFaker\Generation\Token\RewriteRule;
use SqlFaker\Generation\Token\TerminalSequence;

/**
 * sql_yacc.yy:xid aborts the parse when a transaction identifier part holds more than
 * MAXGTRIDSIZE or MAXBQUALSIZE (64) bytes, or when the format identifier is above LONG_MAX.
 * @see https://github.com/mysql/mysql-server/blob/mysql-8.4.7/sql/sql_yacc.yy
 * @see https://github.com/mysql/mysql-server/blob/mysql-8.4.7/sql/xa.h
 */
final class XidRule implements RewriteRule
{
    /**
     * Number forms whose value can exceed LONG_MAX, as the format identifier reads them.
     */
    private const OVERFLOWING_NUMBERS = ['ULONGLONG_NUM', 'DECIMAL_NUM', 'FLOAT_NUM'];

    /**
     * Gives quoted identifier parts their 64-byte domain and the format identifier an integer within LONG_MAX.
     */
    #[Override]
    public function rewrite(TerminalSequence $sequence): TerminalSequence
    {
        foreach ($sequence->occurrences('xid') as $id) {
            $range = $sequence->range($id);
            for ($index = $range[0] ?? 0; $index < ($range[1] ?? 0); $index++) {
                $terminal = $sequence->terminals[$index];
                $name = match (true) {
                    $terminal->name === 'TEXT_STRING' && $terminal->within('text_string') => 'XID_TEXT_STRING',
                    in_array($terminal->name, self::OVERFLOWING_NUMBERS, true) && $terminal->within('ulong_num') => 'NUM',
                    default => null,
                };
                if ($name !== null) {
                    $sequence = $sequence->replace($index, 1, [$terminal->replaced($name, 'sql/sql_yacc.yy:xid')], 'sql/sql_yacc.yy:xid');
                }
            }
        }

        return $sequence;
    }
}
