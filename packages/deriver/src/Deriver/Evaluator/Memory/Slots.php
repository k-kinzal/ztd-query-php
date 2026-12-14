<?php

declare(strict_types=1);

namespace Deriver\Deriver\Evaluator\Memory;

use Deriver\Deriver\Evaluator\Call\State\ClonePolicy;
use Deriver\Deriver\Evaluator\Call\State\InvalidationPolicy;
use Deriver\Deriver\Evaluator\Calls;
use Deriver\Deriver\Evaluator\Enumeration\Choices;
use Deriver\Deriver\Evaluator\Evaluator;
use Deriver\Deriver\Evaluator\Expression\Guards;
use Deriver\Deriver\Evaluator\Index\BodyIndex;
use Deriver\Deriver\Evaluator\Invocation\Bodies;
use Deriver\Deriver\Evaluator\Invocation\Dispatch;
use Deriver\Deriver\Evaluator\Scalar\Identity;
use Deriver\Deriver\Evaluator\Scope\Frame;
use Deriver\Deriver\Evaluator\Term;
use Deriver\Deriver\Evaluator\TermKind;
use Deriver\Deriver\Lowerer\Graph\Instruction;

/**
 * Expands only writes to a demanded evaluator slot on the corresponding receiver.
 * @visibility parent
 */
final class Slots
{
    /**
     * Uses the same dependency evaluator as ordinary source values.
     */
    public function __construct(private readonly Evaluator $engine)
    {
    }

    /**
     * Continues a evaluator slot input at the calling source position.
     */
    public function read(Frame $frame, Instruction $address, int $depth): Term
    {
        $receiver = $this->engine->value($frame, $address->operands[0], $depth);
        if ($frame->origin !== null) {
            [$block, $offset] = $frame->origin->frame->graph->positions[$frame->origin->register];
            return $this->before($frame->origin->frame, $receiver, $address->name, $block, $offset, $depth);
        }
        return $this->initial($frame, $receiver, $address->name);
    }

    /**
     * Searches reaching evaluator writes without deriving other receiver state.
     * @param array<int, true> $seen Visited predecessor blocks
     */
    public function before(Frame $frame, Term $receiver, string $slot, int $block, int $offset, int $depth, array $seen = []): Term
    {
        $context = $this->engine->context;
        if ($receiver->kind === TermKind::Choice) {
            return (new Choices($context->provenance))->map($receiver, fn (Term $item): Term => $this->before($frame, $item, $slot, $block, $offset, $depth, $seen));
        }
        $reason = $context->boundary($depth);
        if (isset($seen[$block]) || $reason !== null) {
            return new Term(TermKind::StateRead, $slot, [$receiver], ['reason' => $reason ?? 'DEFERRED_STATE', 'type' => $context->evaluators->state->slots[$slot]->type ?? 'mixed']);
        }
        $seen[$block] = true;
        $instructions = $frame->graph->body->blocks[$block]->instructions;
        for ($i = $offset - 1; $i >= 0; $i--) {
            $call = $instructions[$i];
            if (($reason = $context->work()) !== null) {
                return $context->reference($frame, 'state:' . $slot, $call->source, reason: $reason);
            }
            $value = $this->instruction($frame, $call, $receiver, $slot, $block, $i, $depth);
            if ($value !== null) {
                return $value;
            }
        }
        $parents = $frame->graph->predecessors[$block] ?? [];
        if ($parents === []) {
            return $this->entry($frame, $receiver, $slot, $depth);
        }
        $alternatives = [];
        foreach ($parents as $parent) {
            $value = $this->before($frame, $receiver, $slot, $parent, count($frame->graph->body->blocks[$parent]->instructions), $depth, $seen);
            $alternatives[] = [(new Guards($this->engine))->edge($frame, $parent, $block, $value, $depth), []];
        }
        return (new Choices($this->engine->context->provenance))->make($alternatives);
    }

    /**
     * The slot value one instruction establishes for the receiver, or null when the search continues before it.
     */
    public function instruction(Frame $frame, Instruction $call, Term $receiver, string $slot, int $block, int $offset, int $depth): ?Term
    {
        if ($call->operation === 'clone' && ($receiver->attributes['copy_at'] ?? '') === $call->result && ($receiver->attributes['copy_context'] ?? '') === $frame->identity) {
            return $this->copied($frame, $receiver, $slot, $block, $offset, $depth);
        }
        if ($call->operation === 'write') {
            $address = $frame->graph->definitions[$call->operands[0] ?? ''] ?? null;
            $direct = $address?->operation === 'evaluator-state-address' && $address->name === $slot && isset($call->operands[1]);
            return $direct && $this->reaches($frame, $call, $receiver, $depth) ? (new Guards($this->engine))->at($frame, $block, $this->engine->value($frame, $call->operands[1], $depth), $depth) : null;
        }
        if (!in_array($call->operation, ['invoke', 'invoke-method', 'invoke-static', 'new'], true)) {
            return null;
        }
        if ($call->operation === 'invoke-method') {
            $actual = $this->engine->value($frame, $call->operands[0], $depth);
            if ($actual->kind === TermKind::Choice || (new Identity())->key($actual) === (new Identity())->key($receiver)) {
                $value = $this->effect($frame, $call, $slot, $depth, $receiver);
                return $value === null ? null : (new Guards($this->engine))->at($frame, $block, $value, $depth);
            }
        }
        return $this->reaches($frame, $call, $receiver, $depth) ? (new Guards($this->engine))->at($frame, $block, $this->through($frame, $call, $receiver, $slot, $depth), $depth) : null;
    }

    /**
     * The slot at the start of a body: before the invoking call for an object from the caller, otherwise its initial value.
     */
    public function entry(Frame $frame, Term $receiver, string $slot, int $depth): Term
    {
        $origin = $frame->origin;
        if ($origin !== null && $receiver->kind === TermKind::Object && isset($origin->frame->graph->positions[$origin->register]) && !$this->allocatedBy($origin->frame, $origin->register, $receiver)) {
            [$block, $offset] = $origin->frame->graph->positions[$origin->register];
            return $this->before($origin->frame, $receiver, $slot, $block, $offset, $depth - 1);
        }
        return $this->initial($frame, $receiver, $slot);
    }

    /**
     * Whether a call allocates, returns or receives an allocated receiver, or a plan write addresses it.
     *
     * A receiver is received when an argument holds it, directly, inside an array or
     * captured by a closure, or when the closure being called captures it.
     */
    public function reaches(Frame $frame, Instruction $call, Term $receiver, int $depth): bool
    {
        $identity = new Identity();
        $key = $identity->key($receiver);
        $holds = function (Term $value) use (&$holds, $key, $identity, $frame, $depth): bool {
            if ($value->kind === TermKind::Closure) {
                return array_filter($this->captured($frame, $value, $depth), $holds) !== [];
            }
            if (in_array($value->kind, [TermKind::Choice, TermKind::Alternative, TermKind::Array], true)) {
                return array_filter($value->operands, $holds) !== [];
            }
            return $identity->key($value) === $key;
        };
        if ($call->operation === 'write') {
            $address = $frame->graph->definitions[$call->operands[0] ?? ''] ?? null;
            return $address !== null && $holds($this->engine->value($frame, $address->operands[0] ?? '', $depth));
        }
        if ($receiver->kind !== TermKind::Object || !is_string($receiver->literal)) {
            return false;
        }
        if ($call->operation === 'new' && $this->allocatedBy($frame, $call->result, $receiver)) {
            return true;
        }
        foreach ($call->arguments as $argument) {
            if ($holds($this->engine->value($frame, $argument->register, $depth))) {
                return true;
            }
        }
        if ($call->operation === 'invoke' && isset($call->operands[0]) && $holds($this->engine->value($frame, $call->operands[0], $depth))) {
            return true;
        }
        return !str_starts_with($receiver->literal, $frame->identity . ':') && $holds($this->engine->value($frame, $call->result, $depth));
    }

    /**
     * The values a closure captures, as they were when it was created.
     *
     * @return list<Term>
     */
    public function captured(Frame $frame, Term $closure, int $depth): array
    {
        $graph = is_string($closure->literal) ? $this->engine->context->index->graph($closure->literal) : null;
        if ($graph === null || $graph->body->captures === []) {
            return [];
        }
        $scope = (new Calls($this->engine))->captures(new Frame($graph, $frame->identity . ':captures:' . $closure->literal), $closure);
        $values = [];
        foreach ($scope->bindings as $binding) {
            $values[] = $binding instanceof \Deriver\Deriver\Evaluator\Scope\Binding ? $binding->value($this->engine, 'mixed', $depth - 1) : $binding;
        }
        return $values;
    }

    /**
     * Whether a call result register allocated the receiver in this frame.
     */
    public function allocatedBy(Frame $frame, string $register, Term $receiver): bool
    {
        $call = $frame->graph->definitions[$register] ?? null;
        return $call !== null && $call->operation === 'new' && $receiver->literal === $frame->identity . ':' . $call->id;
    }

    /**
     * The receiver's slot after a callee that allocated, returned or received it, continuing before the call when untouched.
     */
    public function through(Frame $frame, Instruction $call, Term $receiver, string $slot, int $depth): Term
    {
        [$block, $offset] = $frame->graph->positions[$call->result];
        return (new Dispatch($this->engine))->apply($frame, $call, $depth, function (string $target, ?Term $callee, ?Term $callable = null) use ($frame, $call, $receiver, $slot, $depth, $block, $offset): Term {
            $body = (new Bodies($this->engine))->select($frame, $call, $target, $depth, $callee);
            $graph = $body->implementation;
            if ($graph instanceof Term) {
                return $this->before($frame, $receiver, $slot, $block, $offset, $depth - 1);
            }
            if (!$graph instanceof BodyIndex) {
                $contract = $this->engine->context->evaluators->state->slots[$slot] ?? null;
                if ($this->allocatedBy($frame, $call->result, $receiver)) {
                    return $this->initial($frame, $receiver, $slot);
                }
                if ($contract?->invalidation === InvalidationPolicy::Havoc) {
                    $gap = $this->engine->context->reference($frame, $target, $call->source, $contract->type, 'UNKNOWN_EFFECT');
                    return new Term(TermKind::StateRead, $slot, [$receiver, $gap], ['reason' => 'UNKNOWN_EFFECT', 'type' => $contract->type]);
                }
                return $this->before($frame, $receiver, $slot, $block, $offset, $depth - 1);
            }
            $bound = (new Calls($this->engine))->bind($frame, $call, $graph, $callee);
            if ($callable?->kind === TermKind::Closure) {
                $bound = (new Calls($this->engine))->captures($bound, $callable);
            }
            $body->enter($this->engine->context);
            $values = [];
            foreach ($bound->graph->returns() as [$exit, $_]) {
                $value = $this->before($bound, $receiver, $slot, $exit, count($bound->graph->body->blocks[$exit]->instructions), $depth - 1);
                $values[] = [(new Guards($this->engine))->at($bound, $exit, $value, $depth), []];
            }
            return $values === [] ? $this->before($frame, $receiver, $slot, $block, $offset, $depth - 1) : (new Choices($this->engine->context->provenance))->make($values);
        });
    }

    /**
     * Copies the slot as it was immediately before cloning, or starts a fresh slot.
     */
    public function copied(Frame $frame, Term $receiver, string $slot, int $block, int $offset, int $depth): Term
    {
        $contract = $this->engine->context->evaluators->state->slots[$slot] ?? null;
        if ($contract?->clone === ClonePolicy::Copy && isset($receiver->operands[0])) {
            return $this->before($frame, $receiver->operands[0], $slot, $block, $offset, $depth - 1);
        }
        return $this->initial($frame, $receiver, $slot);
    }

    /**
     * Demands a selected evaluator's final write to one slot.
     */
    public function effect(Frame $frame, Instruction $call, string $slot, int $depth, ?Term $requested = null): ?Term
    {
        $changed = false;
        $result = (new Dispatch($this->engine))->apply($frame, $call, $depth, function (string $target, ?Term $receiver) use ($frame, $call, $slot, $depth, $requested, &$changed): Term {
            if ($requested !== null && $receiver !== null && (new Identity())->key($requested) !== (new Identity())->key($receiver)) {
                return new Term(TermKind::UnchangedState, operands: [$requested]);
            }
            $body = (new Bodies($this->engine))->select($frame, $call, $target, $depth, $receiver);
            $graph = $body->implementation;
            if (!$graph instanceof BodyIndex || !$body->replacement) {
                $contract = $this->engine->context->evaluators->state->slots[$slot] ?? null;
                if ($contract?->invalidation === InvalidationPolicy::Havoc && $receiver !== null) {
                    $changed = true;
                    $gap = $this->engine->context->reference($frame, $target, $call->source, $contract->type, 'UNKNOWN_EFFECT');
                    return new Term(TermKind::StateRead, $slot, [$receiver, $gap], ['reason' => 'UNKNOWN_EFFECT', 'type' => $contract->type]);
                }
                return new Term(TermKind::UnchangedState, operands: $receiver === null ? [] : [$receiver]);
            }
            $changes = array_filter($graph->definitions, static fn (Instruction $instruction): bool => in_array($instruction->operation, ['invoke', 'invoke-method', 'invoke-static', 'new'], true)
                || (BodyIndex::writes($instruction) && ($graph->definitions[$instruction->operands[0] ?? '']->operation ?? '') === 'evaluator-state-address' && $graph->definitions[$instruction->operands[0]]->name === $slot));
            if ($receiver === null || $changes === []) {
                return new Term(TermKind::UnchangedState, operands: $receiver === null ? [] : [$receiver]);
            }
            $changed = true;
            $bound = (new Calls($this->engine))->bind($frame, $call, $graph, $receiver);
            $body->enter($this->engine->context);
            $values = [];
            foreach ($bound->graph->returns() as [$exit, $_]) {
                $value = $this->before($bound, $requested ?? $receiver, $slot, $exit, count($bound->graph->body->blocks[$exit]->instructions), $depth - 1);
                $values[] = [(new Guards($this->engine))->at($bound, $exit, $value, $depth), []];
            }
            return $values === [] ? new Term(TermKind::UnchangedState, operands: [$receiver]) : (new Choices($this->engine->context->provenance))->make($values);
        });
        if (!$changed && $this->engine->context->evaluators->dispatch === [] && $this->engine->context->controller->policy->before === null) {
            return null;
        }
        return (new Choices($this->engine->context->provenance))->apply('state-effect', [$result], function (array $values) use ($frame, $call, $slot, $depth): Term {
            $value = $values[0];
            if ($value->kind !== TermKind::UnchangedState) {
                return $value;
            }
            [$block, $offset] = $frame->graph->positions[$call->result];
            return $this->before($frame, $value->operands[0], $slot, $block, $offset, $depth);
        }, $this->engine->context->budget->partitions);
    }

    /**
     * Keeps allocated defaults distinct from external receiver state.
     */
    public function initial(Frame $frame, Term $receiver, string $slot): Term
    {
        $declaration = $this->engine->context->evaluators->state->slots[$slot] ?? null;
        if ($receiver->kind === TermKind::Object && $declaration?->initial !== null) {
            return $declaration->initial;
        }
        $reference = $this->engine->context->reference($frame, 'state:' . $slot, $frame->graph->body->source, $declaration->type ?? 'mixed', 'EXTERNAL_STATE');
        return new Term(TermKind::StateRead, $slot, [$receiver, $reference], ['type' => $declaration->type ?? 'mixed']);
    }
}
