<?php

declare(strict_types=1);

namespace Deriver\Deriver\Evaluator\Call\Plan;

use Deriver\Deriver\Evaluator\Call\CallDecision;
use Deriver\Deriver\Evaluator\Call\CallDescription;
use Deriver\Deriver\Evaluator\Call\CallDescriptor;
use Deriver\Deriver\Evaluator\Call\CallEvaluator;
use Override;

/**
 * Installs a single declarative plan for a versioned function or method.
 * @visibility public
 * @example Registering a forwarding call
 *     $id = new \Deriver\Deriver\Evaluator\Call\CallDescriptor('app.identity', '1', 'identity', new \Deriver\Deriver\Evaluator\Declaration\Signature([new \Deriver\Deriver\Evaluator\Declaration\Parameter('value')]));
 *     $action = \Deriver\Deriver\Evaluator\Call\Plan\Action::returns(\Deriver\Deriver\Evaluator\Call\Plan\Expression::parameter('value'));
 *     $model = new \Deriver\Deriver\Evaluator\Call\Plan\PlannedCall($id, new \Deriver\Deriver\Evaluator\Call\Plan\SemanticPlan([$action]));
 *     $model->descriptor()->symbol // => 'identity'
 */
final class PlannedCall implements CallEvaluator
{
    /**
     * Binds immutable instructions to their signature.
     */
    public function __construct(private readonly CallDescriptor $descriptor, public readonly SemanticPlan $plan)
    {
    }

    /**
     * Returns the symbol, identity and precedence of this model.
     */
    #[Override]
    public function descriptor(): CallDescriptor
    {
        return $this->descriptor;
    }

    /**
     * Defers all argument reads and writes to the core plan evaluator.
     */
    #[Override]
    public function evaluate(CallDescription $call): CallDecision
    {
        return CallDecision::handled($this->plan);
    }
}
