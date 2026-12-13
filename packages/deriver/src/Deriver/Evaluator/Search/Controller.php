<?php

declare(strict_types=1);

namespace Deriver\Deriver\Evaluator\Search;

use Closure;
use Deriver\Deriver\Evaluator\Enumeration\Choices;
use Deriver\Deriver\Evaluator\Scope\Context;
use Deriver\Deriver\Evaluator\Scope\Frame;
use Deriver\Deriver\Evaluator\Term;
use Deriver\Deriver\Evaluator\TermKind;
use Deriver\Deriver\Lowerer\Graph\Instruction;
use Deriver\Deriver\Sources\SourceRef;

/**
 * Enforces consumer decisions before scheduling the next dependency.
 * @visibility parent
 * @visibility Deriver\Deriver\Publication
 */
final class Controller
{
    /**
     * @var list<Boundary> Decisions in traversal order
     */
    public array $boundaries = [];

    /**
     * Keeps policy state confined to this query.
     */
    public function __construct(public readonly Exploration $policy)
    {
    }

    /**
     * Skips all operands, including the implementation of an intercepted call.
     */
    public function before(Context $context, Frame $frame, Instruction $instruction, int $depth): ?Term
    {
        $reason = $context->stopReason;
        if ($reason === null && $this->policy->before !== null) {
            $name = $context->index->target($frame->graph, $instruction);
            if ($name === '' && in_array($instruction->operation, ['invoke-method', 'invoke-static'], true)) {
                $name = $context->index->literal($frame->graph, $instruction->operands[1]);
            }
            $point = new Dependency($frame->graph->body->symbol, $frame->identity, $instruction->source, $instruction->operation, $name === '' ? $instruction->name : $name, $depth, $context->workUnits);
            $decision = ($this->policy->before)($point);
            if ($decision !== Decision::Continue) {
                $reason = $this->record($context, $decision, 'definition', $point->owner, $point->source, 0);
            }
        }
        return $reason === null ? null : $context->reference($frame, $instruction->result, $instruction->source, reason: $reason, kind: TermKind::Deferred);
    }

    /**
     * Joins mutually alternative results. Operands that are all required use Search::all.
     * @param list<Closure(): Term> $branches Independent alternatives
     * @param list<array<string, bool|string>> $guards Optional enclosing selections
     * @param list<Frame> $frames Invocation frames for distinct entry alternatives
     */
    public function choose(Context $context, Frame $frame, string $group, array $branches, array $guards = [], array $frames = []): Term
    {
        $choices = new Choices($context->provenance);
        if ($this->policy->after === null && $this->policy->before === null) {
            $rows = [];
            foreach ($context->search->all($branches) as $index => $value) {
                $rows[] = [$value, $guards[$index] ?? []];
            }
            return $choices->make($rows);
        }
        $rows = [];
        foreach ($branches as $index => $branch) {
            $value = $context->search->all([$branch])[0];
            if ($context->stopReason !== null || $this->policy->after === null) {
                $rows[] = [$value, $guards[$index] ?? []];
                if ($context->stopReason !== null) {
                    break;
                }
                continue;
            }
            $owner = $frames[$index] ?? $frame;
            foreach ($choices->alternatives($value) as [$leaf, $conditions]) {
                $guard = $choices->merge($guards[$index] ?? [], $conditions);
                if ($guard === null) {
                    continue;
                }
                $rows[] = [$leaf, $guard];
                if ($context->work() !== null) {
                    break 2;
                }
                $proof = $context->provenance->get($leaf);
                $point = new Branch($group, $owner->graph->body->symbol, $owner->identity, $proof->source ?? $owner->graph->body->source, $index, count($branches), $leaf, $guard, $proof, $context->workUnits);
                $decision = ($this->policy->after)($point);
                if ($decision !== Decision::Continue) {
                    $this->record($context, $decision, $group, $point->owner, $point->source, count($branches) - $index - 1);
                    break 2;
                }
            }
        }
        return $choices->make($rows);
    }

    /**
     * A local cut preserves pending work in enclosing groups.
     */
    public function record(Context $context, Decision $decision, string $group, string $owner, SourceRef $source, int $remaining): string
    {
        $this->boundaries[] = new Boundary($decision, $group, $owner, $source, $remaining);
        if ($decision === Decision::Stop) {
            return $context->stopReason = 'POLICY_STOP';
        }
        return 'POLICY_CUT';
    }
}
