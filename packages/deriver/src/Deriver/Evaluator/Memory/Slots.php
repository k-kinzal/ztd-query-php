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
            if ($call->operation === 'clone' && ($receiver->attributes['copy_at'] ?? '') === $call->result && ($receiver->attributes['copy_context'] ?? '') === $frame->identity) {
                return $this->copied($frame, $receiver, $slot, $block, $i, $depth);
            }
            if ($call->operation !== 'invoke-method') {
                continue;
            }
            $actual = $this->engine->value($frame, $call->operands[0], $depth);
            if ($actual->kind !== TermKind::Choice && (new Identity())->key($actual) !== (new Identity())->key($receiver)) {
                continue;
            }
            $value = $this->effect($frame, $call, $slot, $depth, $receiver);
            if ($value !== null) {
                return (new Guards($this->engine))->at($frame, $block, $value, $depth);
            }
        }
        $parents = $frame->graph->predecessors[$block] ?? [];
        if ($parents === []) {
            return $this->initial($frame, $receiver, $slot);
        }
        $alternatives = [];
        foreach ($parents as $parent) {
            $value = $this->before($frame, $receiver, $slot, $parent, count($frame->graph->body->blocks[$parent]->instructions), $depth, $seen);
            $alternatives[] = [(new Guards($this->engine))->edge($frame, $parent, $block, $value, $depth), []];
        }
        return (new Choices($this->engine->context->provenance))->make($alternatives);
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
            foreach ($graph->definitions as $write) {
                $address = $graph->definitions[$write->operands[0] ?? ''] ?? null;
                if (BodyIndex::writes($write) && $address?->operation === 'evaluator-state-address' && $address->name === $slot) {
                    $changed = true;
                    $bound = (new Calls($this->engine))->bind($frame, $call, $graph, $receiver);
                    $body->enter($this->engine->context);
                    return (new Calls($this->engine))->finalStorage($bound, $address->result, $depth - 1);
                }
            }
            return new Term(TermKind::UnchangedState, operands: $receiver === null ? [] : [$receiver]);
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
