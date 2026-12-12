<?php

declare(strict_types=1);

namespace SqlParser\MySql\Lexer;

use SqlParser\Lexer\Lexeme;
use SqlParser\Lexer\LexicalException;

/**
 * Reads MySQL's operators, punctuation and parameter markers.
 *
 * A run of comparison characters is read as MySQL reads it (see comparison()),
 * `&&` and `||` are the boolean operators, `:=` assigns, and `->` and `->>`
 * are the JSON operators of releases that have them. Every other punctuation
 * character is a token of its own. Under the named parameter syntax, `:name`
 * is a parameter marker as `?` is.
 *
 * @visibility root
 */
final class OperatorScanner
{
    /**
     * Characters that are tokens of their own.
     */
    public const SINGLE = '()[],;+-*/%^~{}:=<>!&|.';

    /**
     * Characters that start a comparison operator.
     */
    public const COMPARISON = '<>=!';

    /**
     * Reads the operator at the cursor, if one starts there.
     *
     * @param Scan $scan The tokenization in progress
     *
     * @return Lexeme The lexeme
     *
     * @throws LexicalException When the character starts no token at all
     */
    public function scan(Scan $scan): Lexeme
    {
        $cursor = $scan->cursor;
        $start = $cursor->offset();
        $character = $cursor->peek();
        if ($character === '?') {
            $cursor->take(1);
            if (Scan::isIdentifierByte($cursor->peek())) {
                throw LexicalException::unexpectedCharacter($cursor->source, $start);
            }

            return $scan->lexeme('PARAM_MARKER', $start);
        }
        if ($character !== '' && str_contains(self::COMPARISON, $character)) {
            return $this->comparison($scan);
        }
        foreach ([3, 2] as $length) {
            $candidate = substr($cursor->source, $start, $length);
            if (strlen($candidate) === $length && ($name = $this->multiCharacter($scan, $candidate)) !== null) {
                $cursor->take($length);

                return $scan->lexeme($name, $start);
            }
        }
        if ($character === '.') {
            return $this->separator($scan);
        }
        $named = $scan->parameters->namedLength($cursor->source, $start);
        if ($named > 0) {
            $cursor->take($named);

            return $scan->lexeme('PARAM_MARKER', $start);
        }
        if (!str_contains(self::SINGLE, $character) || $character === '') {
            throw LexicalException::unexpectedCharacter($cursor->source, $start);
        }
        $cursor->take(1);

        return $scan->lexeme($scan->keywords->lookup($character, false, $scan->mode) ?? $character, $start);
    }

    /**
     * Names the terminal a two- or three-character operator stands for.
     *
     * @param Scan $scan The tokenization in progress
     * @param string $candidate The characters at the cursor
     *
     * @return string|null Terminal name, or null when they are not one operator
     */
    public function multiCharacter(Scan $scan, string $candidate): ?string
    {
        if ($candidate === ':=') {
            return 'SET_VAR';
        }
        if ($candidate === '->' || $candidate === '->>') {
            return $scan->version->hasJsonOperators() ? ($candidate === '->' ? 'JSON_SEPARATOR_SYM' : 'JSON_UNQUOTED_SEPARATOR_SYM') : null;
        }
        if (preg_match('/^(?:&&|\|\|)$/', $candidate) !== 1) {
            return null;
        }

        return $scan->keywords->lookup($candidate, false, $scan->mode);
    }

    /**
     * Reads a run of comparison characters as MySQL's lexer does.
     *
     * In sql_lex.cc (MY_LEX_LONG_CMP_OP), `<` takes the character after it when that is one of
     * `<>=!`, and then one more when that is one of `=>!`; `=`, `>` and `!` (MY_LEX_CMP_OP) take
     * one more of `<>=!`. The run is an operator when the keyword table knows it. Otherwise
     * MySQL answers the run's first character alone and drops the rest: `!!1` reads as `!1`,
     * and `1>!2` is a syntax error because a bare `>` is no terminal.
     *
     * @param Scan $scan The tokenization in progress, positioned on a comparison character
     *
     * @return Lexeme The lexeme, spanning the whole run
     */
    public function comparison(Scan $scan): Lexeme
    {
        $cursor = $scan->cursor;
        $start = $cursor->offset();
        $character = $cursor->peek();
        $length = 1;
        if ($cursor->peek(1) !== '' && str_contains(self::COMPARISON, $cursor->peek(1))) {
            $length = 2;
            if ($character === '<' && $cursor->peek(2) !== '' && str_contains('=>!', $cursor->peek(2))) {
                $length = 3;
            }
        }
        $operator = $scan->keywords->lookup($cursor->take($length), false, $scan->mode);

        return $scan->lexeme($operator ?? $character, $start);
    }

    /**
     * Reads the `.` that separates the parts of a qualified name.
     *
     * The word after it is read as an identifier whatever it spells, when
     * one follows at once.
     *
     * @param Scan $scan The tokenization in progress, positioned on the dot
     *
     * @return Lexeme The lexeme
     */
    public function separator(Scan $scan): Lexeme
    {
        $cursor = $scan->cursor;
        $start = $cursor->offset();
        $cursor->take(1);
        $scan->next = Scan::isIdentifierByte($cursor->peek()) ? LexerState::IdentifierStart : LexerState::Start;

        return $scan->lexeme('.', $start);
    }
}
