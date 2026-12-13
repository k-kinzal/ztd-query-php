<?php

declare(strict_types=1);

namespace ZtdQuery\Adapter\Pdo\Session;

/**
 * Lays out the line of a statement PostgreSQL points at, as libpq does under a PostgreSQL error.
 *
 * libpq follows the message of an error that points into the statement with the line it points into and a
 * caret under the character (reportErrorPosition() in fe-protocol3.c): `LINE 1: SELEC 1` and `        ^`.
 * A line wider than 60 columns is cut down around the character, with `...` where it was cut. Each character
 * is taken as one column wide and a tab as a space, as libpq takes them in a single-width encoding.
 *
 * @visibility ZtdQuery\Adapter\Pdo
 */
final class PostgreSqlErrorCursor
{
    private const DISPLAY_SIZE = 60;

    private const MIN_RIGHT_CUT = 10;

    /**
     * Lays out the line holding a character of a statement and the caret under it.
     *
     * @param string $statement The statement, as it was sent
     * @param int $position The 1-based character PostgreSQL points at
     *
     * @return string The two lines, each ended by a newline, or an empty string when the character is not in the statement
     */
    public function render(string $statement, int $position): string
    {
        $location = $position - 1;
        $characters = preg_split('//u', $statement, -1, PREG_SPLIT_NO_EMPTY);
        if ($location < 0 || $characters === false) {
            return '';
        }
        [$line, $begin, $end, $count] = $this->lineAround($characters, $location);
        if ($location > $count) {
            return '';
        }
        [$begin, $end, $cutBefore, $cutAfter] = $this->cut($begin, $end, $location);
        $prefix = sprintf('LINE %d: ', $line) . ($cutBefore ? '...' : '');
        $text = str_replace("\t", ' ', implode('', array_slice($characters, $begin, $end - $begin)));

        return $prefix . $text . ($cutAfter ? '...' : '') . "\n"
            . str_repeat(' ', strlen($prefix) + $location - $begin) . "^\n";
    }

    /**
     * Finds the line holding a character: its number, where it begins and ends, and how far the scan went.
     *
     * Each `\r` or `\n` ends a line, except a `\n` right after a `\r`.
     *
     * @param list<string> $characters The statement, one character each
     *
     * @return array{int, int, int, int} The line number, its first character, the character after its last, and
     *     the number of characters scanned
     */
    public function lineAround(array $characters, int $location): array
    {
        $line = 1;
        $begin = 0;
        $count = count($characters);
        foreach ($characters as $index => $character) {
            if ($character !== "\r" && $character !== "\n") {
                continue;
            }
            if ($index >= $location) {
                return [$line, $begin, $index, $index];
            }
            if ($character === "\r" || $index === 0 || $characters[$index - 1] !== "\r") {
                $line++;
            }
            $begin = $index + 1;
        }

        return [$line, $begin, $count, $count];
    }

    /**
     * Cuts a line wider than libpq shows down around the character it points at.
     *
     * @return array{int, int, bool, bool} The first character kept, the character after the last kept, and
     *     whether the line was cut before and after
     */
    public function cut(int $begin, int $end, int $location): array
    {
        $cutBefore = false;
        $cutAfter = false;
        if ($end - $begin <= self::DISPLAY_SIZE) {
            return [$begin, $end, $cutBefore, $cutAfter];
        }
        if ($begin + self::DISPLAY_SIZE >= $location + self::MIN_RIGHT_CUT) {
            return [$begin, $begin + self::DISPLAY_SIZE, false, true];
        }
        while ($location + self::MIN_RIGHT_CUT < $end) {
            $end--;
            $cutAfter = true;
        }
        while ($end - $begin > self::DISPLAY_SIZE) {
            $begin++;
            $cutBefore = true;
        }

        return [$begin, $end, $cutBefore, $cutAfter];
    }
}
