<?php

declare(strict_types=1);

namespace SqlSemantics\Overlay;

use InvalidArgumentException;

/**
 * A half-open byte range `[start, end)` anchoring a semantic fact to the original SQL source.
 *
 * @visibility public
 * @example Slicing the original SQL text covered by a span
 *     (new \SqlSemantics\Overlay\Span(7, 12))->slice('SELECT users FROM t') // => 'users'
 */
final class Span
{
    /**
     * @throws InvalidArgumentException When offsets are negative or inverted
     */
    public function __construct(
        public readonly int $start,
        public readonly int $end,
    ) {
        if ($start < 0 || $end < $start) {
            throw new InvalidArgumentException("Invalid span [{$start}, {$end}).");
        }
    }

    /**
     * Returns the byte length of the span.
     */
    public function length(): int
    {
        return $this->end - $this->start;
    }

    /**
     * Reports whether this span encloses the other span.
     */
    public function contains(self $other): bool
    {
        return $this->start <= $other->start && $other->end <= $this->end;
    }

    /**
     * Reports whether two spans cover the exact same byte offsets.
     */
    public function equals(self $other): bool
    {
        return $this->start === $other->start && $this->end === $other->end;
    }

    /**
     * Extracts the substring of the original SQL text covered by this span.
     */
    public function slice(string $source): string
    {
        return substr($source, $this->start, $this->length());
    }
}
