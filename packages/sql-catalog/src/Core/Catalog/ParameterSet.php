<?php

declare(strict_types=1);

namespace SqlCatalog\Core\Catalog;

/**
 * The values one execution of a statement sends, one for each of its placeholders.
 *
 * A statement's placeholders each list every value they can take. A parameter
 * set says which of those values are sent together, so a value chosen by one
 * branch is never paired with a value chosen by the other.
 *
 * @visibility public
 *
 * @example Reading the values sent together
 *     $set = new \SqlCatalog\Core\Catalog\ParameterSet([new \SqlCatalog\Core\Catalog\ValueDomain('string', ['admin'], true, [])], true);
 *     $set->display() // => "('admin')"
 */
final class ParameterSet
{
    /**
     * @param list<ValueDomain|null> $values One value per placeholder, in order; null when nothing is bound to it
     * @param bool $complete Whether the values sent are all known; false when the array of values is only partly known
     * @param int $extra How many values are sent beyond the placeholders
     */
    public function __construct(
        public readonly array $values,
        public readonly bool $complete = true,
        public readonly int $extra = 0,
    ) {
    }

    /**
     * The values written as a tuple, ending in `…` when more values may be sent than are known.
     */
    public function display(): string
    {
        $written = array_map(static fn (?ValueDomain $value): string => $value === null ? '∅' : $value->display(), $this->values);

        if (!$this->complete) {
            $written[] = '…';
        }

        return '(' . implode(', ', $written) . ')';
    }
}
