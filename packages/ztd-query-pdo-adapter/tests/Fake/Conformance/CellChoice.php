<?php

declare(strict_types=1);

namespace Tests\Fake\Conformance;

/**
 * What one row of a generated write gives the column under test.
 */
enum CellChoice: string
{
    case Value = 'value';
    case Null = 'NULL';
    case Default = 'DEFAULT';

    /**
     * Returns the SQL of the choice for the row at a position, given the literal the row would write as a value.
     */
    public function sql(string $value): string
    {
        return match ($this) {
            self::Value => $value,
            self::Null => 'NULL',
            self::Default => 'DEFAULT',
        };
    }
}
