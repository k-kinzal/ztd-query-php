<?php

declare(strict_types=1);

namespace SqlCatalog\Extension\Laravel\Plan;

use Deriver\Deriver\Evaluator\Call\ArgumentDemand;
use Deriver\Deriver\Evaluator\Call\CallDecision;
use Deriver\Deriver\Evaluator\Call\CallDescription;
use Deriver\Deriver\Evaluator\Call\CallDescriptor;
use Deriver\Deriver\Evaluator\Call\Plan\Action;
use Deriver\Deriver\Evaluator\Call\Plan\Expression;
use Deriver\Deriver\Evaluator\Call\Plan\SemanticPlan;
use Deriver\Deriver\Evaluator\Declaration\Parameter;
use Deriver\Deriver\Evaluator\Declaration\Signature;
use Deriver\Deriver\Evaluator\Term;
use Deriver\Deriver\Evaluator\TermKind;
use Override;
use SqlCatalog\Core\Analysis\Record;

/**
 * The deriver model of one Laravel method under one symbol, such as `Illuminate\Database\Query\Builder::where`.
 *
 * A call written on a class rather than a builder, such as `DB::table()` or
 * `User::where()`, starts by allocating the builder it forwards to. A
 * `where()` or `orWhere()` given a closure runs the closure on the builder one
 * level deeper, and the compiler reads what it records as one group; to tell,
 * the model asks for the arguments before it picks its plan. `when()` and
 * `unless()` ask for their default callback, so a call without one does not
 * get a branch for it.
 *
 * @visibility public
 *
 * @example Modelling `where()` on the query builder
 *     $call = new \SqlCatalog\Extension\Laravel\Plan\BuilderCall('Illuminate\Database\Query\Builder::where', 'where', \SqlCatalog\Extension\Laravel\Plan\CallRole::Mutate);
 *     $call->descriptor()->id // => 'sql-catalog.laravel.illuminate\database\query\builder::where'
 */
final class BuilderCall implements ArgumentDemand
{
    /**
     * The version of the plans; change it when what they record changes.
     */
    public const VERSION = '1';

    /**
     * The methods that take a closure of nested predicates as their first argument.
     */
    private const NESTING = ['where', 'orwhere'];

    /**
     * @param string $symbol The function or `Class::method` the model is registered for
     * @param string $method The Laravel method it stands for
     * @param CallRole $role What the call does
     * @param array{class: string, ops: list<array<string, mixed>>, model: string|null}|null $start The builder a call on a class allocates first, or null for a call on a builder
     * @param string $sink The sink a query run reports
     * @param string $result The class of the object a call returns, such as the connection of `DB::connection()`
     * @param array<string, mixed>|null $effect The operation a query run leaves on the builder
     * @param string $scope The model method a local scope runs
     */
    public function __construct(
        public readonly string $symbol,
        public readonly string $method,
        public readonly CallRole $role,
        public readonly ?array $start = null,
        public readonly string $sink = '',
        public readonly string $result = 'stdClass',
        public readonly ?array $effect = null,
        public readonly string $scope = '',
    ) {
    }

    /**
     * The identity, symbol and signature the model is registered under.
     */
    #[Override]
    public function descriptor(): CallDescriptor
    {
        return new CallDescriptor('sql-catalog.laravel.' . strtolower($this->symbol), self::VERSION, $this->symbol, $this->signature());
    }

    /**
     * The arguments needed to choose the plan: the default callback of `when()` and `unless()`, and the arguments of a method that may be given a closure.
     *
     * @return list<string>
     */
    #[Override]
    public function demand(CallDescription $call): array
    {
        return match (true) {
            $this->role === CallRole::When, $this->role === CallRole::Unless => ['default'],
            $this->role === CallRole::Mutate && in_array(strtolower($this->method), self::NESTING, true) => ['args'],
            default => [],
        };
    }

    /**
     * The plan of one call.
     */
    #[Override]
    public function evaluate(CallDescription $call): CallDecision
    {
        $before = $this->start === null ? [] : (new BuilderPlans())->start($this->start['class'], $this->start['ops'], $this->start['model']);
        $receiver = $this->start === null ? Expression::receiver() : Expression::parameter(BuilderPlans::BUILDER);

        return CallDecision::handled($this->plan($call, $receiver, $before));
    }

    /**
     * The plan of one call on the given builder.
     *
     * @param list<Action> $before The actions allocating the builder, when the call makes one
     */
    public function plan(CallDescription $call, Expression $receiver, array $before): SemanticPlan
    {
        $plans = new BuilderPlans();

        return match ($this->role) {
            CallRole::Mutate => $this->nests($call) ? $plans->nested($this->method, $receiver, $before) : $plans->mutate($this->method, $receiver, $before),
            CallRole::Identity => $plans->identity($receiver, $before),
            CallRole::When, CallRole::Unless => $plans->conditional($this->role === CallRole::Unless, $receiver, $before, $this->fallback($call)),
            CallRole::Scope => $plans->scope($this->scope, $receiver, $before),
            CallRole::Terminal => $plans->terminal($this->method, $this->sink, $this->at($call), $this->effect, $receiver, $before),
            CallRole::Raw => $plans->raw(),
            CallRole::Connection => $plans->instance($this->result),
        };
    }

    /**
     * Whether `when()` or `unless()` was given a default callback: true or false when the argument shows it, null when it does not.
     */
    public function fallback(CallDescription $call): ?bool
    {
        $default = $call->arguments->arguments['default'] ?? null;
        if ($default === null || $default->supplied === false || ($default->value->kind === TermKind::Constant && $default->value->literal === null)) {
            return $default === null ? null : false;
        }

        return in_array($default->value->kind, [TermKind::Closure, TermKind::Callable], true) ? true : null;
    }

    /**
     * Whether the first argument is a closure of nested predicates.
     *
     * The deriver gives a demanded variadic parameter the first argument; an
     * array of the arguments is read the same way.
     */
    public function nests(CallDescription $call): bool
    {
        $value = $call->arguments->arguments['args']->value ?? null;
        $first = $value?->kind === TermKind::Array ? ($value->operands[0] ?? null) : $value;

        return $first !== null && in_array($first->kind, [TermKind::Closure, TermKind::Callable], true);
    }

    /**
     * Where the call is, for the record of a query run.
     */
    public function at(CallDescription $call): Term
    {
        $source = $call->source;

        return $source === null ? Term::constant(null) : Record::at($source->path, $source->start, $source->line);
    }

    /**
     * The parameters: the value and callbacks of `when()`, the value of `raw()`, otherwise every argument as `args`.
     */
    public function signature(): Signature
    {
        return match ($this->role) {
            CallRole::When, CallRole::Unless => new Signature([new Parameter('value'), new Parameter('callback', default: Term::constant(null)), new Parameter('default', default: Term::constant(null))]),
            CallRole::Raw => new Signature([new Parameter('value')]),
            CallRole::Mutate, CallRole::Identity, CallRole::Scope, CallRole::Terminal, CallRole::Connection => new Signature([new Parameter('args', variadic: true)]),
        };
    }
}
