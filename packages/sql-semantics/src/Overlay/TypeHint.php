<?php

declare(strict_types=1);

namespace SqlSemantics\Overlay;

/**
 * Type information attached to a column declaration, expression, or output field.
 *
 * @visibility public
 * @example Creating a typed hint from a declared SQL type
 *     (new \SqlSemantics\Overlay\TypeHint(\SqlSemantics\Overlay\TypeCategory::Integer, 'BIGINT'))->declaredType // => 'BIGINT'
 */
final class TypeHint
{
    /**
     * Construct a type hint from a broad category and optional declared SQL type.
     *
     * @param TypeCategory $category     Broad SQL type category.
     * @param ?string      $declaredType Raw declared SQL type name when known.
     */
    public function __construct(
        public readonly TypeCategory $category,
        public readonly ?string $declaredType = null,
    ) {
    }

    /**
     * Returns an unknown type hint when no static type is available.
     *
     * @return self Unknown type hint instance.
     */
    public static function unknown(): self
    {
        return new self(TypeCategory::Unknown);
    }

    /**
     * Classifies a declared SQL type name into a broad category.
     *
     * @param ?string $declaredType Raw SQL type declaration or null.
     * @return self Classified type hint.
     */
    public static function fromDeclaredType(?string $declaredType): self
    {
        if ($declaredType === null || trim($declaredType) === '') {
            return self::unknown();
        }
        $trimmed = trim($declaredType);

        return new self(TypeCategory::fromUpperType(strtoupper($trimmed)), $trimmed);
    }
}
