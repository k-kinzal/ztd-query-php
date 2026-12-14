<?php

declare(strict_types=1);

namespace ZtdQuery\Platform\MySql\Sql\Value;

use SqlParser\Lexer\SourceException;
use SqlParser\MySql\MySqlParser;
use ZtdQuery\Platform\CastRenderer;
use ZtdQuery\Platform\MySql\Sql\Analysis\MySqlStatementAnalyzer;
use ZtdQuery\Platform\MySql\Sql\MySqlIdentifierQuoter;
use ZtdQuery\Schema\ColumnDeclaration;

/**
 * Renders the value a write leaves in a column, as the shadow holds it.
 *
 * The value is cast to the column's type. A YEAR value is then written as the four digits a YEAR column reads back
 * as, such as `2026` or `0000`, so that a value a write computes and a value read from the table are the same.
 *
 * A value a statement assigns is first stored, by MySQL itself, in a column of the column's own type
 * ({@see assign()}), so that it is converted exactly as MySQL converts a value it writes to the column, under the
 * session's `sql_mode`: rounded, cut or clipped as the column does, and refused with MySQL's own error where strict
 * mode refuses it.
 *
 * @example Render the value a write stores in a YEAR column
 *     $stored = new \ZtdQuery\Platform\MySql\Sql\Value\ColumnStorage(new \ZtdQuery\Platform\MySql\Sql\Value\MySqlCastRenderer());
 *     $stored->render('26', new \ZtdQuery\Schema\ColumnDeclaration(\ZtdQuery\Schema\ColumnTypeFamily::INTEGER, 'YEAR')) // => "LPAD(CAST(CAST(26 AS YEAR) AS CHAR), 4, '0')"
 *     $stored->render('1.6', new \ZtdQuery\Schema\ColumnDeclaration(\ZtdQuery\Schema\ColumnTypeFamily::INTEGER, 'INT')) // => 'CAST(1.6 AS SIGNED)'
 *     $stored->read('`y`', new \ZtdQuery\Schema\ColumnDeclaration(\ZtdQuery\Schema\ColumnTypeFamily::INTEGER, 'YEAR')) // => 'CAST(CAST(`y` AS UNSIGNED) AS YEAR)'
 * @example Store an assigned value as the column converts it
 *     $stored = new \ZtdQuery\Platform\MySql\Sql\Value\ColumnStorage(new \ZtdQuery\Platform\MySql\Sql\Value\MySqlCastRenderer());
 *     $stored->assign("'1.6'", 'n', new \ZtdQuery\Schema\ColumnDeclaration(\ZtdQuery\Schema\ColumnTypeFamily::INTEGER, 'TINYINT')) // => "CAST((WITH RECURSIVE `__ztd_store` (`__ztd_level`, `n`) AS (SELECT 0, `__ztd_type`.`__ztd_value` FROM JSON_TABLE('[0]', '$[*]' COLUMNS (`__ztd_value` TINYINT PATH '$.none')) AS `__ztd_type` UNION ALL SELECT 1, '1.6' FROM `__ztd_store` WHERE `__ztd_level` = 0) SELECT `n` FROM `__ztd_store` WHERE `__ztd_level` = 1) AS SIGNED)"
 *     $stored->assign('NULL', 'n', new \ZtdQuery\Schema\ColumnDeclaration(\ZtdQuery\Schema\ColumnTypeFamily::INTEGER, 'TINYINT')) // => 'CAST(NULL AS SIGNED)'
 */
final class ColumnStorage
{
    private const STORE = '__ztd_store';
    private const LEVEL = '__ztd_level';
    private const VALUE = '__ztd_value';

    /**
     * The tokens that are a literal or a parameter, never a name.
     */
    private const LITERALS = [
        'TEXT_STRING', 'NCHAR_STRING', 'UNDERSCORE_CHARSET', 'HEX_NUM', 'BIN_NUM', 'NUM', 'LONG_NUM', 'ULONGLONG_NUM',
        'DECIMAL_NUM', 'FLOAT_NUM', 'PARAM_MARKER', 'END_OF_INPUT', '$end',
    ];

    private MySqlParser $parser;

    /**
     * Binds the renderer of the cast to the column's type, and the parser that reads the names an assigned value
     * refers to, under the session's `sql_mode`.
     */
    public function __construct(private readonly CastRenderer $castRenderer, ?MySqlParser $parser = null)
    {
        $this->parser = $parser ?? (new MySqlStatementAnalyzer())->parser();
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
     * Returns the expression of the value a statement leaves in a column when it assigns it an expression.
     *
     * MySQL stores the value in a column of the column's own type ({@see StorageDeclaration}): the last column of a
     * recursive CTE has the type its first SELECT gives it, a `JSON_TABLE` column of that type, and the row the
     * recursive SELECT adds is stored in it. MySQL converts the value as it converts a value written to the column:
     * `'1.6'` stored in an INT is 2, `300` in a TINYINT is refused in strict mode and is 127 otherwise, a string
     * longer than a VARCHAR is refused or cut, and `'2019-02-30'` is not a DATE. A value strict mode refuses fails
     * the statement with MySQL's own error, which names the column.
     *
     * The CTE's column takes the column's name, so that the error names the column. When the expression itself
     * reads a name the same as the column's, that name would read the CTE's column instead, so the CTE's column is
     * named otherwise.
     *
     * The stored value is then rendered as {@see render()} renders a value. A type no column of a `JSON_TABLE`
     * converts as a table column does, and NULL, are only rendered.
     */
    public function assign(string $expression, string $column, ColumnDeclaration $type): string
    {
        $stored = (new StorageDeclaration())->of($type);
        if ($stored === null || strcasecmp(trim($expression, " \n\r\t\v\x00"), 'NULL') === 0) {
            return $this->render($expression, $type);
        }
        $quoter = new MySqlIdentifierQuoter();
        $name = $quoter->quote($this->reads($expression, $column) ? self::VALUE : $column);
        $store = $quoter->quote(self::STORE);
        $level = $quoter->quote(self::LEVEL);
        $value = $quoter->quote(self::VALUE);
        $typed = $quoter->quote('__ztd_type');
        $assigned = "(WITH RECURSIVE $store ($level, $name) AS ("
            . "SELECT 0, $typed.$value FROM JSON_TABLE('[0]', '\$[*]' COLUMNS ($value $stored PATH '\$.none')) AS $typed"
            . " UNION ALL SELECT 1, $expression FROM $store WHERE $level = 0"
            . ") SELECT $name FROM $store WHERE $level = 1)";
        if ((new YearColumn())->matches($type)) {
            return "LPAD(CAST($assigned AS CHAR), 4, '0')";
        }

        return $this->castRenderer->renderCast($assigned, $type);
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

    /**
     * Answers whether an expression may read a name, unqualified, that is the column's name.
     *
     * Every token that is not a literal or a parameter is taken for a name, so a keyword spelled as the column is
     * counted too. A name after a `.` is qualified, and reads the table it names.
     */
    public function reads(string $expression, string $column): bool
    {
        try {
            $tokens = $this->parser->tokenize($expression);
        } catch (SourceException) {
            return true;
        }
        $previous = null;
        foreach ($tokens as $token) {
            if (!in_array($token->name, self::LITERALS, true) && $previous !== '.') {
                $name = $this->unquoted($token->text);
                if (strcasecmp($name, $column) === 0) {
                    return true;
                }
            }
            $previous = $token->name;
        }

        return false;
    }

    /**
     * Returns a name as written without its quotes.
     */
    public function unquoted(string $text): string
    {
        $quote = $text[0] ?? '';
        if (($quote === '`' || $quote === '"') && strlen($text) >= 2 && str_ends_with($text, $quote)) {
            return str_replace($quote . $quote, $quote, substr($text, 1, -1));
        }

        return $text;
    }
}
