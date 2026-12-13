<?php

declare(strict_types=1);

namespace Deriver\Deriver\Publication;

use Deriver\Deriver\Candidate\ExplorationReport;
use Deriver\Deriver\Evaluator\Request\Query;
use Deriver\Deriver\Evaluator\Scope\Context;
use Deriver\Deriver\Evaluator\Search\Decision;
use Deriver\Deriver\Evaluator\Term;
use Deriver\Deriver\Evaluator\TermKind;

/**
 * Keeps stopping reasons independent of tuple unwrapping and value grouping.
 * @visibility namespace
 */
final class CoverageSummary
{
    /**
     * @var array<string, true> Reasons in the observation and its residual dependencies
     */
    private array $reasons = [];
    /**
     * @var array<int, Term> Retain shared nodes until publication so object ids cannot be recycled
     */
    private array $seen = [];

    /**
     * Walks the retained term DAG once, without enumerating latent products.
     */
    public function retain(Term $term): void
    {
        $pending = [$term];
        while ($pending !== []) {
            $node = array_pop($pending);
            $id = spl_object_id($node);
            if (isset($this->seen[$id])) {
                continue;
            }
            $this->seen[$id] = $node;
            $reason = $node->attributes['reason'] ?? ($node->kind === TermKind::Opaque ? $node->literal : null);
            if (is_string($reason) && $reason !== '') {
                $this->reasons[$reason] = true;
            }
            array_push($pending, ...array_values($node->operands));
        }
    }

    /**
     * Publishes query metadata independently of the number of answers.
     */
    public function report(Query $query, Context $context): ExplorationReport
    {
        $policy = $context->controller->policy;
        foreach ($context->controller->boundaries as $boundary) {
            $this->reasons[$boundary->decision === Decision::Cut ? 'POLICY_CUT' : 'POLICY_STOP'] = true;
        }
        if ($context->stopReason !== null) {
            $this->reasons[$context->stopReason] = true;
        }
        $reasons = array_map(strval(...), array_keys($this->reasons));
        sort($reasons, SORT_STRING);
        return new ExplorationReport($policy->coverage, $query->scope(), $query->budget(), $policy->id, $policy->version, $context->stopReason, $reasons, $context->controller->boundaries, $context->provenance->witnessCompletions, $context->resolutions);
    }
}
