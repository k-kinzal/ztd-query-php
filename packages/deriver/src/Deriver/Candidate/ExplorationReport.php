<?php

declare(strict_types=1);

namespace Deriver\Deriver\Candidate;

use Deriver\Deriver\Evaluator\Request\Budget;
use Deriver\Deriver\Evaluator\Request\QueryScope;
use Deriver\Deriver\Evaluator\Search\Boundary;
use Deriver\Deriver\Evaluator\Search\Coverage;

/**
 * Describes the whole observation, even if a filtered view contains no candidates.
 * A finite witness set can be sufficient while other origins remain unexamined.
 * @visibility public
 * @example Inspecting retained boundaries
 *     (new \Deriver\Deriver\Candidate\ExplorationReport(reasons: ['DEPTH_LIMIT']))->reasons // => ['DEPTH_LIMIT']
 */
final class ExplorationReport
{
    /**
     * @param list<string> $reasons Distinct retained dependency, enumeration and stopping reasons
     * @param list<Boundary> $boundaries Consumer decisions that ended a dependency or group
     * @param list<\Deriver\Deriver\Evaluator\Call\Provider\Resolution> $resolutions Scoped dispatch provider decisions
     */
    public function __construct(
        public readonly Coverage $coverage = Coverage::Witnesses,
        public readonly ?QueryScope $scope = null,
        public readonly ?Budget $budget = null,
        public readonly string $policy = '',
        public readonly string $version = '',
        public readonly ?string $interruption = null,
        public readonly array $reasons = [],
        public readonly array $boundaries = [],
        public readonly int $witnessCompletions = 0,
        public readonly array $resolutions = [],
    ) {
    }
}
