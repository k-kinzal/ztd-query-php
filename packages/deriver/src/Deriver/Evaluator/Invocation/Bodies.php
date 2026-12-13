<?php

declare(strict_types=1);

namespace Deriver\Deriver\Evaluator\Invocation;

use Deriver\Deriver\Evaluator\CallEvaluation;
use Deriver\Deriver\Evaluator\Evaluator;
use Deriver\Deriver\Evaluator\Scalar\Identity;
use Deriver\Deriver\Evaluator\Scope\Frame;
use Deriver\Deriver\Evaluator\Term;
use Deriver\Deriver\Lowerer\Declaration\CallableIdentity;
use Deriver\Deriver\Lowerer\Graph\Instruction;

/**
 * The only candidate entry to source or evaluator implementations.
 * @visibility parent
 */
final class Bodies
{
    /**
     * Uses the current dependency context.
     */
    public function __construct(private readonly Evaluator $engine)
    {
    }

    /**
     * Selects once per call and bindings, before inspecting effects.
     */
    public function select(Frame $caller, Instruction $call, string $target, int $depth, ?Term $receiver = null): Body
    {
        $context = $this->engine->context;
        $key = $caller->identity . ':' . $call->id . ':' . $target;
        if ($receiver !== null && (isset($context->configuration->byOperation['function']) || $context->evaluators->evaluators !== [])) {
            $micro = isset($context->configuration->byOperation['function'][strtolower(ltrim($target, '\\'))]);
            if ($micro || isset($context->evaluators->evaluators[(new CallableIdentity())->key($target)])) {
                $key .= ':' . ($context->receiverKeys ??= new Identity())->key($receiver);
            }
        }
        if (isset($context->implementations[$key])) {
            return $context->implementations[$key];
        }
        $request = new \Deriver\Deriver\Evaluator\Micro\Request($this->engine, $caller, $call, $depth, $target, receiver: $receiver);
        $builtin = new CallEvaluation($this->engine);
        $evaluator = (new \Deriver\Deriver\Evaluator\Micro\Dispatch())->evaluate($request, $builtin);
        return $context->implementations[$key] = new Body($evaluator ?? $context->index->graph($target), $evaluator !== null);
    }
}
