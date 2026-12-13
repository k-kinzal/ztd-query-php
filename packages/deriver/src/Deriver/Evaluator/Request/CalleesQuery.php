<?php

declare(strict_types=1);

namespace Deriver\Deriver\Evaluator\Request;

use Deriver\Deriver\Evaluator\Request\Observation\Observation;
use Deriver\Deriver\Lowerer\Graph\PointRef;
use Override;

/**
 * Observes possible call targets without opening their return bodies.
 * @visibility public
 * @example Reading a written function edge
 *     $input = new \Deriver\Deriver\Sources\Sources([new \Deriver\Deriver\Sources\Source('f.php', '<?php function f(){ g(); }')]);
 *     $analysis = \Deriver\Deriver::prepare($input);
 *     $query = new \Deriver\Deriver\Evaluator\Request\CalleesQuery($analysis->calls('g')[0]);
 *     $analysis->derive($query)[0]->result // => 'g'
 */
final class CalleesQuery implements Query
{
    /**
     * Captured invocation used for validation and identity.
     */
    public readonly PointRef $point;

    /**
     * Requests target names at one call occurrence.
     */
    public function __construct(Observation $call, private readonly ?QueryScope $scope = null, private readonly Budget $budget = new Budget())
    {
        $this->point = $call->beforeInvocation();
    }

    /**
     * Returns the selected invocation scope.
     */
    #[Override]
    public function scope(): QueryScope
    {
        return $this->scope ?? QueryScope::symbolic();
    }

    /**
     * Returns the dependency limits for resolving targets.
     */
    #[Override]
    public function budget(): Budget
    {
        return $this->budget;
    }
}
