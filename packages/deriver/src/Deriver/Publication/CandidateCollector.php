<?php

declare(strict_types=1);

namespace Deriver\Deriver\Publication;

use Deriver\Deriver\Candidate;
use Deriver\Deriver\Candidate\Alternative;
use Deriver\Deriver\Candidate\CandidateCollection;
use Deriver\Deriver\Candidate\ResultRef;
use Deriver\Deriver\Candidate\Snapshot;
use Deriver\Deriver\Candidate\Statistics;
use Deriver\Deriver\Evaluator\Enumeration\Enumerator;
use Deriver\Deriver\Evaluator\Evidence\Contexts;
use Deriver\Deriver\Evaluator\Evidence\Forest;
use Deriver\Deriver\Evaluator\Request\Query;
use Deriver\Deriver\Evaluator\Request\TupleQuery;
use Deriver\Deriver\Evaluator\Scalar\Identity;
use Deriver\Deriver\Evaluator\Scope\Context;
use Deriver\Deriver\Evaluator\Target;
use Deriver\Deriver\Evaluator\Term;
use Deriver\Deriver\Evaluator\TermKind;
use Deriver\Deriver\Identity\QueryEncoding;

/**
 * Collects the candidate graph of one target into a candidate collection: enumerates the alternatives,
 * folds equal values into one candidate, keeps every derivation as its own evidence alternative, and
 * reports multiplicity, residual dependencies and stopped expansion separately.
 * @visibility parent
 */
final class CandidateCollector
{
    /**
     * Collects the enumerated alternatives of a candidate graph while retaining all residual dependencies.
     */
    public function collect(Query $query, Target $target, Term $graph, Context $context, Snapshot $snapshot, float $start): CandidateCollection
    {
        $grouped = [];
        $contexts = new Contexts();
        $summary = new CoverageSummary();
        $published = 0;
        $limit = $query->budget()->maxCandidates;
        $buffer = [];
        $enumerator = new Enumerator($graph);
        while (($row = $enumerator->next()) !== null) {
            [$tuple, $guard] = $row;
            $value = $this->value($query, $tuple, $context);
            $key = (new Identity())->key($value);
            $overflow = count($grouped) === $limit && !isset($grouped[$key]);
            if ($overflow) {
                array_pop($grouped);
                $published -= count($buffer);
                $remainder = $enumerator->remainder($row, $buffer);
                $value = $tuple = $context->provenance->attach(new Term(TermKind::UnexpandedChoice, operands: [$remainder], attributes: ['reason' => 'CANDIDATE_LIMIT']), (new Forest($context->provenance))->root($remainder));
                $key = (new Identity())->key($value);
                $guard = [];
            }
            $summary->retain($tuple);
            if ($value->kind === TermKind::NoValue) {
                $summary->retain($value);
            }
            $published++;
            $root = (new ObservationRoot())->of($query, $target, $value, $context->index, $context->provenance);
            $evidence = new Alternative($root, $contexts->project($root), $snapshot, $guard);
            $grouped[$key] ??= [$value, []];
            $grouped[$key][1][] = $evidence;
            if ($overflow) {
                break;
            }
            if (count($grouped) === $limit && array_key_last($grouped) === $key) {
                $buffer[] = $row;
            }
        }
        $candidates = array_map(static fn (array $item): Candidate => new Candidate($item[0], $item[1]), array_values($grouped));
        $key = hash('sha256', $snapshot->id . ':candidates:' . (new QueryEncoding())->key($query) . ':' . $context->controller->policy->key());
        $statistics = new Statistics($context->constructedNodes, $context->bodyExpansions, microtime(true) - $start, memory_get_peak_usage(true), $context->referenceExpansions, $context->bodyExpansions, $context->evaluatorApplications, $context->sharedNodeHits, $context->constructedNodes, $context->bodies, $context->references, $context->workUnits, $context->evaluatorAttempts, $published);
        return new CandidateCollection($candidates, new ResultRef($key), $statistics, $context->stopReason !== null, $summary->report($query, $context));
    }

    /**
     * Computes the published identity before charging a distinct candidate.
     */
    public function value(Query $query, Term $tuple, Context $context): Term
    {
        $single = count($tuple->operands) === 1 && !$query instanceof TupleQuery;
        $value = $tuple->kind === TermKind::Tuple ? ($single ? array_values($tuple->operands)[0] : Term::array($tuple->operands)) : $tuple;
        $proof = $context->provenance->get($tuple);
        if ($proof !== null) {
            $value = $context->provenance->attach($value, $proof);
        }
        if ($value->kind === TermKind::Throwable) {
            return $context->provenance->attach(new Term(TermKind::NoValue, $value->literal, [$value], ['type' => 'never', 'reason' => 'NO_VALUE_DEFINITION']), (new Forest($context->provenance))->root($value));
        }
        return $value;
    }
}
