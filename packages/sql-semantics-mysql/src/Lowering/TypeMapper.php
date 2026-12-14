<?php

declare(strict_types=1);

namespace SqlSemantics\Platform\MySql\Lowering;

use SqlSemantics\TypeCategory;
use SqlSemantics\TypeHint;

/**
 * Maps MySQL SQL type names and function calls to coarse `TypeHint` values.
 *
 * @visibility SqlSemantics\Platform\MySql\Lowering
 */
final class TypeMapper
{
    /**
     * Maps a raw MySQL type specification (e.g. `INT`, `VARCHAR(100)`, `DECIMAL(10,2)`) to a `TypeHint`.
     */
    public static function fromDeclaredType(?string $raw, bool $backslashEscapes = true): TypeHint
    {
        if ($raw === null || trim($raw, " \n\r\t\v\x00") === '') {
            return TypeHint::unknown();
        }
        $normalized = trim($raw, " \n\r\t\v\x00");
        $head = strtoupper(preg_replace('/\s*\(.*/s', '', $normalized) ?? '');
        $token = strtok($head, " \t\n\r");
        $first = $token !== false ? $token : '';

        $category = match ($first) {
            'BOOL', 'BOOLEAN' => TypeCategory::Boolean,
            'TINYINT', 'SMALLINT', 'MEDIUMINT', 'INT', 'INT1', 'INT2', 'INT3', 'INT4', 'INT8', 'INTEGER', 'BIGINT', 'BIT', 'YEAR', 'SERIAL' => TypeCategory::Integer,
            'FLOAT', 'FLOAT4', 'FLOAT8', 'DOUBLE', 'REAL' => TypeCategory::Float,
            'DECIMAL', 'DEC', 'NUMERIC', 'FIXED' => TypeCategory::Numeric,
            'CHAR', 'NCHAR', 'VARCHAR', 'NVARCHAR', 'NATIONAL', 'CHARACTER', 'TINYTEXT', 'TEXT', 'MEDIUMTEXT', 'LONGTEXT', 'ENUM', 'SET', 'LONG' => TypeCategory::Text,
            'BINARY', 'VARBINARY', 'TINYBLOB', 'BLOB', 'MEDIUMBLOB', 'LONGBLOB', 'GEOMETRY', 'POINT', 'LINESTRING', 'POLYGON', 'MULTIPOINT', 'MULTILINESTRING', 'MULTIPOLYGON', 'GEOMETRYCOLLECTION', 'VECTOR' => TypeCategory::Blob,
            'DATE', 'TIME', 'DATETIME', 'TIMESTAMP' => TypeCategory::DateTime,
            'JSON' => TypeCategory::Json,
            default => TypeCategory::Unknown,
        };

        $parsed = TypeHint::fromDeclaredType($normalized, $backslashEscapes);

        return new TypeHint(
            $category,
            $normalized,
            $parsed->length,
            $parsed->precision,
            $parsed->scale,
            $parsed->unsigned,
            $parsed->enumValues,
        );
    }

    /**
     * Reports whether `$raw` is MySQL's `SERIAL` shorthand type (`BIGINT UNSIGNED NOT NULL AUTO_INCREMENT UNIQUE`).
     */
    public static function isSerialType(?string $raw): bool
    {
        if ($raw === null || trim($raw, " \n\r\t\v\x00") === '') {
            return false;
        }
        $head = strtoupper(preg_replace('/\s*\(.*/s', '', trim($raw, " \n\r\t\v\x00")) ?? '');
        $token = strtok($head, " \t\n\r");

        return $token === 'SERIAL';
    }

    /**
     * Infers the `TypeHint` returned by a known MySQL function name.
     */
    public static function fromFunctionName(string $name): TypeHint
    {
        $category = match (strtoupper($name)) {
            'COUNT', 'ROW_NUMBER', 'RANK', 'DENSE_RANK', 'NTILE', 'LENGTH', 'CHAR_LENGTH', 'CHARACTER_LENGTH', 'OCTET_LENGTH', 'BIT_LENGTH', 'LOCATE', 'INSTR', 'UNIX_TIMESTAMP', 'YEAR', 'MONTH', 'DAY', 'DAYOFMONTH', 'HOUR', 'MINUTE', 'SECOND', 'DATEDIFF', 'SIGN', 'FLOOR', 'CEIL', 'CEILING' => TypeCategory::Integer,
            'AVG', 'STD', 'STDDEV', 'STDDEV_POP', 'STDDEV_SAMP', 'VARIANCE', 'VAR_POP', 'VAR_SAMP', 'SIN', 'COS', 'TAN', 'SQRT', 'POW', 'POWER', 'EXP', 'LN', 'LOG', 'LOG2', 'LOG10', 'RAND', 'PI' => TypeCategory::Float,
            'SUM', 'ROUND', 'TRUNCATE' => TypeCategory::Numeric,
            'CONCAT', 'CONCAT_WS', 'GROUP_CONCAT', 'LOWER', 'LCASE', 'UPPER', 'UCASE', 'TRIM', 'LTRIM', 'RTRIM', 'SUBSTR', 'SUBSTRING', 'LEFT', 'RIGHT', 'REPLACE', 'REVERSE', 'REPEAT', 'LPAD', 'RPAD', 'FORMAT', 'HEX', 'MD5', 'SHA1', 'SHA2', 'UUID', 'DATABASE', 'SCHEMA', 'USER', 'VERSION' => TypeCategory::Text,
            'CURDATE', 'CURRENT_DATE', 'DATE', 'CURTIME', 'CURRENT_TIME', 'TIME', 'NOW', 'CURRENT_TIMESTAMP', 'LOCALTIME', 'LOCALTIMESTAMP', 'SYSDATE', 'UTC_TIMESTAMP', 'FROM_UNIXTIME' => TypeCategory::DateTime,
            'JSON_OBJECT', 'JSON_ARRAY', 'JSON_EXTRACT', 'JSON_MERGE_PRESERVE', 'JSON_SET', 'JSON_REMOVE', 'JSON_ARRAYAGG', 'JSON_OBJECTAGG' => TypeCategory::Json,
            'JSON_CONTAINS', 'JSON_VALID', 'ISNULL' => TypeCategory::Boolean,
            default => TypeCategory::Unknown,
        };

        return new TypeHint($category);
    }

    /**
     * Combines two `TypeHint` values across set-operation branches.
     */
    public static function widen(TypeHint $left, TypeHint $right): TypeHint
    {
        if ($left->category === $right->category) {
            return $left;
        }
        if ($left->category === TypeCategory::Unknown) {
            return $right;
        }
        if ($right->category === TypeCategory::Unknown) {
            return $left;
        }
        $numeric = [TypeCategory::Integer, TypeCategory::Float, TypeCategory::Numeric];
        if (in_array($left->category, $numeric, true) && in_array($right->category, $numeric, true)) {
            return new TypeHint(in_array(TypeCategory::Float, [$left->category, $right->category], true) ? TypeCategory::Float : TypeCategory::Numeric);
        }

        return new TypeHint(TypeCategory::Text);
    }
}
