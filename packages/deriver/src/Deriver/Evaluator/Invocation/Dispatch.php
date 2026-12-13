<?php

declare(strict_types=1);

namespace Deriver\Deriver\Evaluator\Invocation;

use Deriver\Deriver\Evaluator\Enumeration\Choices;
use Deriver\Deriver\Evaluator\Evaluator;
use Deriver\Deriver\Evaluator\Scope\Frame;
use Deriver\Deriver\Evaluator\Term;
use Deriver\Deriver\Evaluator\TermKind;
use Deriver\Deriver\Lowerer\Graph\Instruction;

/**
 * Separates declaration discovery from dispatch on correlated receiver candidates.
 * @visibility parent
 */
final class Dispatch
{
    /**
     * Uses the current dependency context.
     */
    public function __construct(private readonly Evaluator $engine)
    {
    }

    /**
     * Dispatches the requested dependency with the selected receiver still bound.
     * @param callable(string, ?Term, ?Term): Term $dependency Target, receiver and closure
     */
    public function apply(Frame $frame, Instruction $call, int $depth, callable $dependency, ?string $requested = null, bool $opened = false): Term
    {
        $context = $this->engine->context;
        if (!$opened && ($context->controller->policy->before !== null || $context->stopReason === 'POLICY_STOP')) {
            $cut = $context->controller->before($context, $frame, $call, $depth);
            if ($cut !== null) {
                return $cut;
            }
        }
        $index = $context->index;
        $target = $index->target($frame->graph, $call);
        if (in_array($call->operation, ['invoke-static', 'new'], true)) {
            return $this->classCall($frame, $call, $depth, $dependency, $requested);
        }
        if ($call->operation === 'invoke-method') {
            return $this->methodCall($frame, $call, $depth, $target, $dependency, $requested);
        }
        if ($call->operation === 'invoke' && ($target === '' || str_contains($target, '::'))) {
            $callable = $this->engine->value($frame, $call->operands[0], $depth);
            return $this->distribute($frame, 'function-target', [$callable], function (array $values) use ($frame, $dependency): Term {
                $value = $values[0]->kind === TermKind::Callable ? $values[0]->operands[0] : $values[0];
                if ($value->kind === TermKind::Deferred) {
                    return $value;
                }
                if (in_array($value->kind, [TermKind::Array, TermKind::CallableMethod], true) && count($value->operands) === 2) {
                    [$receiver, $method] = array_values($value->operands);
                    if ($method->kind === TermKind::Constant && is_string($method->literal)) {
                        $class = $receiver->kind === TermKind::Constant && is_string($receiver->literal) ? $receiver->literal : $this->engine->context->index->receiverClass((string) ($receiver->attributes['type'] ?? ''));
                        return $dependency($class === '' ? '' : $this->target($frame, $class, $method->literal), $receiver->kind === TermKind::Object ? $receiver : null, $value);
                    }
                }
                if ($value->kind === TermKind::Object) {
                    return $dependency($this->target($frame, (string) ($value->attributes['type'] ?? ''), '__invoke'), $value, $value);
                }
                return $dependency(in_array($value->kind, [TermKind::Constant, TermKind::Closure], true) && is_string($value->literal) ? $value->literal : '', null, $value);
            });
        }
        return $dependency($target, null, null);
    }

    /**
     * Keeps the receiver or callable guard while opening each demanded target.
     * @param list<Term> $inputs Callable expression or receiver and method
     * @param callable(list<Term>): Term $evaluate Dependency of one compatible target
     */
    public function distribute(Frame $frame, string $operation, array $inputs, callable $evaluate): Term
    {
        $context = $this->engine->context;
        $controller = $context->controller;
        $choices = new Choices($context->provenance, $context->search);
        if ($controller->policy->before === null && $controller->policy->after === null) {
            return $choices->apply($operation, $inputs, $evaluate, $context->budget->partitions);
        }
        return $choices->apply($operation, $inputs, $evaluate, $context->budget->partitions, static fn (array $branches, array $guards): Term => $controller->choose($context, $frame, 'dispatch', $branches, $guards));
    }

    /**
     * Resolves a method for each compatible pair of receiver and name.
     * @param callable(string, ?Term, ?Term): Term $dependency Selected call dependency
     */
    public function methodCall(Frame $frame, Instruction $call, int $depth, string $target, callable $dependency, ?string $requested = null): Term
    {
        $receiver = $this->engine->value($frame, $call->operands[0], $depth);
        $name = $this->engine->value($frame, $call->operands[1], $depth);
        return $this->distribute($frame, 'method-target', [$receiver, $name], function (array $values) use ($frame, $call, $depth, $target, $dependency, $requested): Term {
            [$object, $method] = $values;
            if ($object->kind === TermKind::Throwable || $object->kind === TermKind::Deferred) {
                return $object;
            }
            if ($method->kind === TermKind::Deferred) {
                return $method;
            }
            if (in_array($object->kind, [TermKind::Constant, TermKind::Array], true)) {
                return new Term(TermKind::Throwable, 'Error', [$object]);
            }
            $class = $this->engine->context->index->receiverClass((string) ($object->attributes['class'] ?? $object->attributes['type'] ?? ''));
            $selected = $class !== '' && $method->kind === TermKind::Constant && is_string($method->literal) ? $this->target($frame, $class, $method->literal) : $target;
            if ($this->engine->context->evaluators->dispatch !== []) {
                return (new ProviderDispatch($this->engine))->apply($frame, $call, $depth, is_string($method->literal) ? $method->literal : '', $selected, $object, $dependency, $requested);
            }
            return $dependency($selected, $object, null);
        });
    }

    /**
     * Resolves a lexical constructor or static method before opening its body.
     * @param callable(string, ?Term, ?Term): Term $dependency Selected call dependency
     */
    public function classCall(Frame $frame, Instruction $call, int $depth, callable $dependency, ?string $requested = null): Term
    {
        $index = $this->engine->context->index;
        $raw = $index->literal($frame->graph, $call->operands[0]);
        $class = $index->className($raw, $frame->graph->body->className, $frame->calledClass);
        $name = $call->operation === 'new' ? '__construct' : $index->literal($frame->graph, $call->operands[1]);
        $target = $index->method($class, $name);
        $receiver = $frame->bindings['this'] ?? null;
        if ($receiver instanceof \Deriver\Deriver\Evaluator\Scope\Binding) {
            $receiver = $receiver->value($this->engine, 'mixed', $depth);
        }
        $bound = $call->operation === 'invoke-static' && in_array(strtolower($raw), ['parent', 'self', 'static'], true) ? $receiver : null;
        if ($call->operation === 'invoke-static' && $this->engine->context->evaluators->dispatch !== []) {
            return (new ProviderDispatch($this->engine))->apply($frame, $call, $depth, $name, $target, $bound, $dependency, $requested);
        }
        return $dependency($target, $bound, null);
    }

    /**
     * Preserves lexical private methods while dispatching other methods on the receiver.
     */
    public function target(Frame $frame, string $class, string $method): string
    {
        $index = $this->engine->context->index;
        return (new \Deriver\Deriver\Lowerer\Hierarchy\Access($index->program))->target($class, $frame->graph->body->className, $method) ?? $index->method($class, $method);
    }

}
