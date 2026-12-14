<?php

declare(strict_types=1);

namespace Tests\Fake;

/**
 * Compares rows that hold values read from the clock, which two connections read at different moments.
 */
final class ClockReading
{
    /**
     * Replaces each CURRENT_TIMESTAMP value of rows encoded as JSON with its form, and sorts the rows again.
     *
     * A value of another form stays as it is, so a value that is not a timestamp still fails a comparison.
     *
     * @param list<string> $rows
     * @return list<string>
     */
    public static function withoutClock(array $rows): array
    {
        $rows = array_map(
            static fn (string $row): string => (string) preg_replace('/"\\d{4}-\\d{2}-\\d{2} \\d{2}:\\d{2}:\\d{2}"/', '"YYYY-MM-DD HH:MM:SS"', $row),
            $rows,
        );
        sort($rows);

        return $rows;
    }
}
