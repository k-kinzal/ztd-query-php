<?php

declare(strict_types=1);

namespace ZtdQuery\Platform\MySql\Sql\Value;

use ZtdQuery\Schema\ColumnDeclaration;
use ZtdQuery\Schema\ColumnTypeFamily;

/**
 * Recognises the YEAR type of a MySQL column.
 *
 * @example Recognise a YEAR column
 *     $year = new \ZtdQuery\Platform\MySql\Sql\Value\YearColumn();
 *     $year->matches(new \ZtdQuery\Schema\ColumnDeclaration(\ZtdQuery\Schema\ColumnTypeFamily::INTEGER, 'year(4)')) // => true
 *     $year->matches(new \ZtdQuery\Schema\ColumnDeclaration(\ZtdQuery\Schema\ColumnTypeFamily::INTEGER, 'INT')) // => false
 */
final class YearColumn
{
    /**
     * Answers whether a column is declared YEAR or YEAR(4).
     *
     * A column of a text family is not one, whatever its native type reads.
     */
    public function matches(?ColumnDeclaration $type): bool
    {
        return $type !== null
            && in_array($type->family, [ColumnTypeFamily::INTEGER, ColumnTypeFamily::UNKNOWN], true)
            && preg_match('/^\s*YEAR\s*(?:\(\s*4\s*\))?\s*$/i', $type->nativeType) === 1;
    }
}
