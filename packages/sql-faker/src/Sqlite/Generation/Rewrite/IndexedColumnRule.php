<?php

declare(strict_types=1);

namespace SqlFaker\Sqlite\Generation\Rewrite;

use Override;
use SqlFaker\Generation\Token\RewriteRule;
use SqlFaker\Generation\Token\TerminalSequence;

/**
 * An indexed column cannot carry NULLS FIRST or NULLS LAST.
 *
 * `sortlist` serves both ORDER BY and the indexed columns of CREATE INDEX, PRIMARY KEY, UNIQUE and an
 * upsert conflict target. build.c/sqlite3HasExplicitNulls refuses an explicit NULLS in an index with
 * "unsupported use of NULLS FIRST" or "unsupported use of NULLS LAST".
 * @see https://github.com/sqlite/sqlite/blob/version-3.47.2/src/build.c
 * @see https://github.com/sqlite/sqlite/blob/version-3.47.2/src/parse.y
 */
final class IndexedColumnRule implements RewriteRule
{
    /**
     * The rules whose `sortlist` lists indexed columns.
     */
    public const INDEX_OWNERS = ['cmd', 'tcons', 'upsert'];

    /**
     * Drops the NULLS clause of each indexed column, keeping those of ORDER BY.
     */
    #[Override]
    public function rewrite(TerminalSequence $sequence): TerminalSequence
    {
        foreach ($sequence->occurrences('nulls') as $id) {
            $range = $sequence->range($id);
            if ($range !== null && $this->isIndexed($sequence->terminals[$range[0]]->rules)) {
                $sequence = $sequence->replace($range[0], $range[1] - $range[0], [], 'build.c:sqlite3HasExplicitNulls');
            }
        }

        return $sequence;
    }

    /**
     * Reports whether the `sortlist` that encloses a NULLS clause belongs to an index.
     *
     * @param list<string> $rules Grammar rules, outermost first
     */
    public function isIndexed(array $rules): bool
    {
        for ($index = count($rules) - 1; $index >= 0; --$index) {
            if (!in_array($rules[$index], ['nulls', 'sortlist'], true)) {
                return in_array($rules[$index], self::INDEX_OWNERS, true);
            }
        }

        return false;
    }
}
