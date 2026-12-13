<?php

declare(strict_types=1);

namespace SqlCatalog\Core\Analysis\Sink;

use Deriver\Deriver\Evaluator\Call\CallDecision;
use Deriver\Deriver\Evaluator\Call\CallDescription;
use Deriver\Deriver\Evaluator\Call\CallDescriptor;
use Deriver\Deriver\Evaluator\Call\CallEvaluator;
use Deriver\Deriver\Evaluator\Call\Plan\Action;
use Deriver\Deriver\Evaluator\Call\Plan\Expression;
use Deriver\Deriver\Evaluator\Call\Plan\SemanticPlan;
use Deriver\Deriver\Evaluator\Declaration\Parameter;
use Deriver\Deriver\Evaluator\Declaration\Signature;
use Deriver\Deriver\Evaluator\Term;
use Override;
use SqlCatalog\Core\Analysis\Record;
use SqlCatalog\Core\Extension\SinkRole;
use SqlCatalog\Core\Extension\SinkSpec;

/**
 * What a database call does, for the deriver: it returns a record of what it sends, stamped with where it is.
 *
 * A query returns a `statement` record. A prepare returns a new statement
 * object that keeps a `statement` record and the values bound to it; a bind
 * adds a value; a run returns an `execute` record with both. A formatting call
 * such as `wpdb::prepare()` returns a `compose` record. The arguments go into
 * separate fields, so the statement text never takes in a bound value.
 *
 * @visibility public
 *
 * @example Modelling `PDO::query()`
 *     $spec = new \SqlCatalog\Core\Extension\SinkSpec('pdo.query', \SqlCatalog\Core\Extension\SinkCallKind::Method, 'PDO', 'query', \SqlCatalog\Core\Extension\SinkRole::Query, sqlParameter: 0);
 *     (new \SqlCatalog\Core\Analysis\Sink\SinkCall($spec, 'PDO::query'))->descriptor()->symbol // => 'PDO::query'
 */
final class SinkCall implements CallEvaluator
{
    /**
     * The version of the plans; change it when what they record changes.
     */
    public const VERSION = '1';

    /**
     * @param SinkSpec $sink The call modelled
     * @param string $symbol The function or `Class::method` it is registered for
     */
    public function __construct(public readonly SinkSpec $sink, public readonly string $symbol)
    {
    }

    /**
     * The symbol and signature the plan is registered under.
     */
    #[Override]
    public function descriptor(): CallDescriptor
    {
        return new CallDescriptor('sql-catalog.' . $this->sink->id, self::VERSION, $this->symbol, $this->signature(), replaceSource: true);
    }

    /**
     * The plan of one call, stamped with where the call is.
     */
    #[Override]
    public function evaluate(CallDescription $call): CallDecision
    {
        $source = $call->source;
        $at = Expression::literal($source === null ? Term::constant(null) : Record::at($source->path, $source->start, $source->line));

        return CallDecision::handled(match ($this->sink->role) {
            SinkRole::Prepare => $this->prepare($at),
            SinkRole::Bind => $this->bind(),
            SinkRole::Execute => $this->execute($at),
            SinkRole::Compose => new SemanticPlan([Action::returns(Record::expression(Record::COMPOSE, ['sql' => $this->argument($this->sink->sqlParameter), 'values' => $this->values()]))]),
            default => new SemanticPlan([Action::returns($this->statement($at))]),
        });
    }

    /**
     * The parameters, named by position: `p0`, `p1`, and a variadic `rest` from `valuesFrom`.
     */
    public function signature(): Signature
    {
        $used = array_filter([$this->sink->sqlParameter, $this->sink->valuesParameter, $this->sink->nameParameter, $this->sink->valueParameter], static fn (?int $index): bool => $index !== null);
        $count = max([...$used, -1]) + 1;
        $parameters = [];
        for ($index = 0; $index < max($count, $this->sink->valuesFrom ?? 0); $index++) {
            $parameters[] = new Parameter('p' . $index, default: Term::constant(null));
        }
        if ($this->sink->valuesFrom !== null) {
            $parameters[] = new Parameter('rest', variadic: true);
        }

        return new Signature($parameters);
    }

    /**
     * The `statement` record of the call.
     */
    public function statement(Expression $at): Expression
    {
        $fields = ['sink' => Expression::literal(Term::constant($this->sink->id)), 'at' => $at, 'sql' => $this->argument($this->sink->sqlParameter)];
        if ($this->sink->valuesParameter !== null || $this->sink->valuesFrom !== null) {
            $fields['values'] = $this->values();
        }

        return Record::expression(Record::STATEMENT, $fields);
    }

    /**
     * A new statement object keeping the statement it was prepared from.
     */
    public function prepare(Expression $at): SemanticPlan
    {
        $handle = Expression::parameter('@handle');

        return new SemanticPlan([
            Action::allocate('@handle', Expression::literal(Term::constant($this->sink->handleType ?? 'stdClass'))),
            Action::write(Record::PREPARED, $this->statement($at), $handle),
            Action::write(Record::BOUND, Expression::literal(Term::array([])), $handle),
            Action::returns($handle),
        ], writes: [Record::PREPARED, Record::BOUND]);
    }

    /**
     * The statement object with one more bound value, or with all the values a call binds at once.
     */
    public function bind(): SemanticPlan
    {
        $bound = Expression::state(Record::BOUND);
        $value = $this->sink->valuesFrom !== null
            ? Expression::parameter('rest')
            : Record::set($bound, $this->argument($this->sink->nameParameter), $this->argument($this->sink->valueParameter));

        return new SemanticPlan([
            Action::write(Record::BOUND, $value),
            Action::returns(Expression::literal(Term::constant(true))),
        ], reads: [Record::BOUND], writes: [Record::BOUND]);
    }

    /**
     * The `execute` record of a run.
     */
    public function execute(Expression $at): SemanticPlan
    {
        return new SemanticPlan([Action::returns(Record::expression(Record::EXECUTE, [
            'sink' => Expression::literal(Term::constant($this->sink->id)),
            'at' => $at,
            'prepared' => Expression::state(Record::PREPARED),
            'values' => $this->argument($this->sink->valuesParameter),
            'bound' => Expression::state(Record::BOUND),
        ]))], reads: [Record::PREPARED, Record::BOUND]);
    }

    /**
     * The values a call sends: its values parameter, or the arguments from `valuesFrom` on.
     *
     * A single array passed where the arguments start is read as the list of
     * values, the way `wpdb::prepare()` accepts both spellings.
     */
    public function values(): Expression
    {
        return $this->sink->valuesFrom !== null ? Expression::parameter('rest') : $this->argument($this->sink->valuesParameter);
    }

    /**
     * The argument at a position, or null when the sink names none.
     */
    public function argument(?int $index): Expression
    {
        return $index === null ? Expression::literal(Term::constant(null)) : Expression::parameter('p' . $index);
    }
}
