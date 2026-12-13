<?php

declare(strict_types=1);

namespace Deriver\Deriver\Evaluator\Expression;

use Deriver\Deriver\Evaluator\Evaluator;
use Deriver\Deriver\Evaluator\Term;
use Deriver\Deriver\Evaluator\TermKind;

/**
 * Evaluates return alternatives with their path conditions.
 * @visibility parent
 */
final class ReturnEvaluator
{
    /**
     * Shares dependency scheduling and evaluation rules with the parent evaluator.
     * @param list<int|string> $path Optional projection of each return value
     */
    public function __construct(public readonly Evaluator $engine, private readonly array $path = [])
    {
    }

    /**
     * Makes feasible alternatives available to the shared search.
     */
    public function evaluate(\Deriver\Deriver\Evaluator\Scope\Frame $frame, int $depth, bool $truth = false, int $wanted = 3, ?\Deriver\Deriver\Evaluator\Enumeration\Finite\Demand $finite = null): Term
    {
        $context = $this->engine->context;
        $domain = $finite ?? ($truth || $this->path !== [] || !$context->controller->policy->witnesses() ? null : (new \Deriver\Deriver\Evaluator\Enumeration\Finite\Declarations())->domain($this->engine, $frame->graph->body->returnType, $frame->graph->body->className));
        $branches = [];
        foreach ($frame->graph->returns() as [$block, $register]) {
            $branches[] = function (int $wanted = 3, ?\Deriver\Deriver\Evaluator\Enumeration\Finite\Demand $finite = null) use ($frame, $depth, $block, $register, $truth): Term {
                if ($this->engine->context->configuration->hasBranchEvaluators || isset($this->engine->context->evaluationEvidence[$frame->graph->body])) {
                    $conditions = (new Guards($this->engine))->at($frame, $block, Term::constant(true), $depth);
                    if ($conditions->kind === TermKind::Choice && $conditions->operands === []) {
                        return new Term(TermKind::Choice);
                    }
                }
                $body = $frame->graph->body;
                if ($this->path !== [] && $body->regions === [] && in_array($body->returnType, ['', 'mixed', 'array'], true) && $body->blocks[$block]->terminator->kind === \Deriver\Deriver\Lowerer\Graph\TerminatorKind::Return) {
                    $field = (new FieldSelection($this->engine))->literal($frame, $register, $this->path, $depth);
                    if ($field !== null) {
                        return (new Guards($this->engine))->at($frame, $block, $field, $depth);
                    }
                }
                $demand = $finite ?? ($truth && !in_array($frame->graph->body->returnType, ['', 'mixed'], true) ? \Deriver\Deriver\Evaluator\Enumeration\Finite\Demand::truth($wanted) : null);
                $demand = $demand?->through($this->engine, $frame->graph->body->returnType, $frame->graph->body->strict, $frame->graph->body->className);
                $value = $truth || $demand !== null ? (new \Deriver\Deriver\Evaluator\Predicate\Truth($this->engine, $wanted, $demand))->value($frame, $register, $depth) : $this->engine->value($frame, $register, $depth);
                $value = $frame->graph->body->blocks[$block]->terminator->kind === \Deriver\Deriver\Lowerer\Graph\TerminatorKind::Throw ? new Term(TermKind::Throwable, (string) ($value->attributes['type'] ?? 'Throwable'), [$value]) : (new \Deriver\Deriver\Evaluator\Language\DeclarationCoercion())->check($this->engine, $value, $frame->graph->body->returnType, $frame->graph->body->strict, $frame->graph->body->className);
                $value = (new \Deriver\Deriver\Evaluator\Language\Catches())->resolve($this->engine, $frame, $block, $value, $depth);
                $value = (new \Deriver\Deriver\Evaluator\Language\Finalizers())->apply($this->engine, $frame, $block, $value, $depth);
                if ($this->path !== []) {
                    $value = (new FieldSelection($this->engine))->project($value, $this->path);
                }
                return (new Guards($this->engine))->at($frame, $block, $value, $depth);
            };
        }
        if ($domain !== null) {
            return $this->engine->context->provenance->evaluator($domain->collect($branches, $this->engine->context->provenance), $this->engine->context->evaluationEvidence[$frame->graph->body] ?? null);
        }
        if ($truth) {
            return (new \Deriver\Deriver\Evaluator\Predicate\Projection($this->engine->context->provenance))->collect($branches, $wanted);
        }
        return $context->provenance->evaluator($context->controller->choose($context, $frame, 'return', $branches), $context->evaluationEvidence[$frame->graph->body] ?? null);
    }

}
