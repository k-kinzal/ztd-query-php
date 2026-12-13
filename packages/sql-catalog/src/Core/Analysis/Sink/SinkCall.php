<?php

declare(strict_types=1);

namespace SqlCatalog\Core\Analysis\Sink;

use Deriver\Deriver\Evaluation;
use Deriver\Deriver\EvaluationOperation;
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
use Deriver\Deriver\MicroEvaluator;
use Override;
use SqlCatalog\Core\Analysis\Record;
use SqlCatalog\Core\Extension\SinkRole;
use SqlCatalog\Core\Extension\SinkSpec;

/**
 * What a database call does, for the deriver: it returns a record of what it sends, stamped with where it is.
 *
 * A query returns a `statement` record. A prepare returns a statement object
 * holding a `statement` record, evaluated through `evaluator()`; a bind adds
 * a value to the values the object keeps; a run returns an `execute` record
 * with the object and its values. A formatting call
 * such as `wpdb::prepare()` returns a `compose` record. A modelled call
 * returns a `model` record with its arguments as the payload, unless the
 * extension registers a plan of its own. The arguments go into separate
 * fields, so the statement text never takes in a bound value.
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
     * The priority of the default plan of a modelled call, below that of a plan the extension registers.
     */
    public const FALLBACK_PRIORITY = -10;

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
        $priority = $this->sink->role === SinkRole::Modelled ? self::FALLBACK_PRIORITY : 0;

        return new CallDescriptor('sql-catalog.' . $this->sink->id . '.' . strtolower($this->symbol), self::VERSION, $this->symbol, $this->signature(), $priority, replaceSource: true);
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
            SinkRole::Prepare => new SemanticPlan([Action::returns($this->statement($at))]),
            SinkRole::Bind => $this->bind(),
            SinkRole::Execute => $this->execute($at),
            SinkRole::Compose => new SemanticPlan([Action::returns(Record::expression(Record::COMPOSE, ['sql' => $this->argument($this->sink->sqlParameter), 'values' => $this->values()]))]),
            SinkRole::Query => new SemanticPlan([Action::returns($this->statement($at))]),
            SinkRole::Modelled => new SemanticPlan([Action::returns(Record::expression(Record::MODEL, [
                'sink' => Expression::literal(Term::constant($this->sink->id)),
                'at' => $at,
                'model' => Expression::literal(Term::constant($this->sink->model)),
                'payload' => Expression::parameter('arguments'),
            ]))]),
        });
    }

    /**
     * The parameters, named by position: `p0`, `p1`, and a variadic `rest` from `valuesFrom`; a modelled call takes every argument as `arguments`.
     */
    public function signature(): Signature
    {
        if ($this->sink->role === SinkRole::Modelled) {
            return new Signature([new Parameter('arguments', variadic: true)]);
        }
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
     * The statement object a prepare call returns, holding the `statement` record of its text.
     *
     * A prepare call is evaluated directly, rather than through a plan, so the
     * object it returns carries the text itself and a later run reads the text
     * from the object it is called on.
     */
    public function prepare(Evaluation $call): ?Term
    {
        $position = $this->sink->sqlParameter ?? 0;
        if (!in_array($position, $call->arguments, true)) {
            return null;
        }
        $statement = Record::term(Record::STATEMENT, [
            'sink' => Term::constant($this->sink->id),
            'at' => Record::at($call->source->path, $call->source->start, $call->source->line),
            'sql' => $call->input($position),
        ]);

        return Record::handle($this->sink->handleType ?? 'stdClass', $statement, $call->source->path, $call->source->start);
    }

    /**
     * The evaluator of a prepare call.
     */
    public function evaluator(): MicroEvaluator
    {
        return new MicroEvaluator('sql-catalog.' . $this->sink->id . '.' . strtolower($this->symbol), self::VERSION, EvaluationOperation::Function, $this->symbol, $this->prepare(...));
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
            'prepared' => Expression::receiver(),
            'values' => $this->argument($this->sink->valuesParameter),
            'bound' => Expression::state(Record::BOUND),
        ]))], reads: [Record::BOUND]);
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
