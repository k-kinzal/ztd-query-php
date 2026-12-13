<?php

declare(strict_types=1);

namespace Deriver\Deriver\Evaluator\Micro;

use Deriver\Deriver\Evaluator\Index\BodyIndex;
use Deriver\Deriver\Evaluator\Term;

/**
 * Composes configured and built-in micro evaluators through one contract.
 * @visibility parent
 */
final class Dispatch
{
    /**
     * Tries configured evaluators in priority order, then the built-in evaluator.
     * @template TResult of BodyIndex|Term|null
     * @param MicroEvaluator<TResult> $builtin Built-in implementation of the same contract
     * @return Term|TResult
     */
    public function evaluate(Request $request, MicroEvaluator $builtin): BodyIndex|Term|null
    {
        $context = $request->engine->context;
        $index = $context->configuration->byOperation;
        $bucket = $index === [] ? [] : ($index[$request->operation()] ?? []);
        foreach ($bucket === [] ? [] : ($bucket[$request->name()] ?? []) as $evaluator) {
            if ($context->stopReason !== null) {
                break;
            }
            $context->evaluatorAttempts++;
            $attempt = new Request($request->engine, $request->frame, $request->instruction, $request->depth, $request->function, $request->site, $request->receiver);
            $result = $evaluator->evaluate($attempt);
            if ($result !== null) {
                return $result;
            }
        }
        if ($context->stopReason === 'POLICY_STOP') {
            return $context->reference($request->frame, $request->name(), $request->source(), reason: $context->stopReason, kind: \Deriver\Deriver\Evaluator\TermKind::Deferred);
        }
        return $builtin->evaluate($request);
    }
}
