<?php

declare(strict_types=1);

namespace ZtdQuery\Platform\MySql\Sql\Analysis;

use SqlParser\Lexer\Token;

/**
 * Decodes what a single MySQL token stands for, read from the token the grammar produced.
 *
 * SQL Semantics decodes the names it binds, but not the strings and names of the clauses it does not bind, such
 * as the options of LOAD DATA or the name of a savepoint. Those are read here from one lexed token, never from
 * statement text.
 *
 * @visibility ZtdQuery\Platform\MySql
 */
final class TokenDecoder
{
    private const ESCAPES = ['0' => "\0", "'" => "'", '"' => '"', 'b' => "\x08", 'n' => "\n", 'r' => "\r", 't' => "\t", 'Z' => "\x1A", '\\' => '\\', '%' => '\\%', '_' => '\\_'];

    /**
     * Decodes strings with or without backslash escapes, as the session's NO_BACKSLASH_ESCAPES mode says.
     */
    public function __construct(private bool $backslashEscapes = true)
    {
    }

    /**
     * Reads the name an identifier token stands for: quoting removed and doubled quotes unescaped.
     */
    public function name(Token $token): string
    {
        $text = $token->text;
        $length = strlen($text);
        if ($length >= 2 && ($text[0] === '`' || $text[0] === '"') && $text[$length - 1] === $text[0]) {
            return str_replace($text[0] . $text[0], $text[0], substr($text, 1, -1));
        }
        return $text;
    }

    /**
     * Reads the value of a string token: quotes removed, doubled quotes and escapes decoded.
     *
     * An `N'...'` national string reads as its text.
     */
    public function string(Token $token): string
    {
        $text = $token->name === 'NCHAR_STRING' ? substr($token->text, 1) : $token->text;
        $quote = $text[0] ?? '';
        $body = substr($text, 1, -1);
        if (!$this->backslashEscapes) {
            return str_replace($quote . $quote, $quote, $body);
        }
        $value = '';
        $length = strlen($body);
        for ($index = 0; $index < $length; $index++) {
            $character = $body[$index];
            if ($character === '\\' && $index + 1 < $length) {
                $next = $body[++$index];
                $value .= self::ESCAPES[$next] ?? $next;
                continue;
            }
            if ($character === $quote && ($body[$index + 1] ?? '') === $quote) {
                $index++;
            }
            $value .= $character;
        }
        return $value;
    }

    /**
     * Reads the value of a literal token: a string, an integer, a decimal, a boolean, or null for NULL.
     *
     * Returns the token text unchanged for any other token.
     */
    public function literal(Token $token): string|int|float|bool|null
    {
        return match ($token->name) {
            'TEXT_STRING', 'NCHAR_STRING' => $this->string($token),
            'NUM', 'LONG_NUM', 'ULONGLONG_NUM' => self::integer($token->text),
            'DECIMAL_NUM', 'FLOAT_NUM' => (float) $token->text,
            'NULL_SYM' => null,
            'TRUE_SYM' => true,
            'FALSE_SYM' => false,
            default => $token->text,
        };
    }

    /**
     * Reads a decimal integer literal, as a float when it does not fit an integer.
     */
    public static function integer(string $text): int|float
    {
        $value = filter_var($text, FILTER_VALIDATE_INT);
        return $value === false ? (float) $text : $value;
    }
}
