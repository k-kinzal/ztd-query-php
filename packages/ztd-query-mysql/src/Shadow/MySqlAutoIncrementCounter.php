<?php

declare(strict_types=1);

namespace ZtdQuery\Platform\MySql\Shadow;

use ZtdQuery\Shadow\Row\GeneratedKeys;

/**
 * Where MySQL's AUTO_INCREMENT counter of a table stands after an insert.
 *
 * MySQL hands out keys from intervals it reserves for the statement, and a key it reserved but did not use is lost
 * (https://dev.mysql.com/doc/refman/8.4/en/innodb-auto-increment-handling.html). A row reserves an interval when it
 * needs a key past the end of the last one: once that one is used up, or a key a row gave itself has moved the counter
 * past it. Every row the statement writes counts one key off the last interval, whether it took a key from it or not,
 * and a new interval holds as many keys as are left of that count. When none are left, the first interval holds as
 * many keys as the statement lists rows, as `VALUES` does, or one key when it cannot tell, as for the rows of
 * `INSERT ... SELECT`, and every later one twice as many as the time before, up to 65535. The counter then stands
 * past the last interval, and past every key a row holds.
 *
 * @example Lose the keys an insert reserved but did not use
 *     $counter = new \ZtdQuery\Platform\MySql\Shadow\MySqlAutoIncrementCounter();
 *     $counter->after(new \ZtdQuery\Shadow\Row\GeneratedKeys('t', 'id', 0, [[3, true], [4, true]])) // => 6
 *     $counter->after(new \ZtdQuery\Shadow\Row\GeneratedKeys('t', 'id', 2, [[7, false], [8, true]])) // => 10
 */
final class MySqlAutoIncrementCounter
{
    private const LARGEST_INTERVAL = 65535;

    /**
     * Answers the key the counter hands out next after the statement, or null when no row of it holds a key.
     */
    public function after(GeneratedKeys $keys): ?int
    {
        $end = null;
        $reserved = 0;
        $remaining = 0;
        foreach ($keys->keys as [$key, $generated]) {
            if ($generated && ($end === null || $key >= $end)) {
                $remaining = $remaining > 0 ? $remaining : $this->interval($reserved, $keys->listed);
                $reserved++;
                $end = $key + $remaining;
            }
            $remaining = max($remaining - 1, 0);
        }
        $largest = $keys->largest();
        $past = $largest === null ? null : $largest + 1;

        return $end === null || $past === null ? $end ?? $past : max($end, $past);
    }

    /**
     * Answers how many keys MySQL asks for when it reserves an interval, after it has reserved some for the statement.
     */
    public function interval(int $reserved, int $listed): int
    {
        return $reserved === 0 && $listed > 0 ? $listed : min(1 << min($reserved, 16), self::LARGEST_INTERVAL);
    }
}
