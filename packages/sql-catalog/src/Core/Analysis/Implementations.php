<?php

declare(strict_types=1);

namespace SqlCatalog\Core\Analysis;

use Deriver\Deriver\Evaluator\Call\Provider\DispatchDecision;
use Deriver\Deriver\Evaluator\Call\Provider\DispatchRequest;
use Deriver\Deriver\Evaluator\Call\Provider\DispatchTarget;
use Deriver\Deriver\Evaluator\Call\Provider\IndexedDispatchProvider;
use Deriver\Deriver\Evaluator\TermKind;
use Override;
use SqlCatalog\Core\Php\MethodShape;
use SqlCatalog\Core\Php\ProgramIndex;

/**
 * Sends a call on an object the source does not create to every implementation the source declares.
 *
 * A parameter typed as an interface or an abstract class names a method whose
 * body is in the classes that implement it. The deriver cannot tell which one
 * the object is, so this provider lists the implementations in the analyzed
 * source, assuming the source holds all of them. Without it, the call is a
 * gap.
 *
 * A call whose implementations the source does not declare, or declares more
 * of than the limit, is left to the deriver.
 *
 * @example Dispatching a call on an interface to its implementations
 *     $index = (new \SqlCatalog\Core\Php\ProgramIndexBuilder())->build([(new \SqlCatalog\Core\Php\SourceParser())->parse('a.php', '<?php interface T { function name(): string; } final class A implements T { function name(): string { return "a"; } }')]);
 *     $request = new \Deriver\Deriver\Evaluator\Call\Provider\DispatchRequest(new \Deriver\Deriver\Evaluator\Term(\Deriver\Deriver\Evaluator\TermKind::Reference, '$t', attributes: ['type' => 'T']), 'name', false, new \Deriver\Deriver\Sources\SourceRef('s', 'a.php', 0, 0), new \Deriver\Deriver\Evaluator\TargetProfile());
 *     array_map(static fn (\Deriver\Deriver\Evaluator\Call\Provider\DispatchTarget $target): string => $target->symbol, (new \SqlCatalog\Core\Analysis\Implementations($index))->resolve($request)->targets) // => ['A::name']
 */
final class Implementations implements IndexedDispatchProvider
{
    /**
     * The provider id the deriver records in its evidence.
     */
    public const ID = 'sql-catalog.implementations';

    /**
     * The version of the dispatch rule, which changes when its answers do.
     */
    public const VERSION = '1';

    /**
     * @param int $limit How many implementations a call may be sent to before it is left as a gap
     */
    public function __construct(private readonly ProgramIndex $index, private readonly int $limit = 8)
    {
    }

    /**
     * The provider id.
     */
    #[Override]
    public function id(): string
    {
        return self::ID;
    }

    /**
     * The provider version.
     */
    #[Override]
    public function version(): string
    {
        return self::VERSION;
    }

    /**
     * The method names a call can be written with to reach a method this provider sends calls to: its own name.
     *
     * Naming them lets the deriver look for the callers of a method only
     * among calls written with that name.
     *
     * @return list<string>
     */
    #[Override]
    public function methodsFor(string $symbol): array
    {
        $parts = explode('::', $symbol);

        return count($parts) === 2 && $parts[1] !== '' ? [$parts[1]] : [];
    }

    /**
     * The implementations of a call on an object of a declared type, or no decision when there are none to list.
     */
    #[Override]
    public function resolve(DispatchRequest $request): DispatchDecision
    {
        $type = $this->typeOf($request);
        if ($type === null) {
            return new DispatchDecision();
        }
        $methods = $this->index->implementationsOf($type, $request->method, $this->limit);
        if ($methods === []) {
            return new DispatchDecision();
        }

        return new DispatchDecision(
            array_map(static fn (MethodShape $method): DispatchTarget => new DispatchTarget($method->qualifiedName()), $methods),
            true,
            ['the analyzed source declares every implementation of ' . $type],
        );
    }

    /**
     * The declared type of an object the source does not create, when the source declares that type.
     */
    public function typeOf(DispatchRequest $request): ?string
    {
        if ($request->static || $request->receiver->kind !== TermKind::Reference) {
            return null;
        }
        $type = ltrim((string) ($request->receiver->attributes['type'] ?? ''), '\\');

        return $this->index->findClass($type)?->name;
    }
}
