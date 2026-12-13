<?php

declare(strict_types=1);

namespace SqlCatalog\Extension\Laravel\Plan;

use Deriver\Deriver\Evaluator\Call\CallEvaluator;
use SqlCatalog\Core\Analysis\Sink\SinkCall;
use SqlCatalog\Core\Extension\SinkSpec;
use SqlCatalog\Core\Php\ProgramIndex;
use SqlCatalog\Core\Sql\Dialects;
use SqlCatalog\Extension\Laravel\ModelMetadata;

/**
 * Every symbol a Laravel call is modelled under for one analyzed source tree.
 *
 * The deriver dispatches a call by the class it is made on, so a model is
 * registered on each class a call can be written against: the facade, the
 * connections, both builders, and every Eloquent model class the source
 * declares. A model class gets no model for a method it, or a class it extends
 * in the source, declares itself; that method is followed as written.
 *
 * @visibility public
 *
 * @example The models of `DB::table()` and the builder methods
 *     $registrations = new \SqlCatalog\Extension\Laravel\Plan\Registrations(new \SqlCatalog\Core\Php\ProgramIndex(), new \SqlCatalog\Core\Sql\Dialects(), ['get' => \SqlCatalog\Core\Sql\StatementKind::Select]);
 *     in_array('Illuminate\Support\Facades\DB::table', array_map(static fn (\Deriver\Deriver\Evaluator\Call\CallEvaluator $call): string => $call->descriptor()->symbol, $registrations->evaluators(null)), true) // => true
 */
final class Registrations
{
    /**
     * The facade the static database calls are written on.
     */
    public const FACADE = 'Illuminate\Support\Facades\DB';

    /**
     * The connection class.
     */
    public const CONNECTION = 'Illuminate\Database\Connection';

    /**
     * The framework classes and contracts that share the connection's calls.
     */
    public const CONNECTIONS = [
        self::CONNECTION,
        'Illuminate\Database\MySqlConnection',
        'Illuminate\Database\MariaDbConnection',
        'Illuminate\Database\PostgresConnection',
        'Illuminate\Database\SQLiteConnection',
        'Illuminate\Database\SqlServerConnection',
        'Illuminate\Database\ConnectionInterface',
        'Illuminate\Database\DatabaseManager',
        'Illuminate\Database\ConnectionResolverInterface',
    ];

    /**
     * The builder methods that record themselves, as Laravel spells them.
     */
    public const MUTATORS = [
        'where', 'orWhere', 'whereNull', 'orWhereNull', 'whereNotNull', 'orWhereNotNull', 'whereIn', 'orWhereIn', 'whereNotIn', 'orWhereNotIn',
        'whereBetween', 'orWhereBetween', 'whereNotBetween', 'orWhereNotBetween', 'whereColumn', 'orWhereColumn', 'whereRaw', 'orWhereRaw',
        'select', 'addSelect', 'selectRaw', 'from', 'orderBy', 'orderByDesc', 'latest', 'oldest', 'orderByRaw', 'groupBy', 'having', 'orHaving',
        'havingRaw', 'orHavingRaw', 'limit', 'take', 'offset', 'skip', 'distinct', 'join', 'leftJoin', 'rightJoin',
        'withTrashed', 'onlyTrashed', 'withoutTrashed', 'with', 'withOnly', 'withoutGlobalScopes',
    ];

    /**
     * The model methods that work on one loaded row rather than forwarding to a builder.
     */
    public const INSTANCE_WRITES = ['save', 'update', 'delete', 'increment', 'decrement', 'forceDelete', 'restore'];

    /**
     * @param array<string, \SqlCatalog\Core\Sql\StatementKind|null> $terminals The methods that run the query
     * @param list<SinkSpec> $statements The raw SQL calls of the connection, modelled on the classes that share them
     */
    public function __construct(private readonly ProgramIndex $index, private readonly Dialects $dialects, private readonly array $terminals, private readonly array $statements = [])
    {
    }

    /**
     * The models of every symbol, at most one per symbol.
     *
     * @param string|null $dialect The SQL grammar selected for builders whose connection does not say
     * @return list<CallEvaluator>
     */
    public function evaluators(?string $dialect): array
    {
        $calls = array_merge(
            $this->facade(),
            $this->builder(BuilderPlans::QUERY, 'laravel.query.', null),
            $this->builder(BuilderPlans::ELOQUENT, 'laravel.eloquent.', null),
            $this->scopes(BuilderPlans::ELOQUENT, null),
        );
        foreach ($this->connectionClasses() as $class) {
            $calls = array_merge($calls, $this->connection($class, $this->dialects->connection($this->dialectClass($class), $dialect)), $this->aliases($class));
        }
        foreach ($this->modelClasses() as $class) {
            $calls = array_merge($calls, $this->model($class));
        }
        $unique = [];
        foreach ($calls as $call) {
            $unique[strtolower($call->descriptor()->symbol)] ??= $call;
        }

        return array_values($unique);
    }

    /**
     * The calls written on the `DB` facade.
     *
     * @return list<BuilderCall>
     */
    public function facade(): array
    {
        $start = ['class' => BuilderPlans::QUERY, 'ops' => [], 'model' => null];

        return [
            new BuilderCall(self::FACADE . '::table', 'table', CallRole::Mutate, $start),
            new BuilderCall(self::FACADE . '::query', 'query', CallRole::Identity, $start),
            new BuilderCall(self::FACADE . '::raw', 'raw', CallRole::Raw),
            new BuilderCall(self::FACADE . '::connection', 'connection', CallRole::Connection, result: self::CONNECTION),
        ];
    }

    /**
     * The builder calls of one connection class, whose statements use its grammar.
     *
     * @return list<BuilderCall>
     */
    public function connection(string $class, ?string $dialect): array
    {
        $start = ['class' => BuilderPlans::QUERY, 'ops' => $dialect === null ? [] : [['method' => '@connection', 'args' => [$dialect]]], 'model' => null];

        return [
            new BuilderCall($class . '::table', 'table', CallRole::Mutate, $start),
            new BuilderCall($class . '::query', 'query', CallRole::Identity, $start),
            new BuilderCall($class . '::raw', 'raw', CallRole::Raw),
        ];
    }

    /**
     * The raw SQL calls of a framework class that shares the connection's, such as `MySqlConnection::select()`.
     *
     * A class the source declares is left to the core, which models the
     * connection's calls on every source class extending one of the
     * framework's.
     *
     * @return list<SinkCall>
     */
    public function aliases(string $class): array
    {
        if ($class === self::CONNECTION || !in_array($class, self::CONNECTIONS, true)) {
            return [];
        }

        return array_map(static fn (SinkSpec $sink): SinkCall => new SinkCall($sink, $class . '::' . $sink->name), $this->statements);
    }

    /**
     * The calls of one builder class, or of a model class forwarding to a new builder.
     *
     * @param array{class: string, ops: list<array<string, mixed>>, model: string|null}|null $start
     * @return list<BuilderCall>
     */
    public function builder(string $class, string $sink, ?array $start): array
    {
        $calls = [];
        foreach (self::MUTATORS as $method) {
            $calls[] = new BuilderCall($class . '::' . $method, $method, CallRole::Mutate, $start);
        }
        $calls[] = new BuilderCall($class . '::when', 'when', CallRole::When, $start);
        $calls[] = new BuilderCall($class . '::unless', 'unless', CallRole::Unless, $start);
        foreach (['toBase', 'getQuery'] as $method) {
            $calls[] = new BuilderCall($class . '::' . $method, $method, CallRole::Identity, $start);
        }
        foreach (array_keys($this->terminals) as $method) {
            $calls[] = new BuilderCall($class . '::' . $method, $method, CallRole::Terminal, $start, $sink . $method, effect: $this->effect($method));
        }

        return $calls;
    }

    /**
     * The calls of one Eloquent model class: its methods forward to a new builder for the model.
     *
     * @return list<BuilderCall>
     */
    public function model(string $class): array
    {
        $start = ['class' => BuilderPlans::ELOQUENT, 'ops' => [['method' => '@model', 'args' => [$class]]], 'model' => $class];
        $calls = $this->scopes($class, $start);
        foreach (['query', 'newQuery', 'newModelQuery'] as $method) {
            $calls[] = new BuilderCall($class . '::' . $method, $method, CallRole::Identity, $start);
        }
        $instance = ['class' => BuilderPlans::ELOQUENT, 'ops' => [...$start['ops'], ['method' => '@unmodelled', 'args' => ['Eloquent model instance writes are not modelled']]], 'model' => $class];
        foreach (self::INSTANCE_WRITES as $method) {
            $calls[] = new BuilderCall($class . '::' . $method, $method, CallRole::Terminal, $instance, 'laravel.model.' . $method);
        }
        array_push($calls, ...$this->builder($class, 'laravel.model.static.', $start));
        $declared = [];
        foreach ($this->index->lineage($class) as $shape) {
            $declared += $shape->methods;
        }

        return array_values(array_filter($calls, static fn (BuilderCall $call): bool => !isset($declared[strtolower($call->method)])));
    }

    /**
     * The local scopes of the models, callable on a model class or on an Eloquent builder.
     *
     * @param array{class: string, ops: list<array<string, mixed>>, model: string|null}|null $start
     * @return list<BuilderCall>
     */
    public function scopes(string $class, ?array $start): array
    {
        $calls = [];
        foreach ($start === null ? $this->modelClasses() : [$class] as $model) {
            foreach ($this->index->lineage($model) as $shape) {
                foreach ($shape->methods as $method) {
                    if (strlen($method->name) > 5 && strncasecmp($method->name, 'scope', 5) === 0) {
                        $name = lcfirst(substr($method->name, 5));
                        $calls[] = new BuilderCall($class . '::' . $name, $name, CallRole::Scope, $start, scope: $method->name);
                    }
                }
            }
        }

        return $calls;
    }

    /**
     * The lasting effect of a query run on its builder: the limit or key a read adds, or a mark that later statements are unknown.
     *
     * @return array<string, mixed>|null
     */
    public function effect(string $method): ?array
    {
        return match ($method) {
            'first', 'firstOrFail', 'value' => ['method' => 'limit', 'args' => [1]],
            'sole' => ['method' => 'limit', 'args' => [2]],
            'find', 'findOrFail' => ['method' => '@find'],
            'get', 'all', 'pluck', 'count', 'sum', 'avg', 'min', 'max', 'exists', 'doesntExist', 'insert', 'insertOrIgnore', 'insertGetId',
            'update', 'increment', 'decrement', 'delete', 'cursor', 'lazy', 'chunk', 'each', 'paginate', 'simplePaginate' => null,
            default => ['method' => '@unmodelled', 'args' => ['Unmodelled Laravel execution effects: ' . $method]],
        };
    }

    /**
     * The connection classes: the framework's and those the source declares on top of them.
     *
     * @return list<string>
     */
    public function connectionClasses(): array
    {
        $classes = self::CONNECTIONS;
        foreach ($this->index->classes as $shape) {
            foreach (self::CONNECTIONS as $connection) {
                if ($this->index->isInstanceOf($shape->name, $connection)) {
                    $classes[] = $shape->name;
                    break;
                }
            }
        }

        return $classes;
    }

    /**
     * The nearest class in a connection class's ancestry whose grammar is known, or the class itself.
     */
    public function dialectClass(string $class): string
    {
        $queue = [$class];
        $seen = [];
        while ($queue !== []) {
            $current = ltrim(array_shift($queue), '\\');
            if ($this->dialects->hasConnection($current)) {
                return $current;
            }
            if (isset($seen[strtolower($current)])) {
                continue;
            }
            $seen[strtolower($current)] = true;
            array_push($queue, ...($this->index->findClass($current)?->ancestors() ?? []));
        }

        return $class;
    }

    /**
     * The Eloquent model classes the source declares.
     *
     * @return list<string>
     */
    public function modelClasses(): array
    {
        $metadata = new ModelMetadata($this->index);
        $models = [];
        foreach ($this->index->classes as $shape) {
            if ($metadata->recognizes($shape->name) && !str_starts_with($shape->name, 'Illuminate\\')) {
                $models[] = $shape->name;
            }
        }

        return $models;
    }
}
