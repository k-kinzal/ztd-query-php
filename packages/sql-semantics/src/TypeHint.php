<?php

declare(strict_types=1);

namespace SqlSemantics;

/**
 * Type information attached to a column declaration, expression, or output field.
 *
 * @visibility public
 * @example Creating a typed hint from a declared SQL type
 *     (new \SqlSemantics\TypeHint(\SqlSemantics\TypeCategory::Integer, 'BIGINT'))->declaredType // => 'BIGINT'
 */
final class TypeHint
{
    /**
     * Construct a type hint from a broad category, optional declared SQL type, and structural type parameters.
     *
     * @param TypeCategory $category     Broad SQL type category.
     * @param ?string      $declaredType Raw declared SQL type name when known.
     * @param ?int         $length       Declared character, binary, or display length (e.g. VARCHAR(255)).
     * @param ?int         $precision    Declared numeric precision (e.g. DECIMAL(10, 2)).
     * @param ?int         $scale        Declared numeric scale (e.g. DECIMAL(10, 2)).
     * @param bool         $unsigned     Whether the declared numeric type carries the UNSIGNED modifier.
     * @param list<string> $enumValues   Decoded member values for ENUM or SET type declarations.
     */
    public function __construct(
        public readonly TypeCategory $category,
        public readonly ?string $declaredType = null,
        public readonly ?int $length = null,
        public readonly ?int $precision = null,
        public readonly ?int $scale = null,
        public readonly bool $unsigned = false,
        public readonly array $enumValues = [],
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
     * Classifies a declared SQL type name into a broad category and extracts structural parameters.
     *
     * @param ?string $declaredType     Raw SQL type declaration or null.
     * @param bool    $backslashEscapes Whether backslash introduces escapes inside quoted ENUM/SET literals.
     * @return self Classified type hint.
     */
    public static function fromDeclaredType(?string $declaredType, bool $backslashEscapes = true): self
    {
        if ($declaredType === null || trim($declaredType, " \n\r\t\v\x00") === '') {
            return self::unknown();
        }

        return DeclaredTypeParser::parse(trim($declaredType, " \n\r\t\v\x00"), $backslashEscapes);
    }
}
