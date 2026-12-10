<?php

declare(strict_types=1);

namespace SqlSemantics\Overlay;

/**
 * Broad dialect-independent value type category inferred from declarations and expressions.
 *
 * @visibility public
 * @example Checking a type category value
 *     \SqlSemantics\Overlay\TypeCategory::Integer->value // => 'integer'
 */
enum TypeCategory: string
{
    case Integer = 'integer';
    case Float = 'float';
    case Numeric = 'numeric';
    case Text = 'text';
    case Blob = 'blob';
    case Boolean = 'boolean';
    case DateTime = 'datetime';
    case Json = 'json';
    case Null = 'null';
    case Unknown = 'unknown';

    /**
     * Classifies an upper-cased SQL type name into a broad category.
     *
     * @param string $upper Upper-cased SQL type string.
     * @return self Classified type category.
     */
    public static function fromUpperType(string $upper): self
    {
        $rules = [
            ['category' => self::Integer, 'tokens' => ['INT', 'SERIAL']],
            ['category' => self::Boolean, 'tokens' => ['BOOL']],
            ['category' => self::Text, 'tokens' => ['CHAR', 'CLOB', 'TEXT', 'UUID', 'ENUM']],
            ['category' => self::Blob, 'tokens' => ['BLOB', 'BYTEA', 'BINARY']],
            ['category' => self::Float, 'tokens' => ['REAL', 'FLOA', 'DOUB']],
            ['category' => self::Numeric, 'tokens' => ['NUM', 'DEC', 'MONEY']],
            ['category' => self::DateTime, 'tokens' => ['DATE', 'TIME', 'YEAR', 'INTERVAL']],
            ['category' => self::Json, 'tokens' => ['JSON']],
        ];

        foreach ($rules as $rule) {
            foreach ($rule['tokens'] as $token) {
                if (str_contains($upper, $token)) {
                    return $rule['category'];
                }
            }
        }

        return self::Unknown;
    }
}
