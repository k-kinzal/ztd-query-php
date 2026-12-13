<?php

declare(strict_types=1);

namespace SqlCatalog\Core\Analysis;

use Deriver\Deriver\Evaluator\Request\Budget;

/**
 * How much work the analysis of one database call may cost.
 *
 * When a limit is reached, the statements found so far are kept and marked as
 * possibly incomplete.
 *
 * @visibility public
 *
 * @example The deriver budget of the defaults
 *     (new \SqlCatalog\Core\Analysis\EvaluationBudget())->budget()->maxCandidates // => 32
 */
final class EvaluationBudget
{
    /**
     * @param int $maxSteps The instructions the deriver may follow for one call
     * @param int $maxDepth How far a value may be followed back to where it comes from
     * @param int $maxLoopPasses How many times a loop is followed precisely before it is summarized
     * @param int $maxCandidates How many distinct values the deriver may return for one call
     * @param int $maxAlternatives How many combinations of branches are kept apart before their values are merged
     */
    public function __construct(
        public readonly int $maxSteps = 100000,
        public readonly int $maxDepth = 64,
        public readonly int $maxLoopPasses = 16,
        public readonly int $maxCandidates = 32,
        public readonly int $maxAlternatives = 64,
    ) {
    }

    /**
     * The deriver budget of one call.
     */
    public function budget(): Budget
    {
        return new Budget(transfers: max(1, $this->maxSteps), iterations: max(1, $this->maxLoopPasses), maxDepth: max(0, $this->maxDepth), maxCandidates: max(1, $this->maxCandidates));
    }
}
