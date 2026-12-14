<?php

declare(strict_types=1);

namespace ZtdQuery\Platform\MySql\Shadow;

use ZtdQuery\Shadow\Row\GeneratedKeys;

/**
 * Where MySQL's AUTO_INCREMENT counter of a table stands after an insert.
 *
 * MySQL hands out keys from intervals it reserves for the statement, and a key it reserved but did not use is lost
 * (https://dev.mysql.com/doc/refman/8.4/en/innodb-auto-increment-handling.html). The first interval holds as many keys
 * as the statement lists rows, as `VALUES` does, or one key when it cannot tell, as for the rows of `INSERT ... SELECT`.
 * Every later interval holds twice as many keys as the one before, up to 65535, and is reserved when a row needs a key
 * past the end of the last one: once that one is used up, or a key a row gave itself has moved the counter past it.
 * The counter then stands past the last interval, and past every key a row holds.
 *
 * @example Lose the keys an INSERT ... SELECT reserved but did not use
 *     $counter = new \ZtdQuery\Platform\MySql\Shadow\MySqlAutoIncrementCounter();
 *     $counter->after(new \ZtdQuery\Shadow\Row\GeneratedKeys('t', 'id', 0, [3, 4], 4)) // => 6
 *     $counter->after(new \ZtdQuery\Shadow\Row\GeneratedKeys('t', 'id', 2, [8], 8)) // => 10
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
        foreach ($keys->generated as $key) {
            if ($end !== null && $key < $end) {
                continue;
            }
            $size = $reserved === 0 && $keys->listed > 0 ? $keys->listed : min(1 << min($reserved, 16), self::LARGEST_INTERVAL);
            $reserved++;
            $end = $key + $size;
        }
        $past = $keys->largest === null ? null : $keys->largest + 1;

        return $end === null || $past === null ? $end ?? $past : max($end, $past);
    }
}
