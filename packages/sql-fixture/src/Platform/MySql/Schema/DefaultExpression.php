<?php

declare(strict_types=1);

namespace SqlFixture\Platform\MySql\Schema;

/**
 * Interprets a SQL default expression.
 *
 * @visibility root
 */
final class DefaultExpression
{
    /**
     * Interprets the text of a DEFAULT clause while preserving SQL expressions.
     */
    public function extractDefault(?string $expression): int|float|bool|string|null
    {
        if ($expression === null) {
            return null;
        }
        if (preg_match('/^[\'"](.*)[\'"]\s*$/s', $expression, $matches) === 1) {
            return $matches[1];
        }
        $keyword = strtoupper($expression);
        if ($keyword === 'NULL') {
            return null;
        }
        if ($keyword === 'TRUE') {
            return true;
        }
        if ($keyword === 'FALSE') {
            return false;
        }
        if (is_numeric($expression)) {
            if (str_contains($expression, '.')) {
                return (float) $expression;
            }
            return (int) $expression;
        }
        return $expression;
    }
}
