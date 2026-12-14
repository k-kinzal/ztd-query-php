<?php

declare(strict_types=1);

namespace ZtdQuery\Rewrite;

use ZtdQuery\Shadow\Row\GeneratedKeys;

/**
 * Commits rewrite-time reservations only after simulated execution succeeds.
 */
interface RewriteStateCommitter
{
    /**
     * Commits the state the rewrite reserved, with the keys the rows of the statement turned out to hold.
     *
     * @param GeneratedKeys $generated The keys of the generated key column the statement's rows hold, read off the rows it produced
     */
    public function commitRewriteState(GeneratedKeys $generated = new GeneratedKeys()): void;
}
