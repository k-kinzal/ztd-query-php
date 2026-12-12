<?php

declare(strict_types=1);

namespace ZtdQuery\Adapter\Mysqli\Driver;

/**
 * Gives a row read over the text protocol the PHP types the prepared-statement protocol gives it.
 *
 * Over the text protocol mysqli returns every value as a string; over the prepared-statement
 * protocol it returns integers as int and FLOAT and DOUBLE as float. A simulated write may be read
 * back either way, and the session compares the values it keeps strictly, so the rows a write
 * reads back are given one set of types whichever protocol carried them.
 */
final class MysqliBinaryProtocolCoercion
{
    private const INTEGER_TYPES = [MYSQLI_TYPE_TINY, MYSQLI_TYPE_SHORT, MYSQLI_TYPE_LONG, MYSQLI_TYPE_INT24, MYSQLI_TYPE_LONGLONG, MYSQLI_TYPE_BIT];

    private const FLOAT_TYPES = [MYSQLI_TYPE_FLOAT, MYSQLI_TYPE_DOUBLE];

    /**
     * Convert the values of a row as the prepared-statement protocol types them.
     *
     * An integer column becomes int unless it is ZEROFILL or its value does not fit a PHP int, and a
     * FLOAT or DOUBLE column becomes float; every other value, and every value that is not a string, is
     * left as it is.
     *
     * @param array<string, mixed> $row
     * @param array<string, array{type: int, flags: int}> $fields Column type and flags by column name.
     * @return array<string, mixed>
     */
    public function row(array $row, array $fields): array
    {
        $converted = [];
        foreach ($row as $column => $value) {
            $converted[$column] = is_string($value) && isset($fields[$column]) ? $this->value($value, $fields[$column]['type'], $fields[$column]['flags']) : $value;
        }

        return $converted;
    }

    /**
     * Convert one text-protocol value of a column of the given type and flags.
     */
    public function value(string $value, int $type, int $flags): int|float|string
    {
        if (in_array($type, self::FLOAT_TYPES, true)) {
            return (float) $value;
        }
        if (!in_array($type, self::INTEGER_TYPES, true) || ($flags & MYSQLI_ZEROFILL_FLAG) !== 0) {
            return $value;
        }
        $integer = filter_var($value, FILTER_VALIDATE_INT);

        return $integer === false ? $value : $integer;
    }
}
