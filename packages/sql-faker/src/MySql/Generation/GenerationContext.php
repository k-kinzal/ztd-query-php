<?php

declare(strict_types=1);

namespace SqlFaker\MySql\Generation;

use Closure;
use Faker\Generator;
use RuntimeException;
use SqlFaker\Generation\Lexeme\LexicalGrammar as LexicalContract;
use SqlFaker\Generation\Plan\GenerationPlan;
use SqlFaker\Generation\Token\TokenRewriter;
use SqlFaker\Grammar\Model\Grammar;
use SqlFaker\MySql\Generation\Rewrite\RewriteDefinitions;
use SqlFaker\MySql\Grammar\MySqlGrammar;

/**
 * Binds the MySql grammar and lexical declarations to the common SQL generation engine.
 *
 * @visibility root
 */
final class GenerationContext
{
    /**
     * Common grammar prepared for generation.
     */
    public readonly Grammar $grammar;

    /**
     * Lexical realization for this release.
     */
    public readonly LexicalContract $lexicalGrammar;

    /**
     * Declared structural transformations for this dialect.
     */
    public readonly TokenRewriter $rewriter;

    /**
     * Begins a plan whose start rule another release names at the rule this release writes it with.
     *
     * @var (Closure(GenerationPlan<bool>): GenerationPlan<bool>)|null
     */
    public readonly ?Closure $startSymbol;

    /**
     * Prepares dialect inputs for the common generator.
     *
     * @param Grammar $grammar Common AST for this release
     * @param Generator $faker Source of random lexical choices
     * @param string|null $version Exact release or null for the declared default
     * @throws RuntimeException When the requested release is unavailable
     */
    public function __construct(Grammar $grammar, Generator $faker, ?string $version = null)
    {
        $version = MySqlGrammar::resolveVersion($version);
        $lexical = new LexicalGrammar($faker, $version);
        $this->grammar = $grammar;
        $this->rewriter = (new RewriteDefinitions())->create($version);
        $this->startSymbol = (new StartRuleResolver($grammar))->planFor(...);
        $this->lexicalGrammar = $lexical;
    }
}
