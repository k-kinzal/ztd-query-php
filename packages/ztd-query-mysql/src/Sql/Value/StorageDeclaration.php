<?php

declare(strict_types=1);

namespace ZtdQuery\Platform\MySql\Sql\Value;

use ZtdQuery\Schema\ColumnDeclaration;

/**
 * The type a value can be stored in, in a SELECT, so that MySQL converts it exactly as it converts a value written to
 * a column of the declared type.
 *
 * A column of a `JSON_TABLE` has the type it declares, and {@see ColumnStorage::assign()} stores values in a column of
 * this type. MySQL then converts them as it converts a value written to a table column of that type. Only types it
 * converts the same way in such a column are given:
 *
 * - integer types, `BOOL`, `SERIAL`, `BIT`, `YEAR`
 * - `DECIMAL`, `FLOAT`, `DOUBLE` and their synonyms
 * - `DATE`, `DATETIME`, `TIMESTAMP`, `TIME`
 * - `CHAR`, `VARCHAR`, `BINARY`, `VARBINARY` and their synonyms
 * - `JSON`
 *
 * Other types are left out. A `TEXT` or `BLOB` column of a `JSON_TABLE` keeps a value longer than the type
 * allows, and an `ENUM` or `SET` column keeps a value that is not one of its members.
 *
 * @example Read the type a value is stored in
 *     $types = new \ZtdQuery\Platform\MySql\Sql\Value\StorageDeclaration();
 *     $types->of(new \ZtdQuery\Schema\ColumnDeclaration(\ZtdQuery\Schema\ColumnTypeFamily::INTEGER, 'TINYINT UNSIGNED')) // => 'TINYINT UNSIGNED'
 *     $types->of(new \ZtdQuery\Schema\ColumnDeclaration(\ZtdQuery\Schema\ColumnTypeFamily::STRING, 'varchar(3) CHARACTER SET latin1')) // => 'varchar(3) CHARACTER SET latin1'
 *     $types->of(new \ZtdQuery\Schema\ColumnDeclaration(\ZtdQuery\Schema\ColumnTypeFamily::STRING, "ENUM('a','b')")) // => null
 *     $types->of(new \ZtdQuery\Schema\ColumnDeclaration(\ZtdQuery\Schema\ColumnTypeFamily::TEXT, 'TINYTEXT')) // => null
 * @visibility ZtdQuery\Platform\MySql
 */
final class StorageDeclaration
{
    private const STORED = [
        'TINYINT', 'SMALLINT', 'MEDIUMINT', 'MIDDLEINT', 'INT', 'INTEGER', 'BIGINT',
        'INT1', 'INT2', 'INT3', 'INT4', 'INT8', 'BOOL', 'BOOLEAN', 'SERIAL', 'BIT', 'YEAR',
        'DECIMAL', 'DEC', 'NUMERIC', 'FIXED', 'FLOAT', 'FLOAT4', 'FLOAT8', 'DOUBLE', 'REAL',
        'DATE', 'DATETIME', 'TIMESTAMP', 'TIME',
        'CHAR', 'CHARACTER', 'NCHAR', 'VARCHAR', 'VARCHARACTER', 'NVARCHAR', 'NATIONAL', 'BINARY', 'VARBINARY',
        'JSON',
    ];

    /**
     * Returns the type a value written to a column of the given type is stored in, or null when no column of a
     * `JSON_TABLE` converts it as the column does.
     *
     * The type is the column's own declaration, so that its length, precision, sign, character set and collation
     * are those of the column.
     */
    public function of(ColumnDeclaration $type): ?string
    {
        $declared = trim($type->nativeType, " \n\r\t\v\x00");
        if ($declared === '' || preg_match('/^[A-Za-z0-9_]+/', $declared, $match) !== 1) {
            return null;
        }
        $base = strtoupper($match[0]);
        if (!in_array($base, self::STORED, true) || preg_match('/[\'"`;]|--|\/\*|#/', $declared) === 1) {
            return null;
        }
        if ($base === 'NATIONAL' && preg_match('/^NATIONAL\s+(CHAR|CHARACTER|VARCHAR|VARCHARACTER)\b/i', $declared) !== 1) {
            return null;
        }

        return $declared;
    }
}
