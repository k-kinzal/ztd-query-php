<?php

declare(strict_types=1);

namespace SqlCatalog\Core\Analysis;

use Deriver\Deriver;
use Deriver\Deriver\Candidate\Alternative;
use Deriver\Deriver\Candidate\CandidateCollection;
use Deriver\Deriver\Evaluator\Request\Observation\Observation;
use Deriver\Deriver\Evaluator\Projection;
use Deriver\Deriver\Evaluator\Request\ValueQuery;
use Deriver\Deriver\Evaluator\Term;
use Deriver\Deriver\Evaluator\TermKind;
use SqlCatalog\Core\Analysis\Term\Alternatives;
use SqlCatalog\Core\Analysis\Term\Domains;
use SqlCatalog\Core\Catalog\CallSite;
use SqlCatalog\Core\Extension\Model\RecordCompilerInterface;
use SqlCatalog\Core\Sql\StatementKind;
use SqlCatalog\Core\Text\Origin;
use SqlCatalog\Core\Text\TextHole;
use SqlCatalog\Core\Text\TextPattern;
use SqlCatalog\Core\Type\TypeShape;

/**
 * Reads the statements one database call sends, each with the values sent with it.
 *
 * The value the call returns is split into its alternatives, keeping each
 * statement text with the values chosen by the same branches. Only records
 * made by this call are read, so a helper that returns what an inner call
 * sent does not repeat the inner call's statements.
 *
 * @visibility public
 */
final class SiteReader
{
    /**
     * Error-limit reasons the deriver gives when it stopped before it finished.
     */
    private const LIMITS = ['DEPTH_LIMIT', 'WORK_LIMIT', 'NODE_LIMIT', 'CANDIDATE_LIMIT', 'ENUMERATION_LIMIT', 'PARTITION_LIMIT', 'ITERATION_LIMIT', 'RECURSION_LIMIT', 'CYCLE', 'POLICY_CUT', 'POLICY_STOP'];

    /**
     * @param array<string, RecordCompilerInterface> $compilers The extension compilers, by model key
     * @param array<string, StatementKind> $kinds The kind each sink implies, by sink identifier
     * @param array<string, string> $functions The function each call is written in, keyed by file and byte offset
     */
    public function __construct(
        private readonly Domains $domains = new Domains(),
        private readonly array $compilers = [],
        private readonly EvaluationBudget $budget = new EvaluationBudget(),
        private readonly array $kinds = [],
        private readonly array $functions = [],
    ) {
    }

    /**
     * The statements a call sends, or an unread statement when the call might be a database call on something unidentified.
     *
     * @param string $code The source text of the file the call is in
     * @param bool $carriesText Whether a method with this name sends statement text when it is a database call
     * @return list<StatementRecord>
     */
    public function read(Deriver $deriver, Observation $site, string $code, bool $carriesText): array
    {
        if ($site->returned === null) {
            return [];
        }
        [$records, $unidentified, $prepared] = $this->derive($deriver, new ValueQuery($site->returned, budget: $this->budget->budget()), $site);
        if ($prepared) {
            [$records] = $this->derive($deriver, new ValueQuery($site->returned, Projection::stateSlot(Record::PREPARED), budget: $this->budget->budget()), $site);
        }
        if ($records === [] && $unidentified && $carriesText && $site->operation === 'invoke-method') {
            return [$this->unread($site, $code)];
        }

        return $records;
    }

    /**
     * The statements of one query, whether the call might be one on something unidentified, and whether it returned a prepared statement.
     *
     * @return array{list<StatementRecord>, bool, bool}
     */
    public function derive(Deriver $deriver, ValueQuery $query, Observation $site): array
    {
        $candidates = $deriver->derive($query);
        $truncated = $this->truncated($candidates);
        $records = [];
        $unidentified = false;
        $prepared = false;
        foreach ($candidates as $candidate) {
            $result = $candidate->result instanceof Term ? $candidate->result : Term::fromNative($candidate->result);
            array_push($records, ...$this->records($result, self::guards($candidate->evidence), $site, $truncated));
            $unidentified = $unidentified || $this->unidentified($result);
            $prepared = $prepared || $this->prepared($result);
        }

        return [$records, $unidentified, $prepared];
    }

    /**
     * Whether a value is a statement object a modelled prepare call made.
     */
    public function prepared(Term $result): bool
    {
        if ($result->kind === TermKind::Object) {
            return str_contains((string) $result->literal, ':evaluator:sql-catalog.');
        }
        foreach ($result->kind === TermKind::Choice || $result->kind === TermKind::Alternative ? $result->operands : [] as $operand) {
            if ($this->prepared($operand)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The statements of one returned value.
     *
     * @param array<string, scalar|null> $guards The branch selections the value was found under
     * @return list<StatementRecord>
     */
    public function records(Term $result, array $guards, Observation $site, bool $truncated): array
    {
        $alternatives = (new Alternatives())->expand($result, $guards, $this->budget->maxAlternatives);
        $combined = $alternatives === null;
        $alternatives ??= (new Alternatives(collapse: true))->expand($result, $guards, $this->budget->maxAlternatives) ?? [[$guards, $result]];
        $reader = new RecordReader($this->domains, $this->compilers);
        $records = [];
        foreach ($alternatives as [, $value]) {
            if (!$this->madeHere($value, $site)) {
                continue;
            }
            foreach ($reader->read($value) as $reading) {
                array_push($records, ...$this->statements($reading, $site, $truncated, $combined));
            }
        }

        return $records;
    }

    /**
     * The statement records of one reading, one per text it can be.
     *
     * @return list<StatementRecord>
     */
    public function statements(Reading $reading, Observation $site, bool $truncated, bool $combined): array
    {
        [$path, $start, $line] = $reading->at ?? [$site->source->path, $site->source->start, $site->source->line];
        $callSite = new CallSite($path, $line, $this->functions[$path . ':' . $start] ?? self::function($site->callable), $reading->sink);
        $key = $path . ':' . $start . ':' . $reading->sink;
        $records = [];
        foreach ($reading->sql->patterns() as $pattern) {
            $records[] = new StatementRecord(
                $callSite,
                $key,
                $pattern,
                $this->kindOf($reading->sink),
                $combined || $reading->combined || $reading->sql->combined,
                [],
                $truncated || $reading->truncated,
                $reading->bindings === null ? [] : [$reading->bindings],
                $reading->style,
            );
        }

        return $records;
    }

    /**
     * Whether a value is a record this call made, rather than one returned from a call inside it.
     */
    public function madeHere(Term $value, Observation $site): bool
    {
        $at = Record::kindOf($value) === null ? null : Record::site($value);

        return $at !== null && $at[0] === $site->source->path && $at[1] === $site->source->start;
    }

    /**
     * Whether the value is a call the deriver could not dispatch, because what it is called on is unknown.
     */
    public function unidentified(Term $result): bool
    {
        if ($result->kind === TermKind::Call) {
            return $result->literal === '' || ($result->attributes['reason'] ?? null) === 'UNRESOLVED_DISPATCH';
        }
        foreach ($result->kind === TermKind::Choice || $result->kind === TermKind::Alternative ? $result->operands : [] as $operand) {
            if ($this->unidentified($operand)) {
                return true;
            }
        }

        return false;
    }

    /**
     * A statement standing for a call nothing was read from, quoting the call.
     */
    public function unread(Observation $site, string $code): StatementRecord
    {
        $text = substr($code, $site->source->start, max(0, $site->source->end - $site->source->start));
        $pattern = TextPattern::fromHole(new TextHole(Origin::Unreached, TypeShape::unknown(), $text === '' ? null : $text));

        return new StatementRecord(
            new CallSite($site->source->path, $site->source->line, self::function($site->callable), CallSite::UNMATCHED),
            $site->source->path . ':' . $site->source->start,
            $pattern,
        );
    }

    /**
     * Whether the deriver stopped short of every value the call can return.
     */
    public function truncated(CandidateCollection $candidates): bool
    {
        if ($candidates->interrupted || $candidates->exploration->interruption !== null) {
            return true;
        }

        return array_intersect($candidates->exploration->reasons, self::LIMITS) !== [];
    }

    /**
     * The kind a sink implies when the text does not say, or null when it implies none.
     */
    public function kindOf(string $sink): ?StatementKind
    {
        return $this->kinds[$sink] ?? null;
    }

    /**
     * The function a call is written in, as reports name it.
     */
    public static function function(string $callable): string
    {
        return match (true) {
            str_starts_with($callable, 'script:') => '{main}',
            str_starts_with($callable, 'closure:') => '{closure}',
            default => $callable,
        };
    }

    /**
     * The branch selections a candidate was found under, or none when it was found under several.
     *
     * @param list<Alternative> $evidence
     * @return array<string, scalar|null>
     */
    public static function guards(array $evidence): array
    {
        return count($evidence) === 1 ? $evidence[0]->guard : [];
    }
}
