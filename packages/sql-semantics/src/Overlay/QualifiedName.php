<?php

declare(strict_types=1);

namespace SqlSemantics\Overlay;

use InvalidArgumentException;

/**
 * An optionally schema-qualified SQL object name with unquoted identifier text.
 *
 * @visibility public
 * @example Formatting a qualified name
 *     (new \SqlSemantics\Overlay\QualifiedName('public', 'users'))->toString() // => 'public.users'
 */
final class QualifiedName
{
    /**
     * @throws InvalidArgumentException When the object name is empty
     */
    public function __construct(
        public readonly ?string $schema,
        public readonly string $name,
    ) {
        if ($name === '') {
            throw new InvalidArgumentException('Qualified name must have a non-empty object name.');
        }
        if ($schema === '') {
            throw new InvalidArgumentException('Schema name must be null or non-empty.');
        }
    }

    /**
     * Formats the name as `schema.name` or `name`.
     */
    public function toString(): string
    {
        return $this->schema === null ? $this->name : $this->schema . '.' . $this->name;
    }

    /**
     * Compares two qualified names under the dialect's case sensitivity rule.
     */
    public function matches(self $other, bool $caseInsensitive = true): bool
    {
        if (!self::equalPart($this->name, $other->name, $caseInsensitive)) {
            return false;
        }
        if ($this->schema === null || $other->schema === null) {
            return $this->schema === $other->schema;
        }

        return self::equalPart($this->schema, $other->schema, $caseInsensitive);
    }

    /**
     * Compares two identifier parts under the dialect's case sensitivity rule.
     */
    public static function equalPart(string $left, string $right, bool $caseInsensitive = true): bool
    {
        return $caseInsensitive ? strtolower($left) === strtolower($right) : $left === $right;
    }
}
