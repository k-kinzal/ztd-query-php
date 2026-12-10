<?php

declare(strict_types=1);

namespace SqlSemantics\Overlay\Binding;

use SqlSemantics\Overlay\QualifiedName;

/**
 * Ordered output fields of a query, CTE, subquery, or RETURNING clause.
 *
 * When `$complete` is false, an unexpanded `*` over an undeclared relation
 * makes the exact column list open.
 *
 * @visibility public
 * @example Looking up a field by position
 *     $field = new \SqlSemantics\Overlay\Binding\Field('a', new \SqlSemantics\Overlay\Span(7, 8), \SqlSemantics\Overlay\TypeHint::unknown(), \SqlSemantics\Overlay\Nullability::Unknown);
 *     (new \SqlSemantics\Overlay\Binding\RowShape([$field], true))->field(0) === $field // => true
 */
final class RowShape
{
    /**
     * @param list<Field> $fields Output fields in written/expanded order
     * @param bool $complete Whether every output column is known (no unexpanded open star)
     */
    public function __construct(
        public readonly array $fields,
        public readonly bool $complete,
    ) {
    }

    /**
     * Returns the single field at a 0-based index or uniquely matching a name, or null.
     */
    public function field(int|string $key, bool $caseInsensitive = true): ?Field
    {
        if (is_int($key)) {
            return $this->fields[$key] ?? null;
        }
        $matches = $this->matching($key, $caseInsensitive);

        return count($matches) === 1 ? $matches[0] : null;
    }

    /**
     * Returns all fields whose name matches the given identifier.
     *
     * @return list<Field>
     */
    public function matching(string $name, bool $caseInsensitive = true): array
    {
        $matches = [];
        foreach ($this->fields as $field) {
            if ($field->name !== null && QualifiedName::equalPart($field->name, $name, $caseInsensitive)) {
                $matches[] = $field;
            }
        }

        return $matches;
    }

    /**
     * Returns the number of statically known fields.
     */
    public function count(): int
    {
        return count($this->fields);
    }
}
