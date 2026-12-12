<?php

declare(strict_types=1);

namespace SqlFixture\Platform\MySql\Schema;

use SqlFixture\Schema\TypeShape;
use SqlParser\Parser\Node;

/**
 * Reads the type MySQL stores for a column from the `type` node of its definition.
 *
 * The lexer already reads a synonym as the symbol of the type it names: INTEGER and INT4
 * as INT, INT1 as TINYINT, MIDDLEINT as MEDIUMINT, FLOAT8 as DOUBLE, DEC as DECIMAL,
 * CHARACTER as CHAR and VARCHARACTER as VARCHAR. The remaining spellings are resolved as
 * the server resolves them when it creates the column: REAL is DOUBLE, FLOAT(p) is DOUBLE
 * when p exceeds 24, NUMERIC and FIXED are DECIMAL, BOOL is TINYINT(1), SERIAL is BIGINT,
 * the national and VARYING forms are CHAR and VARCHAR, LONG and LONG VARCHAR are
 * MEDIUMTEXT, LONG VARBINARY is MEDIUMBLOB, and the binary character set (BYTE or
 * CHARACTER SET binary) turns CHAR, VARCHAR and the TEXT types into BINARY, VARBINARY and
 * the BLOB types.
 *
 * @see https://github.com/mysql/mysql-server/blob/mysql-8.4.7/sql/sql_yacc.yy
 * @see https://github.com/mysql/mysql-server/blob/mysql-8.4.7/sql/lex.h
 * @see https://dev.mysql.com/doc/refman/8.4/en/other-vendor-data-types.html
 * @see https://dev.mysql.com/doc/refman/8.4/en/floating-point-types.html
 * @visibility root
 */
final class TypeParameters
{
    /**
     * The type each leading symbol names, before character sets and lengths are applied.
     */
    public const LEADING_SYMBOLS = [
        'REAL' => 'DOUBLE',
        'NUMERIC' => 'DECIMAL',
        'FIXED' => 'DECIMAL',
        'BOOL' => 'TINYINT',
        'BOOLEAN' => 'TINYINT',
        'SERIAL' => 'BIGINT',
        'NCHAR' => 'CHAR',
        'NATIONAL' => 'CHAR',
        'NVARCHAR' => 'VARCHAR',
        'LONG' => 'MEDIUMTEXT',
    ];

    /**
     * The symbols of the numbers a length, precision or scale is written with.
     */
    public const NUMBER_SYMBOLS = ['NUM', 'LONG_NUM', 'ULONGLONG_NUM', 'DECIMAL_NUM'];

    /**
     * The type a binary character set turns each character type into.
     */
    public const BINARY_TYPES = [
        'CHAR' => 'BINARY',
        'VARCHAR' => 'VARBINARY',
        'TINYTEXT' => 'TINYBLOB',
        'TEXT' => 'BLOB',
        'MEDIUMTEXT' => 'MEDIUMBLOB',
        'LONGTEXT' => 'LONGBLOB',
    ];

    /**
     * Names the symbols of the type in order, without the `_SYM` and `_SYN` suffixes that differ between releases.
     *
     * @return list<string>
     */
    public function symbols(Node $type): array
    {
        $symbols = [];
        foreach ($type->tokens() as $token) {
            $symbols[] = preg_replace('/_SY[MN]$/', '', $token->name) ?? $token->name;
        }
        return $symbols;
    }

    /**
     * Recognizes the binary character set, written as BYTE or as a CHARACTER SET naming binary.
     */
    public function hasBinaryCharset(Node $type): bool
    {
        if (in_array('BYTE', $this->symbols($type), true)) {
            return true;
        }
        foreach ($type->find('charset_name') as $charset) {
            if (strtolower(trim($charset->toString(), " \t\r\n`'\"")) === 'binary') {
                return true;
            }
        }
        return false;
    }

    /**
     * Recognizes UNSIGNED, and the ZEROFILL and SERIAL that imply it.
     */
    public function isUnsigned(Node $type): bool
    {
        return array_intersect(['UNSIGNED', 'ZEROFILL', 'SERIAL'], $this->symbols($type)) !== [];
    }

    /**
     * Names the type the server stores, before a length or precision decides between FLOAT and DOUBLE.
     */
    public function storedName(Node $type): string
    {
        $symbols = $this->symbols($type);
        $leading = $symbols[0] ?? '';
        $name = self::LEADING_SYMBOLS[$leading] ?? $leading;
        if ($name === 'CHAR' && array_intersect(['VARYING', 'VARCHAR'], $symbols) !== []) {
            $name = 'VARCHAR';
        }
        if ($leading === 'LONG' && in_array('VARBINARY', $symbols, true)) {
            $name = 'MEDIUMBLOB';
        }
        if ($this->hasBinaryCharset($type)) {
            $name = self::BINARY_TYPES[$name] ?? $name;
        }
        return $name;
    }

    /**
     * Interprets the declared type as the type, length, precision and scale the server stores.
     */
    public function parse(Node $type): TypeShape
    {
        $numbers = [];
        foreach ($type->tokens() as $token) {
            if (in_array($token->name, self::NUMBER_SYMBOLS, true)) {
                $numbers[] = (int) $token->text;
            }
        }
        $leading = $this->symbols($type)[0] ?? '';
        $name = $this->storedName($type);

        return match (true) {
            $name === 'DECIMAL' => new TypeShape($name, null, $numbers[0] ?? 10, $numbers[1] ?? 0),
            $leading === 'BOOL' || $leading === 'BOOLEAN' => new TypeShape($name, 1),
            $name === 'FLOAT' && count($numbers) === 1 => new TypeShape($numbers[0] > 24 ? 'DOUBLE' : 'FLOAT'),
            default => new TypeShape($name, $numbers[0] ?? null),
        };
    }
}
