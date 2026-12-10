<?php

declare(strict_types=1);

namespace SqlSemantics\Platform\Sqlite\Contract;

/**
 * Fixes the exact SQLite language profile used to parse and bind statements.
 *
 * @visibility public
 * @example Comparing language profiles
 *     $profile = new \SqlSemantics\Platform\Sqlite\Contract\LanguageProfile(\SqlSemantics\Platform\Sqlite\Contract\GrammarRelease::Sqlite3472);
 *     $profile->compatibleWith($profile) // => true
 */
final class LanguageProfile
{
    /**
     * Creates a language profile for one grammar release and parameter style.
     */
    public function __construct(
        public readonly GrammarRelease $grammar,
        public readonly ParameterStyle $parameters = ParameterStyle::Native,
    ) {
    }

    /**
     * Reports whether another profile matches this release and parameter style.
     */
    public function compatibleWith(self $other): bool
    {
        return $this->parameters === $other->parameters;
    }
}
