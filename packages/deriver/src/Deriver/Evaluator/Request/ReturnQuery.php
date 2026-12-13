<?php

declare(strict_types=1);

namespace Deriver\Deriver\Evaluator\Request;

use Deriver\Deriver\Evaluator\Projection;
use Deriver\Exception\InvalidInputException;
use Override;

/**
 * Requests return derivation without executing the application.
 *
 * @visibility public
 * @example Using query defaults
 *     (new \Deriver\Deriver\Evaluator\Request\ReturnQuery('run'))->symbol // => 'run'
 */
final class ReturnQuery implements Query
{
    /**
     * @param string $symbol Fully qualified callable identity
     * @param QueryScope|null $scope Scope for discovering or supplying inputs
     * @param Budget $budget Logical work limits
     * @param Projection $projection Optional path in the returned value
     * @throws InvalidInputException If a state slot is requested without an observation point
     */
    public function __construct(
        public readonly string $symbol,
        private readonly ?QueryScope $scope = null,
        private readonly Budget $budget = new Budget(),
        public readonly Projection $projection = new Projection(),
    ) {
        if ($projection->slot !== null) {
            throw new InvalidInputException('Select receiver slots at a call occurrence with ValueQuery or StateQuery.');
        }
    }

    /**
     * Returns the requested input scope.
     * @return QueryScope Input scope
     */
    #[Override]
    public function scope(): QueryScope
    {
        return $this->scope ?? QueryScope::symbolic();
    }

    /**
     * Returns the requested work limits.
     * @return Budget Logical budget
     */
    #[Override]
    public function budget(): Budget
    {
        return $this->budget;
    }
}
