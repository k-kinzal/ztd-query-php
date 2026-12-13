<?php

declare(strict_types=1);

namespace SqlCatalog\Extension\Laravel;

use Deriver\Deriver\Evaluator\Call\State\StateSlot;
use Deriver\Deriver\Evaluator\Term;
use Override;
use SqlCatalog\Core\Extension\Model;
use SqlCatalog\Core\Extension\SinkCallKind;
use SqlCatalog\Core\Extension\SinkRole;
use SqlCatalog\Core\Extension\SinkSpec;
use SqlCatalog\Core\Sql\StatementKind;

/**
 * Laravel's raw SQL calls and Query Builder/Eloquent execution boundaries.
 *
 * @visibility root
 */
final class LaravelExtension implements Model\ModelProviderInterface
{
    /**
     * Supplies SQL policies independently of the framework model.
     */
    public function __construct(private readonly \SqlCatalog\Core\Sql\Dialects $dialects = new \SqlCatalog\Core\Sql\Dialects())
    {
    }

    private const FACADE = 'Illuminate\Support\Facades\DB';

    private const CONNECTION = 'Illuminate\Database\Connection';

    /**
     * The name the command line selects this extension by.
     */
    #[Override]
    public function name(): string
    {
        return 'laravel';
    }

    /**
     * What the extension covers.
     */
    #[Override]
    public function description(): string
    {
        return 'Laravel raw SQL, Query Builder and Eloquent';
    }

    /**
     * The Laravel calls that carry a statement.
     *
     * @return list<SinkSpec>
     */
    #[Override]
    public function sinks(): array
    {
        $sinks = [];
        foreach ($this->methods() as $method => $kind) {
            $sinks[] = new SinkSpec(
                'laravel.db.' . $method,
                SinkCallKind::StaticCall,
                self::FACADE,
                $method,
                SinkRole::Query,
                sqlParameter: 0,
                valuesParameter: 1,
                kind: $kind,
            );
            $sinks[] = new SinkSpec(
                'laravel.connection.' . $method,
                SinkCallKind::Method,
                self::CONNECTION,
                $method,
                SinkRole::Query,
                sqlParameter: 0,
                valuesParameter: 1,
                kind: $kind,
            );
        }

        foreach ($this->builderMethods() as $method => $kind) {
            foreach (['query' => 'Illuminate\\Database\\Query\\Builder', 'eloquent' => 'Illuminate\\Database\\Eloquent\\Builder', 'model' => 'Illuminate\\Database\\Eloquent\\Model'] as $type => $class) {
                $sinks[] = new SinkSpec('laravel.' . $type . '.' . $method, SinkCallKind::Method, $class, $method, SinkRole::Modelled, kind: $kind, model: 'laravel.builder');
            }
            $sinks[] = new SinkSpec('laravel.model.static.' . $method, SinkCallKind::StaticCall, 'Illuminate\\Database\\Eloquent\\Model', $method, SinkRole::Modelled, kind: $kind, model: 'laravel.builder');
        }

        return $sinks;
    }

    /**
     * The deriver models of the facade, the connections, both builders and the source's Eloquent models, and the compiler of what their query runs record.
     *
     * The operations recorded on a builder are lost, and the query it runs is
     * reported unknown, when the builder reaches code the analysis cannot
     * follow, such as a method the models do not know or a function without
     * source: that code may have changed the builder.
     */
    #[Override]
    public function models(Model\ModelContext $context): Model\ModelSet
    {
        $statements = array_values(array_filter($this->sinks(), static fn (SinkSpec $sink): bool => $sink->role === SinkRole::Query && $sink->callKind === SinkCallKind::Method));
        $registrations = new Plan\Registrations($context->index, $this->dialects, $this->builderMethods(), $statements);

        return new Model\ModelSet(
            calls: $registrations->evaluators($context->dialect),
            slots: [
                new StateSlot(Plan\BuilderPlans::OPS, 'array', Term::array([])),
                new StateSlot(Plan\BuilderPlans::MODEL, 'mixed', Term::constant(null)),
                new StateSlot(Plan\BuilderPlans::DEPTH, 'int', Term::constant(0)),
            ],
            compilers: [Plan\BuilderPlans::COMPILER => new BuilderCompiler($context->index, $this->dialects, $context->dialect)],
            ancestors: $this->ancestors(),
        );
    }

    /**
     * The framework classes that share the calls of the connection or of an Eloquent model, so a source class extending one is recognised.
     *
     * @return array<string, list<string>>
     */
    public function ancestors(): array
    {
        $ancestors = [];
        foreach (Plan\Registrations::CONNECTIONS as $class) {
            if ($class !== Plan\Registrations::CONNECTION) {
                $ancestors[$class] = [Plan\Registrations::CONNECTION];
            }
        }
        foreach (['Illuminate\\Foundation\\Auth\\User', 'Illuminate\\Database\\Eloquent\\Relations\\Pivot', 'Illuminate\\Database\\Eloquent\\Relations\\MorphPivot'] as $class) {
            $ancestors[$class] = [ModelMetadata::MODEL];
        }

        return $ancestors;
    }

    /**
     * Execution calls, including explicitly incomplete compound operations.
     *
     * @return array<string, StatementKind|null>
     */
    public function builderMethods(): array
    {
        $methods = array_fill_keys(['get', 'first', 'firstOrFail', 'find', 'findOrFail', 'sole', 'all', 'pluck', 'value', 'count', 'sum', 'avg', 'min', 'max', 'exists', 'doesntExist', 'paginate', 'simplePaginate', 'cursorPaginate', 'chunk', 'each', 'cursor', 'lazy'], StatementKind::Select);

        return $methods + [
            'insert' => StatementKind::Insert,
            'insertOrIgnore' => StatementKind::Insert,
            'insertGetId' => StatementKind::Insert,
            'upsert' => StatementKind::Insert,
            'update' => StatementKind::Update,
            'increment' => StatementKind::Update,
            'decrement' => StatementKind::Update,
            'delete' => StatementKind::Delete,
            'forceDelete' => StatementKind::Delete,
            'restore' => StatementKind::Update,
            'create' => StatementKind::Insert,
            'save' => null,
            'firstOrCreate' => null,
            'updateOrCreate' => null,
        ];
    }

    /**
     * The connection methods that take raw SQL, and the kind each implies.
     *
     * @return array<string, StatementKind|null>
     */
    public function methods(): array
    {
        return [
            'select' => StatementKind::Select,
            'selectOne' => StatementKind::Select,
            'scalar' => StatementKind::Select,
            'insert' => StatementKind::Insert,
            'update' => StatementKind::Update,
            'delete' => StatementKind::Delete,
            'statement' => null,
            'unprepared' => null,
        ];
    }

    /**
     * The extension declares no globals.
     *
     * @return array<string, string>
     */
    #[Override]
    public function globals(): array
    {
        return [];
    }
}
