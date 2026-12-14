<?php

declare(strict_types=1);

namespace SqlCatalog\Extension\Laravel;

use SqlCatalog\Core\Evaluation\ArrayEntry;
use SqlCatalog\Core\Evaluation\ArrayTerm;
use SqlCatalog\Core\Evaluation\Domain;
use SqlCatalog\Core\Evaluation\ObjectTerm;
use SqlCatalog\Core\Php\ProgramIndex;
use SqlCatalog\Core\Sql\Dialects;
use SqlCatalog\Extension\Laravel\Plan\BuilderPlans;

/**
 * Replays the operations recorded on a builder into the state of the query it builds.
 *
 * Each operation is the method called and the arguments it was given, in the
 * order the program made the calls, and the depth of the closure or local
 * scope it was made in. Operations whose names start with `@` are written by
 * the models themselves: the model a builder queries, the grammar of its
 * connection, the start of a nested closure or a local scope, the key a
 * `find()` looked up, and an effect the models do not follow. An operation
 * list that is not known, because code the analysis cannot see may have
 * changed the builder, leaves the query unknown rather than guessed.
 *
 * @visibility public
 *
 * @example Replaying `DB::table('users')`
 *     $table = \SqlCatalog\Core\Evaluation\Domain::of(new \SqlCatalog\Core\Evaluation\ArrayTerm([
 *         new \SqlCatalog\Core\Evaluation\ArrayEntry(\SqlCatalog\Core\Evaluation\Domain::literal('method'), \SqlCatalog\Core\Evaluation\Domain::literal('table')),
 *         new \SqlCatalog\Core\Evaluation\ArrayEntry(\SqlCatalog\Core\Evaluation\Domain::literal('args'), \SqlCatalog\Extension\Laravel\QueryState::list([\SqlCatalog\Core\Evaluation\Domain::literal('users')])),
 *     ]));
 *     $state = (new \SqlCatalog\Extension\Laravel\Operations(new \SqlCatalog\Core\Php\ProgramIndex(), new \SqlCatalog\Core\Sql\Dialects(), null))->replay(\SqlCatalog\Extension\Laravel\QueryState::list([$table]));
 *     $state->string('table') // => 'users'
 */
final class Operations
{
    /**
     * @param ProgramIndex $index The declarations of the analyzed source, for model metadata
     * @param Dialects $dialects The SQL grammars, by name
     * @param string|null $dialect The grammar of builders whose connection does not say
     */
    public function __construct(private readonly ProgramIndex $index, private readonly Dialects $dialects, private readonly ?string $dialect)
    {
    }

    /**
     * The state after every operation of a list, starting from the given state or an empty query.
     */
    public function replay(Domain $ops, ?QueryState $state = null): QueryState
    {
        $state ??= new QueryState(['dialect' => Domain::literal($this->dialect)]);
        $list = $ops->soleArray();
        if ($list === null || !$list->complete || $list->named() !== []) {
            return $state->reject('Laravel builder state is unknown: code the analysis cannot follow may have changed the builder');
        }

        return $this->run($list->positional(), $state);
    }

    /**
     * The state after a run of operations.
     *
     * A `@nest` or `@scope` operation starts a group: the operations after it
     * recorded deeper, while its closure or scope ran, are read together.
     *
     * @param list<Domain> $ops
     */
    public function run(array $ops, QueryState $state): QueryState
    {
        for ($index = 0; $index < count($ops); $index++) {
            $fields = $ops[$index]->soleArray()?->named() ?? [];
            $name = self::name($fields);
            if ($name !== '@nest' && $name !== '@scope') {
                $state = $this->apply($state, $ops[$index]);
                continue;
            }
            $end = self::closing($ops, $index);
            if ($end === null) {
                return $state->reject('Laravel closure or scope depth is unknown');
            }
            $group = array_slice($ops, $index + 1, $end - $index);
            $state = $name === '@nest' ? $this->nested($state, $fields, $group) : $this->scope($state, $group);
            $index = $end;
        }

        return $state;
    }

    /**
     * The position of the last operation of the group an operation starts, or null when a depth is unknown.
     *
     * @param list<Domain> $ops
     */
    public static function closing(array $ops, int $start): ?int
    {
        $depth = self::depth($ops[$start]);
        $end = $start;
        while ($depth !== null && isset($ops[$end + 1])) {
            $next = self::depth($ops[$end + 1]);
            if ($next === null) {
                return null;
            }
            if ($next <= $depth) {
                break;
            }
            $end++;
        }

        return $depth === null ? null : $end;
    }

    /**
     * How many closures and scopes deep an operation was recorded: 0 when it does not say, null when it is not known.
     */
    public static function depth(Domain $op): ?int
    {
        $depth = $op->soleArray()?->named()['depth'] ?? null;
        if ($depth === null) {
            return 0;
        }
        $value = $depth->soleLiteral()?->value;

        return is_int($value) ? $value : null;
    }

    /**
     * The method an operation names, or null when it is not known.
     *
     * @param array<string, Domain> $fields
     */
    public static function name(array $fields): ?string
    {
        $method = ($fields['method'] ?? Domain::literal(null))->soleLiteral()?->value;

        return is_string($method) ? $method : null;
    }

    /**
     * The state after one operation.
     */
    public function apply(QueryState $state, Domain $op): QueryState
    {
        $method = self::name($op->soleArray()?->named() ?? []);
        if ($method === null) {
            return $state->reject('Laravel builder operation is unknown');
        }
        $arguments = $this->arguments($op->soleArray()?->named()['args'] ?? QueryState::list([]));
        if ($arguments === null) {
            return $state->reject('Named or unpacked Laravel arguments are not modelled');
        }
        $method = strtolower($method);

        return $this->marker($state, $method, $arguments) ?? $this->mutate($state, $method, $arguments);
    }

    /**
     * The arguments of a call in order, or null when they are not all known by position.
     *
     * @return list<Domain>|null
     */
    public function arguments(Domain $arguments): ?array
    {
        $array = $arguments->soleArray();
        if ($array === null || !$array->complete || $array->named() !== []) {
            return null;
        }

        return array_map($this->value(...), $array->positional());
    }

    /**
     * An argument with every raw expression in it read as one.
     */
    public function value(Domain $value): Domain
    {
        $array = $value->soleArray();
        if ($array === null) {
            return $value;
        }
        $raw = $array->named()[BuilderPlans::RAW] ?? null;
        if ($raw !== null) {
            return Domain::of(new ObjectTerm(Grammar::EXPRESSION, state: (new QueryState(['sql' => $raw]))->array()));
        }

        return Domain::of(new ArrayTerm(array_map(fn (ArrayEntry $entry): ArrayEntry => new ArrayEntry($entry->key, $this->value($entry->value)), $array->entries), $array->complete));
    }

    /**
     * The effect of an operation the models write, or of a call that changes more than one clause; null for others.
     *
     * @param list<Domain> $arguments
     */
    public function marker(QueryState $state, string $method, array $arguments): ?QueryState
    {
        $grammar = $this->grammar($state);

        return match ($method) {
            '@model' => $this->model($state, $arguments),
            '@connection' => $state->with('dialect', $arguments[0] ?? Domain::literal(null)),
            '@nest', '@scope' => $state->reject('Laravel closure or scope is not well formed'),
            '@find' => (new SelectCompiler($grammar))->key($state, $arguments[0] ?? Domain::unknown()),
            '@unmodelled' => $state->reject((string) ($arguments[0] ?? Domain::literal('Unmodelled Laravel effect'))->soleLiteral()?->value),
            'table' => (new Clauses(new Grammar(null)))->from($state, $arguments)->with('key', Domain::literal('id')),
            'withtrashed', 'onlytrashed', 'withouttrashed' => $this->trashed($state, $method, $arguments),
            'with', 'withonly' => $state->string('model') === null ? $state->reject('Eager loading needs an Eloquent model') : $state->with('eager', Domain::literal(true)),
            'withoutglobalscopes' => $arguments === [] ? $state->with('trashed', Domain::literal('withtrashed')) : $state->reject('Removing chosen Eloquent global scopes is not modelled'),
            default => null,
        };
    }

    /**
     * A predicate, clause or limit, or a visible gap for a call the compiler does not know.
     *
     * @param list<Domain> $arguments
     */
    public function mutate(QueryState $state, string $method, array $arguments): QueryState
    {
        $grammar = $this->grammar($state);

        return (new Predicates($grammar))->apply($state, $method, $arguments)
            ?? (new Clauses($grammar))->apply($state, $method, $arguments)
            ?? $state->reject('Unmodelled Laravel effect: ' . $method);
    }

    /**
     * The query of an Eloquent model, from the metadata its class declares.
     *
     * @param list<Domain> $arguments
     */
    public function model(QueryState $state, array $arguments): QueryState
    {
        $class = ($arguments[0] ?? Domain::literal(null))->soleLiteral()?->value;

        return is_string($class) ? (new ModelMetadata($this->index))->state($class, $state->string('dialect')) : $state->reject('Eloquent model class is unknown');
    }

    /**
     * A local scope: the operations it recorded, then what it added and what was there before grouped when they hold an `or`, as Eloquent does.
     *
     * @param list<Domain> $ops The operations the scope recorded
     */
    public function scope(QueryState $state, array $ops): QueryState
    {
        $start = count($state->items('where'));
        $state = $this->run($ops, $state);

        return count($state->items('where')) > $start ? (new Predicates($this->grammar($state)))->regroup($state, $start) : $state;
    }

    /**
     * Which soft-deleted rows the query includes: the global scope is removed, and `onlyTrashed()` and `withoutTrashed()` add their own test where they are called.
     *
     * @param list<Domain> $arguments
     */
    public function trashed(QueryState $state, string $method, array $arguments): QueryState
    {
        if ($arguments !== [] || $state->get('softDeletes')->soleLiteral()?->value !== true) {
            return $state->reject('Laravel ' . $method . ' is not modelled here');
        }

        $state = $state->with('trashed', Domain::literal('withtrashed'));
        if ($method === 'withtrashed') {
            return $state;
        }
        $column = $state->get('table')->concat(Domain::literal('.'))->concat($state->get('deletedColumn'));

        return (new Predicates($this->grammar($state)))->nulls($state, [$column], 'and', $method === 'onlytrashed');
    }

    /**
     * A `where()` given a closure: the predicates the closure added, as one group joined with the call's boolean.
     *
     * Only the predicates are kept, as Laravel keeps only the predicates of
     * the builder it gives the closure.
     *
     * @param array<string, Domain> $fields The `@nest` operation: the call's arguments, and its method under `boolean`
     * @param list<Domain> $ops The operations the closure recorded
     */
    public function nested(QueryState $state, array $fields, array $ops): QueryState
    {
        $method = strtolower((string) ($fields['boolean'] ?? Domain::literal(''))->soleLiteral()?->value);
        $arguments = $this->arguments($fields['args'] ?? QueryState::list([]));
        if ($arguments === null || count($arguments) !== 1 || !in_array($method, ['where', 'orwhere'], true)) {
            return $state->reject('Laravel nested predicate overload is not modelled');
        }
        $empty = QueryState::list([]);
        $inner = $this->run($ops, $state->with('where', $empty)->with('whereParts', $empty)->with('whereBooleans', $empty)->with('whereBindings', $empty));
        if (isset($inner->fields['problem']) && !isset($state->fields['problem'])) {
            return $state->reject('Nested Laravel predicate has unmodelled effects');
        }
        if ($inner->items('where') === []) {
            return $state;
        }
        $grammar = $this->grammar($state);
        $group = Domain::literal('(')->concat($grammar->join($inner->items('where'), ' '))->concat(Domain::literal(')'));

        return (new Predicates($grammar))->add($state, $group, $inner->items('whereBindings'), $method === 'orwhere' ? 'or' : 'and');
    }

    /**
     * The grammar of the state's dialect.
     */
    public function grammar(QueryState $state): Grammar
    {
        return new Grammar($this->dialects->find($state->string('dialect')));
    }
}
