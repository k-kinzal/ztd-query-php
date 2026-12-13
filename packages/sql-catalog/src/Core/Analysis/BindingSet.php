<?php

declare(strict_types=1);

namespace SqlCatalog\Core\Analysis;

use SqlCatalog\Core\Evaluation\Domain;

/**
 * The values one execution of a statement sends with it, kept apart from the statement text.
 *
 * @visibility public
 *
 * @example Two values sent by position
 *     $set = new \SqlCatalog\Core\Analysis\BindingSet([\SqlCatalog\Core\Evaluation\Domain::literal(1), \SqlCatalog\Core\Evaluation\Domain::literal('a')], []);
 *     $set->count() // => 2
 */
final class BindingSet
{
    /**
     * @param list<Domain> $positional The values bound by position, in order
     * @param array<string, Domain> $named The values bound by name, keyed without a leading colon
     * @param bool $complete Whether every value sent is listed; false when the array of values is only partly known
     */
    public function __construct(
        public readonly array $positional,
        public readonly array $named,
        public readonly bool $complete = true,
    ) {
    }

    /**
     * The values of a PHP array of bound values: integer keys by position, string keys by name.
     *
     * @param list<array{string|int|null, Domain}> $entries
     */
    public static function fromEntries(array $entries, bool $complete): self
    {
        $positional = [];
        $named = [];
        foreach ($entries as [$key, $value]) {
            if (is_string($key) && !ctype_digit($key)) {
                $named[ltrim($key, ':')] = $value;
                continue;
            }
            $positional[] = $value;
        }

        return new self($positional, $named, $complete);
    }

    /**
     * How many values are sent.
     */
    public function count(): int
    {
        return count($this->positional) + count($this->named);
    }

    /**
     * The value bound by name, falling back to a numbered position such as `$1` or `%1$s`.
     */
    public function value(?string $name, int $position): ?Domain
    {
        if ($name === null) {
            return $this->positional[$position] ?? null;
        }

        return $this->named[$name] ?? (ctype_digit($name) ? $this->positional[((int) $name) - 1] ?? null : null);
    }

    /**
     * A key that is equal for sets sending the same values.
     */
    public function signature(): string
    {
        $parts = [$this->complete ? 'c' : 'o'];
        foreach ($this->positional as $value) {
            $parts[] = $value->signature();
        }
        $named = $this->named;
        ksort($named);
        foreach ($named as $name => $value) {
            $parts[] = $name . '=' . $value->signature();
        }

        return implode("\x1f", $parts);
    }
}
