<?php

declare(strict_types=1);

namespace Deriver\Deriver\Evaluator\Index;

use Deriver\Deriver\Evaluator\Builtin\Library;
use Deriver\Deriver\Evaluator\Call\Evaluators;
use Deriver\Deriver\Evaluator\EvaluatorConfig;
use Deriver\Deriver\Lowerer\Declaration\CallableIdentity;
use Deriver\Deriver\Lowerer\Declaration\Index;
use Deriver\Deriver\Lowerer\Graph\Instruction;
use Deriver\Deriver\Lowerer\Graph\Program;

/**
 * Resolves namespace fallbacks identically for discovery and dependency traversal.
 * @visibility root
 */
final class FunctionNames
{
    /**
     * The profile's declarations and rules are fixed for its lifetime.
     */
    public function __construct(private readonly Program $program, private readonly ?Evaluators $evaluators = null, private readonly ?EvaluatorConfig $configuration = null)
    {
    }

    /**
     * Keeps the lexical spelling until an available global fallback is known.
     */
    public function resolve(string $symbol, Instruction $call): string
    {
        $fallback = $call->attributes['fallback'] ?? '';
        if (!is_string($fallback) || $fallback === '' || $this->declared($symbol, $call)) {
            return $symbol;
        }
        $standard = ($this->evaluators->standardEvaluators ?? true) && (new Library())->evaluator($fallback) !== null;
        return $standard || $this->declared($fallback, $call) ? $fallback : $symbol;
    }

    /**
     * Checks source and model membership without lowering a referenced body.
     */
    public function declared(string $symbol, ?Instruction $call = null): bool
    {
        $key = (new CallableIdentity())->key($symbol);
        $source = $this->program instanceof Index ? isset($this->program->declarations[$key]) : $this->program->callable($symbol) !== null;
        if ($source || isset($this->evaluators->evaluators[$key])) {
            return true;
        }
        foreach ($this->configuration->byOperation['function'][$key] ?? [] as $rule) {
            if (($rule->path === null || $rule->path === $call?->source->path)
                && ($rule->start === null || $rule->start === $call?->source->start)
                && ($rule->end === null || $rule->end === $call?->source->end)) {
                return true;
            }
        }
        return false;
    }
}
