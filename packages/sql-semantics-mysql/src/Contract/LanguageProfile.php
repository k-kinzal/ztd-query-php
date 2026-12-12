<?php

declare(strict_types=1);

namespace SqlSemantics\Platform\MySql\Contract;

/**
 * Fixed language profile combining a MySQL grammar release, lexical settings and parameter style.
 *
 * @visibility public
 * @example Comparing two default language profiles
 *     (new \SqlSemantics\Platform\MySql\Contract\LanguageProfile(\SqlSemantics\Platform\MySql\Contract\GrammarRelease::MySql910))->compatibleWith(new \SqlSemantics\Platform\MySql\Contract\LanguageProfile(\SqlSemantics\Platform\MySql\Contract\GrammarRelease::MySql910)) // => true
 */
final class LanguageProfile
{
    /**
     * Constructs an immutable language profile for MySQL parsing and binding.
     *
     * @param GrammarRelease  $grammar    Shipped MySQL grammar release.
     * @param LexicalSettings $lexical    Active SQL_MODE lexical switches.
     * @param ParameterStyle  $parameters Parameter placeholder syntax.
     */
    public function __construct(
        public readonly GrammarRelease $grammar,
        public readonly LexicalSettings $lexical = new LexicalSettings(),
        public readonly ParameterStyle $parameters = ParameterStyle::Native,
    ) {
    }

    /**
     * Reports whether two profiles use the same grammar release, lexical switches and parameter style.
     */
    public function compatibleWith(self $other): bool
    {
        return $this->grammar === $other->grammar
            && $this->lexical->equals($other->lexical)
            && $this->parameters === $other->parameters;
    }
}
