<?php

declare(strict_types=1);

namespace ZtdQuery\Platform\MySql\Rewrite\Projection;

use ZtdQuery\Schema\ColumnDeclaration;
use ZtdQuery\Schema\ColumnTypeFamily;

/**
 * The value MySQL stores in a NOT NULL column without a default that an INSERT leaves out, when it does not refuse
 * the row: outside strict mode, or with IGNORE.
 *
 * It is the type's implicit default (https://dev.mysql.com/doc/refman/8.4/en/data-type-defaults.html): 0 for a
 * number, the empty string for a string, the first member of an ENUM, and the zero value of a temporal type.
 *
 * @visibility ZtdQuery\Platform\MySql
 */
final class ZeroFill
{
    /**
     * Returns the implicit default of a column's type as SQL, or NULL when the type is not known.
     */
    public function of(?ColumnDeclaration $type): string
    {
        if ($type === null) {
            return 'NULL';
        }
        if (preg_match("/^\\s*enum\\s*\\(\\s*('(?:[^']|'')*')/i", $type->nativeType, $member) === 1) {
            return $member[1];
        }
        return match ($type->family) {
            ColumnTypeFamily::INTEGER, ColumnTypeFamily::FLOAT, ColumnTypeFamily::DOUBLE, ColumnTypeFamily::DECIMAL, ColumnTypeFamily::BOOLEAN => '0',
            ColumnTypeFamily::STRING, ColumnTypeFamily::TEXT, ColumnTypeFamily::BINARY => "''",
            ColumnTypeFamily::DATE => "'0000-00-00'",
            ColumnTypeFamily::TIME => "'00:00:00'",
            ColumnTypeFamily::DATETIME, ColumnTypeFamily::TIMESTAMP => "'0000-00-00 00:00:00'",
            ColumnTypeFamily::JSON => "'null'",
            ColumnTypeFamily::UNKNOWN => 'NULL',
        };
    }
}
