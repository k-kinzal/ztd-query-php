<?php

declare(strict_types=1);

namespace SqlFaker\Generation\Choice;

use Closure;
use Faker\Generator;
use SqlFaker\Generation\Derivation\TokenGenerator;
use SqlFaker\Generation\Exception\GenerationException;
use SqlFaker\Generation\Exception\LexicalException;
use SqlFaker\Generation\Lexeme\Lexeme;
use SqlFaker\Generation\Lexeme\LexicalGrammar;
use SqlFaker\Generation\Plan\GenerationPlan;
use SqlFaker\Generation\Plan\ProductionPattern;
use SqlFaker\Generation\Token\TokenRewriter;
use SqlFaker\Grammar\Model\Grammar;
use SqlFaker\Grammar\Model\Production;

/**
 * Compiles choices through the production generation pipeline into immutable instructions.
 */
final class PlanBuilder
{
    private readonly TokenGenerator $tokens;

    /**
     * @param (Closure(GenerationPlan<bool>): GenerationPlan<bool>)|null $startSymbol Begins a plan whose start rule another release names at this release's rule
     */
    public function __construct(
        private readonly Grammar $grammar,
        private readonly LexicalGrammar $lexical,
        private readonly ?TokenRewriter $rewriter = null,
        private readonly ?Closure $startSymbol = null,
    ) {
        $this->tokens = new TokenGenerator($grammar, new Generator(), $lexical->isNonOutput(...));
    }

    /**
     * Includes descendant and repeated-occurrence constraints before drawing an expansion budget.
     * @param GenerationPlan<bool> $plan
     */
    public function minimumExpansions(GenerationPlan $plan): int
    {
        $rooted = $this->rooted($plan);

        return $this->tokens->minimumExpansions($this->root($rooted), $rooted);
    }

    /**
     * Uses the grammar entry point unless the caller explicitly requests a rule.
     * @param GenerationPlan<bool> $plan
     */
    public function root(GenerationPlan $plan): string
    {
        return $this->rooted($plan)->startRule() ?? $this->grammar->startSymbol;
    }

    /**
     * Begins a plan whose start rule another release names at the rule this release writes it with.
     * @param GenerationPlan<bool> $plan Plan as the caller wrote it
     * @return GenerationPlan<bool> Plan beginning at a rule this grammar declares
     */
    public function rooted(GenerationPlan $plan): GenerationPlan
    {
        return $plan->startRule() !== null && $this->startSymbol !== null ? ($this->startSymbol)($plan) : $plan;
    }

    /**
     * Freezes original production ordinals and every rewritten terminal's complete candidate.
     * @template T of bool
     * @param GenerationPlan<T> $constraints
     * @param Closure(int, non-empty-list<Production>): ?int $productionChoice
     * @param Closure(int): ?int $lexicalChoice
     * @return GenerationPlan<T>
     * @throws GenerationException When the grammar cannot complete the plan within the budget
     * @throws LexicalException When a terminal has no compatible realization
     */
    public function build(GenerationPlan $constraints, int $budget, Closure $productionChoice, Closure $lexicalChoice): GenerationPlan
    {
        $rooted = $this->rooted($constraints);
        $sequence = $this->tokens->generate($this->root($rooted), $rooted->withExpansionBudget($budget)->withStepBudget(), $productionChoice);
        $patterns = [];
        foreach ($sequence->productions as $production) {
            $patterns[$production->rule][] = ProductionPattern::at($production->ordinal);
        }
        $sequence = $this->rewriter?->rewrite($sequence) ?? $sequence;
        $lexicalPlan = $this->tokens->lastScope?->lexicalPlan($sequence, $rooted, static fn (int $count): int => $lexicalChoice($count) ?? 0) ?? $rooted;
        $output = $this->lexical->resolveSequence($sequence, $lexicalPlan, static fn (int $count): int => $lexicalChoice($count) ?? 0, $lexicalChoice);
        $lexemes = [];
        $keys = [];
        foreach ($sequence->terminals as $index => $terminal) {
            $candidate = $output->candidates[$index];
            $lexemes[$terminal->name][] = implode(' ', array_map(static fn (Lexeme $lexeme): string => $lexeme->text, $candidate->lexemes));
            $keys[$terminal->name][] = $candidate->key();
        }
        return new GenerationPlan(
            $constraints->startRule(),
            $patterns,
            [],
            $lexemes,
            null,
            [],
            $constraints->requiresNonEmpty(),
            $constraints->maxDepth(),
            true,
            $budget,
            $keys
        );
    }
}
