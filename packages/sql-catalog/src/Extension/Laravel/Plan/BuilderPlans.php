<?php

declare(strict_types=1);

namespace SqlCatalog\Extension\Laravel\Plan;

use Deriver\Deriver\Evaluator\Call\Plan\Action;
use Deriver\Deriver\Evaluator\Call\Plan\CallArgument;
use Deriver\Deriver\Evaluator\Call\Plan\Expression;
use Deriver\Deriver\Evaluator\Call\Plan\ExpressionKind;
use Deriver\Deriver\Evaluator\Call\Plan\Location\LocationRef;
use Deriver\Deriver\Evaluator\Call\Plan\SemanticPlan;
use Deriver\Deriver\Evaluator\Term;
use SqlCatalog\Core\Analysis\Record;

/**
 * The plan actions that model Laravel's query builders for the deriver.
 *
 * A builder keeps the calls made on it as a list of operations in the
 * `laravel.ops` state slot, each an array of the method name, the arguments
 * as they were passed, and the depth of the closure or local scope the call
 * was made in. Nothing is compiled while the program is followed: a call
 * that runs the query returns a `model` record with the operations, the call
 * and its arguments, and the record compiler turns them into the statement
 * and the values bound to it. Values therefore stay values, paired with the
 * branches that chose them.
 *
 * @visibility public
 *
 * @example The state a `where` call reads: the operations so far and the depth to record it at
 *     $plans = new \SqlCatalog\Extension\Laravel\Plan\BuilderPlans();
 *     $plans->mutate('where', \Deriver\Deriver\Evaluator\Call\Plan\Expression::receiver())->reads // => ['laravel.ops', 'laravel.depth']
 */
final class BuilderPlans
{
    /**
     * The state slot holding the operations applied to a builder.
     */
    public const OPS = 'laravel.ops';

    /**
     * The state slot holding how many closures and scopes deep the calls on a builder are being made.
     */
    public const DEPTH = 'laravel.depth';

    /**
     * The state slot holding the Eloquent model class a builder queries, or null.
     */
    public const MODEL = 'laravel.model';

    /**
     * The key marking an array that stands for a raw expression made by `DB::raw()`.
     */
    public const RAW = '@laravel-raw';

    /**
     * The query builder class.
     */
    public const QUERY = 'Illuminate\Database\Query\Builder';

    /**
     * The Eloquent builder class.
     */
    public const ELOQUENT = 'Illuminate\Database\Eloquent\Builder';

    /**
     * The local the plans allocate a new builder in.
     */
    public const BUILDER = '@builder';

    /**
     * The compiler key of the records the plans return.
     */
    public const COMPILER = 'laravel.builder';

    /**
     * The actions allocating a new builder with its first operations and model.
     *
     * @param list<array<string, mixed>> $ops The operations the builder starts with
     * @return list<Action>
     */
    public function start(string $class, array $ops, ?string $model): array
    {
        $builder = Expression::parameter(self::BUILDER);

        return [
            Action::allocate(self::BUILDER, Expression::literal(Term::constant($class))),
            Action::write(self::OPS, Expression::literal(Term::fromNative($ops)), $builder),
            Action::write(self::MODEL, Expression::literal(Term::constant($model)), $builder),
        ];
    }

    /**
     * A call that records itself on the builder and returns it.
     *
     * @param list<Action> $before
     */
    public function mutate(string $method, Expression $receiver, array $before = []): SemanticPlan
    {
        $actions = [...$before, $this->append($receiver, $this->op($method, Expression::parameter('args'), $receiver)), Action::returns($receiver)];

        return new SemanticPlan($actions, [self::OPS, self::DEPTH], [self::OPS, self::MODEL]);
    }

    /**
     * A call that returns the builder as it is.
     *
     * @param list<Action> $before
     */
    public function identity(Expression $receiver, array $before = []): SemanticPlan
    {
        return new SemanticPlan([...$before, Action::returns($receiver)], [], [self::OPS, self::MODEL]);
    }

    /**
     * A `where` or `orWhere` given a closure: the closure runs on the builder one level deeper, and the compiler groups the predicates it adds.
     *
     * Laravel gives the closure a fresh builder and keeps only its predicates.
     * The plan runs it on the same builder, raising the depth every operation
     * is recorded at while it runs; the compiler replays the deeper
     * operations on a fresh query and keeps only its predicates, as Laravel
     * does. Ending the group with an operation written after the callback
     * would not work: the deriver does not let a plan read a slot the
     * callback wrote.
     *
     * @param list<Action> $before
     */
    public function nested(string $method, Expression $receiver, array $before = []): SemanticPlan
    {
        $closure = new Expression(ExpressionKind::ArrayRead, '', [Expression::parameter('args'), Expression::literal(Term::constant(0))]);
        $start = Record::set($this->op('@nest', Expression::parameter('args'), $receiver), Expression::literal(Term::constant('boolean')), Expression::literal(Term::constant($method)));

        return $this->deeper($receiver, $start, Action::callback('@result', $closure, [$receiver]), $before);
    }

    /**
     * `when()` or `unless()`: the callback runs on the builder in one branch, the default callback in the other.
     *
     * Laravel returns what the callback returns unless it is null; the plan
     * returns the builder, which is what the callbacks return in practice.
     *
     * @param bool|null $fallback Whether a default callback was given; null when it is not known, and the plan then checks it
     * @param list<Action> $before
     */
    public function conditional(bool $unless, Expression $receiver, array $before = [], ?bool $fallback = null): SemanticPlan
    {
        $value = Expression::parameter('value');
        $apply = [Action::callback('@applied', Expression::parameter('callback'), [$receiver, $value])];
        $default = [Action::callback('@otherwise', Expression::parameter('default'), [$receiver, $value])];
        $given = Expression::binary('!==', Expression::parameter('default'), Expression::literal(Term::constant(null)));
        $otherwise = match ($fallback) {
            true => $default,
            false => [],
            null => [Action::choice($given, $default, [])],
        };

        return new SemanticPlan([
            ...$before,
            Action::choice($value, $unless ? $otherwise : $apply, $unless ? $apply : $otherwise),
            Action::returns($receiver),
        ], [self::OPS, self::MODEL, self::DEPTH], [self::OPS, self::MODEL]);
    }

    /**
     * A local scope of an Eloquent model, run on the builder one level deeper so the compiler can group what it adds.
     *
     * The scope method is called as `Model::scopeName`, with the model class
     * the builder keeps, so `$this` is not bound inside it.
     *
     * @param list<Action> $before
     */
    public function scope(string $scope, Expression $receiver, array $before = []): SemanticPlan
    {
        $callable = Expression::binary('.', Expression::state(self::MODEL, $receiver), Expression::literal(Term::constant('::' . $scope)));
        $invoke = Action::invoke('@scoped', $callable, [new CallArgument($receiver), new CallArgument(Expression::parameter('args'), unpack: true)]);

        return $this->deeper($receiver, $this->op('@scope', Expression::literal(Term::array([])), $receiver), $invoke, $before);
    }

    /**
     * The plan recording a group's first operation, then running a call with the builder's depth raised by one.
     *
     * @param list<Action> $before
     */
    public function deeper(Expression $receiver, Expression $start, Action $call, array $before): SemanticPlan
    {
        $depth = Expression::state(self::DEPTH, $receiver);

        return new SemanticPlan([
            ...$before,
            $this->append($receiver, $start),
            Action::assign(LocationRef::parameter('@depth'), $depth),
            Action::write(self::DEPTH, Expression::binary('+', $depth, Expression::literal(Term::constant(1))), $receiver),
            $call,
            Action::write(self::DEPTH, Expression::parameter('@depth'), $receiver),
            Action::returns($receiver),
        ], [self::OPS, self::MODEL, self::DEPTH], [self::OPS, self::MODEL, self::DEPTH, 'parameter:@depth']);
    }

    /**
     * A call that runs the query: it returns the record of what is sent, then leaves its lasting effect on the builder.
     *
     * @param array<string, mixed>|null $effect The operation the call leaves on the builder, such as the limit `first()` sets; without `args`, the call's own arguments
     * @param list<Action> $before
     */
    public function terminal(string $method, string $sink, Term $at, ?array $effect, Expression $receiver, array $before = []): SemanticPlan
    {
        $payload = Record::set(Expression::literal(Term::array([])), Expression::literal(Term::constant('ops')), Expression::state(self::OPS, $receiver));
        $payload = Record::set(Record::set($payload, Expression::literal(Term::constant('method')), Expression::literal(Term::constant($method))), Expression::literal(Term::constant('args')), Expression::parameter('args'));
        $record = Record::expression(Record::MODEL, [
            'sink' => Expression::literal(Term::constant($sink)),
            'at' => Expression::literal($at),
            'model' => Expression::literal(Term::constant(self::COMPILER)),
            'payload' => $payload,
        ]);
        $actions = [...$before, Action::assign(LocationRef::parameter('@record'), $record)];
        if ($effect !== null) {
            $name = is_string($effect['method'] ?? null) ? $effect['method'] : '@unmodelled';
            $arguments = isset($effect['args']) ? Expression::literal(Term::fromNative($effect['args'])) : Expression::parameter('args');
            $actions[] = $this->append($receiver, $this->op($name, $arguments, $receiver));
        }
        $actions[] = Action::returns(Expression::parameter('@record'));

        return new SemanticPlan($actions, [self::OPS, self::DEPTH], [self::OPS, self::MODEL, 'parameter:@record']);
    }

    /**
     * `DB::raw()`: an array marking the expression, which the compiler writes into the statement as it is.
     */
    public function raw(): SemanticPlan
    {
        return new SemanticPlan([Action::returns(Record::set(Expression::literal(Term::array([])), Expression::literal(Term::constant(self::RAW)), Expression::parameter('value')))]);
    }

    /**
     * A new object of a class, such as the connection `DB::connection()` returns.
     */
    public function instance(string $class): SemanticPlan
    {
        return new SemanticPlan([Action::allocate('@instance', Expression::literal(Term::constant($class))), Action::returns(Expression::parameter('@instance'))]);
    }

    /**
     * The action appending one operation to a builder.
     */
    public function append(Expression $receiver, Expression $op): Action
    {
        return Action::write(self::OPS, Record::append(Expression::state(self::OPS, $receiver), $op), $receiver);
    }

    /**
     * An operation: the method, its arguments, and the depth of the closures or scopes it was recorded in.
     */
    public function op(string $method, Expression $arguments, Expression $receiver): Expression
    {
        $op = Record::set(Expression::literal(Term::array([])), Expression::literal(Term::constant('method')), Expression::literal(Term::constant($method)));

        return Record::set(Record::set($op, Expression::literal(Term::constant('args')), $arguments), Expression::literal(Term::constant('depth')), Expression::state(self::DEPTH, $receiver));
    }
}
