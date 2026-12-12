<?php

declare(strict_types=1);

namespace ZtdQuery\Platform\MySql\Sql\Value;

use ZtdQuery\Platform\CastRenderer;
use ZtdQuery\Schema\ColumnDeclaration;

/**
 * Renders the value a write leaves in a column, as the shadow holds it.
 *
 * The value is cast to the column's type. A YEAR value is then written as the four digits a YEAR column reads back
 * as, such as `2026` or `0000`, so that a value a write computes and a value read from the table are the same.
 *
 * @example Render the value a write stores in a YEAR column
 *     $stored = new \ZtdQuery\Platform\MySql\Sql\Value\ColumnStorage(new \ZtdQuery\Platform\MySql\Sql\Value\MySqlCastRenderer());
 *     $stored->render('26', new \ZtdQuery\Schema\ColumnDeclaration(\ZtdQuery\Schema\ColumnTypeFamily::INTEGER, 'YEAR')) // => "LPAD(CAST(CAST(26 AS YEAR) AS CHAR), 4, '0')"
 *     $stored->render('1.6', new \ZtdQuery\Schema\ColumnDeclaration(\ZtdQuery\Schema\ColumnTypeFamily::INTEGER, 'INT')) // => 'CAST(1.6 AS SIGNED)'
 *     $stored->read('`y`', new \ZtdQuery\Schema\ColumnDeclaration(\ZtdQuery\Schema\ColumnTypeFamily::INTEGER, 'YEAR')) // => 'CAST(CAST(`y` AS UNSIGNED) AS YEAR)'
 */
final class ColumnStorage
{
    /**
     * Binds the renderer of the cast to the column's type.
     */
    public function __construct(private readonly CastRenderer $castRenderer)
    {
    }

    /**
     * Returns the expression of the value an expression leaves in a column of the given type.
     */
    public function render(string $expression, ColumnDeclaration $type): string
    {
        $cast = $this->castRenderer->renderCast($expression, $type);

        return (new YearColumn())->matches($type) ? "LPAD(CAST($cast AS CHAR), 4, '0')" : $cast;
    }

    /**
     * Returns an expression that reads a value {@see render()} wrote as the column's type again.
     *
     * Cast to YEAR, the four digits `0000` would be the year 2000, so a YEAR value is read as the number they spell.
     */
    public function read(string $expression, ColumnDeclaration $type): string
    {
        return (new YearColumn())->matches($type) ? "CAST(CAST($expression AS UNSIGNED) AS YEAR)" : $expression;
    }
}
