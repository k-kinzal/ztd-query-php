<?php

declare(strict_types=1);

namespace SqlCatalog\Core\Analysis\Sink;

use Deriver\Deriver\Evaluator\Call\CallEvaluator;
use Deriver\Deriver\Evaluator\Call\State\InvalidationPolicy;
use Deriver\Deriver\Evaluator\Call\State\StateSlot;
use Deriver\Deriver\Evaluator\Declaration\DeclarationLookup;
use Deriver\Deriver\Evaluator\Term;
use SqlCatalog\Core\Analysis\Record;
use SqlCatalog\Core\Extension\SinkCallKind;
use SqlCatalog\Core\Extension\SinkRole;
use SqlCatalog\Core\Extension\SinkSpec;

/**
 * The deriver models of the database calls the enabled extensions recognise.
 *
 * A method is modelled on the class the extension names and on every class in
 * the analyzed source that extends it without declaring the method itself, so
 * a call on an application subclass of `PDO` is still recognised.
 *
 * @visibility public
 *
 * @example The calls written with a sink's name
 *     $spec = new \SqlCatalog\Core\Extension\SinkSpec('pdo.query', \SqlCatalog\Core\Extension\SinkCallKind::Method, 'PDO', 'query', \SqlCatalog\Core\Extension\SinkRole::Query, sqlParameter: 0);
 *     (new \SqlCatalog\Core\Analysis\Sink\SinkModels([$spec]))->names() // => ['query']
 */
final class SinkModels
{
    /**
     * @param list<SinkSpec> $sinks
     * @param array<string, list<string>> $ancestors Classes outside the analyzed source that a class extends, by class
     */
    public function __construct(public readonly array $sinks, private readonly array $ancestors = [])
    {
    }

    /**
     * The plans of every sink, under each symbol it can be reached by.
     *
     * @return list<CallEvaluator>
     */
    public function evaluators(DeclarationLookup $declarations): array
    {
        $evaluators = [];
        foreach ($this->sinks as $sink) {
            if ($sink->role === SinkRole::Modelled) {
                continue;
            }
            foreach ($this->symbols($sink, $declarations) as $symbol) {
                $evaluators[strtolower($symbol)] ??= new SinkCall($sink, $symbol);
            }
        }

        return array_values($evaluators);
    }

    /**
     * The symbols a sink is reached by: its own, and those of source subclasses that inherit it.
     *
     * @return list<string>
     */
    public function symbols(SinkSpec $sink, DeclarationLookup $declarations): array
    {
        if ($sink->callKind === SinkCallKind::FunctionCall || $sink->receiverType === null) {
            return [$sink->name];
        }
        $symbols = [$sink->receiverType . '::' . $sink->name];
        foreach ($this->classes($declarations) as $class) {
            if ($this->inherits($class, $sink->receiverType, $sink->name, $declarations)) {
                $symbols[] = $class . '::' . $sink->name;
            }
        }

        return $symbols;
    }

    /**
     * Whether a source class reaches a library class's method without declaring its own.
     */
    public function inherits(string $class, string $expected, string $method, DeclarationLookup $declarations): bool
    {
        $seen = [];
        $current = $class;
        while ($current !== '' && !isset($seen[strtolower($current)])) {
            $seen[strtolower($current)] = true;
            if (strcasecmp($current, $expected) === 0 || in_array(strtolower($expected), array_map(strtolower(...), $this->ancestors[$current] ?? []), true)) {
                return true;
            }
            $metadata = $declarations->class($current);
            if ($metadata === null) {
                return false;
            }
            if (isset($metadata->methods[strtolower($method)])) {
                return false;
            }
            foreach ($metadata->interfaces as $interface) {
                if (strcasecmp($interface, $expected) === 0) {
                    return true;
                }
            }
            $current = $metadata->parent;
        }

        return false;
    }

    /**
     * The classes declared in the analyzed source.
     *
     * @return list<string>
     */
    public function classes(DeclarationLookup $declarations): array
    {
        $classes = [];
        foreach ($declarations->symbols() as $symbol) {
            $separator = strpos($symbol, '::');
            if ($separator !== false) {
                $classes[strtolower(substr($symbol, 0, $separator))] = substr($symbol, 0, $separator);
            }
        }

        return array_values($classes);
    }

    /**
     * The object state the plans keep on prepared statements.
     *
     * Unmodelled calls on a statement, such as `setFetchMode()`, leave the
     * statement and its bound values as they are.
     *
     * @return list<StateSlot>
     */
    public function slots(): array
    {
        return [
            new StateSlot(Record::PREPARED, 'mixed', Term::constant(null), invalidation: InvalidationPolicy::Preserve),
            new StateSlot(Record::BOUND, 'array', Term::array([]), invalidation: InvalidationPolicy::Preserve),
        ];
    }

    /**
     * The function and method names to look for calls by.
     *
     * @return list<string>
     */
    public function names(): array
    {
        $names = [];
        foreach ($this->sinks as $sink) {
            if ($sink->role !== SinkRole::Bind && $sink->role !== SinkRole::Compose) {
                $names[strtolower($sink->name)] = $sink->name;
            }
        }

        return array_values($names);
    }

    /**
     * Whether a method with this name sends statement text when it is a database call.
     */
    public function carriesText(string $name): bool
    {
        foreach ($this->sinks as $sink) {
            if ($sink->callKind !== SinkCallKind::FunctionCall && $sink->matchesName($name) && in_array($sink->role, [SinkRole::Query, SinkRole::Prepare, SinkRole::Modelled], true)) {
                return true;
            }
        }

        return false;
    }
}
