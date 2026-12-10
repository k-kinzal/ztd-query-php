<?php

declare(strict_types=1);

namespace SqlSemantics\Overlay;

/**
 * Whether a column, expression, or output field may evaluate to NULL.
 *
 * @visibility public
 * @example Checking nullability values
 *     \SqlSemantics\Overlay\Nullability::NonNull->value // => 'non_null'
 */
enum Nullability: string
{
    case NonNull = 'non_null';
    case Nullable = 'nullable';
    case Unknown = 'unknown';

    /**
     * Combines two nullabilities under a union or outer join.
     */
    public function widen(self $other): self
    {
        if ($this === self::Nullable || $other === self::Nullable) {
            return self::Nullable;
        }
        if ($this === self::Unknown || $other === self::Unknown) {
            return self::Unknown;
        }

        return self::NonNull;
    }
}
