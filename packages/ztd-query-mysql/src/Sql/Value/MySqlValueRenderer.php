<?php

declare(strict_types=1);

namespace ZtdQuery\Platform\MySql\Sql\Value;

use Stringable;
use ZtdQuery\Platform\CastRenderer;
use ZtdQuery\Platform\ValueRenderer;
use ZtdQuery\Schema\ColumnDeclaration;

/**
 * Encodes shadow values without relying on MySQL string escape modes.
 *
 * A YEAR value held as digits, such as `2026` or `0000` as a YEAR column reads back, is written as an integer: cast to
 * YEAR, the integer 0 is the year 0000, where the string '0000' would be the year 2000.
 */
final class MySqlValueRenderer implements ValueRenderer
{
    /**
     * Configure the dependencies used by this operation.
     */
    public function __construct(private readonly CastRenderer $castRenderer = new MySqlCastRenderer())
    {
    }

    /**
     * Render Value for the supplied MySQL input.
     */
    public function renderValue(mixed $value, ?ColumnDeclaration $type = null): string
    {
        if ($value === null) {
            return 'NULL';
        }

        if ($type === null && is_bool($value)) {
            return $value ? 'TRUE' : 'FALSE';
        }

        if ($type === null && is_float($value)) {
            return var_export($value, true);
        }

        if ($type === null && $value instanceof Stringable) {
            return (string) $value;
        }

        $resolvedType = $type ?? (new ScalarExpression())->inferType($value);
        if ((new YearColumn())->matches($resolvedType) && (is_int($value) || (is_string($value) && preg_match('/^-?\d+$/', $value) === 1))) {
            return $this->castRenderer->renderCast((string) (int) $value, $resolvedType);
        }
        $expression = (new ScalarExpression())->renderExpression($value, $resolvedType, $type !== null);

        return $this->castRenderer->renderCast($expression, $resolvedType);
    }
}
