<?php

declare(strict_types=1);

namespace SqlSemantics\Platform\PostgreSql\Contract;

/**
 * Fixes the exact PostgreSQL language profile used to parse and bind statements.
 *
 * @visibility public
 * @example Comparing language profiles
 *     $profile = new \SqlSemantics\Platform\PostgreSql\Contract\LanguageProfile(\SqlSemantics\Platform\PostgreSql\Contract\GrammarRelease::PostgreSql172);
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
     * Reports whether another profile matches this parameter style.
     */
    public function compatibleWith(self $other): bool
    {
        return $this->parameters === $other->parameters;
    }
}
