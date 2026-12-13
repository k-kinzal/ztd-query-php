<?php

declare(strict_types=1);

namespace Tests\Fake;

use Closure;
use ZtdQuery\Connection\Exception\DatabaseException;

/**
 * Runs something the database may refuse, so that a test can look at what it left behind as well as at the refusal.
 */
final class Attempt
{
    /**
     * Runs the work and answers how it was refused.
     *
     * @param Closure(): mixed $work Work to run
     *
     * @return DatabaseException|null The refusal, or null when it finished
     */
    public static function of(Closure $work): ?DatabaseException
    {
        try {
            $work();
        } catch (DatabaseException $refusal) {
            return $refusal;
        }

        return null;
    }
}
