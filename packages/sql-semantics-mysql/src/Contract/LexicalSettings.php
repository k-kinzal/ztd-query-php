<?php

declare(strict_types=1);

namespace SqlSemantics\Platform\MySql\Contract;

use InvalidArgumentException;

/**
 * Explicit lexical switches implemented by the shipped MySQL parser.
 *
 * @visibility public
 * @example Retaining the mode that changes double-quote interpretation
 *     (new \SqlSemantics\Platform\MySql\Contract\LexicalSettings('ANSI_QUOTES'))->ansiQuotes // => true
 */
final class LexicalSettings
{
    /**
     * Whether double quotes delimit identifiers (`ANSI_QUOTES`).
     */
    public readonly bool $ansiQuotes;

    /**
     * Whether `||` concatenates strings (`PIPES_AS_CONCAT`).
     */
    public readonly bool $pipesAsConcat;

    /**
     * Whether `NOT` binds tighter than comparisons (`HIGH_NOT_PRECEDENCE`).
     */
    public readonly bool $highNotPrecedence;

    /**
     * Whether backslash is treated literally inside string literals (`NO_BACKSLASH_ESCAPES`).
     */
    public readonly bool $noBackslashEscapes;

    /**
     * Whether whitespace is permitted between function names and `(` (`IGNORE_SPACE`).
     */
    public readonly bool $ignoreSpace;

    /**
     * Accepts explicit canonical lexer flags; unknown flags are configuration errors.
     *
     * @throws InvalidArgumentException When an unknown lexical flag is supplied
     */
    public function __construct(string $settings = '')
    {
        $flags = $settings === '' ? [] : explode(',', $settings);
        $known = ['ANSI_QUOTES', 'PIPES_AS_CONCAT', 'HIGH_NOT_PRECEDENCE', 'NO_BACKSLASH_ESCAPES', 'IGNORE_SPACE'];
        if (array_diff($flags, $known) !== []) {
            throw new InvalidArgumentException('The profile contains an unknown lexical setting.');
        }
        $this->ansiQuotes = in_array('ANSI_QUOTES', $flags, true);
        $this->pipesAsConcat = in_array('PIPES_AS_CONCAT', $flags, true);
        $this->highNotPrecedence = in_array('HIGH_NOT_PRECEDENCE', $flags, true);
        $this->noBackslashEscapes = in_array('NO_BACKSLASH_ESCAPES', $flags, true);
        $this->ignoreSpace = in_array('IGNORE_SPACE', $flags, true);
    }

    /**
     * Compares closed immutable flags independently of input order.
     */
    public function equals(self $other): bool
    {
        return $this->ansiQuotes === $other->ansiQuotes
            && $this->pipesAsConcat === $other->pipesAsConcat
            && $this->highNotPrecedence === $other->highNotPrecedence
            && $this->noBackslashEscapes === $other->noBackslashEscapes
            && $this->ignoreSpace === $other->ignoreSpace;
    }

    /**
     * Answers the canonical comma-separated string of enabled lexical switches.
     */
    public function toString(): string
    {
        $names = [];
        foreach ([
            'ANSI_QUOTES' => $this->ansiQuotes,
            'PIPES_AS_CONCAT' => $this->pipesAsConcat,
            'HIGH_NOT_PRECEDENCE' => $this->highNotPrecedence,
            'NO_BACKSLASH_ESCAPES' => $this->noBackslashEscapes,
            'IGNORE_SPACE' => $this->ignoreSpace,
        ] as $name => $enabled) {
            if ($enabled) {
                $names[] = $name;
            }
        }

        return implode(',', $names);
    }
}
