<?php

declare(strict_types=1);

namespace Deriver\Deriver\Evaluator\Search;

use Closure;
use Deriver\Exception\InvalidInputException;

/**
 * Controls the traversal of one query. Callbacks run inside the dependency search.
 * Supply an identity and version for any callback and a digest of its external facts.
 * @visibility public
 * @example Disabling finite return shortcuts
 *     $search = new \Deriver\Deriver\Evaluator\Search\Exploration(\Deriver\Deriver\Evaluator\Search\Coverage::Origins);
 *     $search->coverage->value // => 'origins'
 */
final class Exploration
{
    /**
     * @param (Closure(Dependency): Decision)|null $before Decide before opening a definition
     * @param (Closure(Branch): Decision)|null $after Decide after retaining an alternative, before opening its siblings
     * @throws InvalidInputException If a custom search has no stable identity
     */
    public function __construct(
        public readonly Coverage $coverage = Coverage::Witnesses,
        public readonly string $id = '',
        public readonly string $version = '',
        public readonly ?Closure $before = null,
        public readonly ?Closure $after = null,
        public readonly string $configuration = '',
    ) {
        if (($before !== null || $after !== null) && ($id === '' || $version === '')) {
            throw new InvalidInputException('A search policy needs an identity and version.');
        }
    }

    /**
     * A consumer inspecting alternatives decides when the group is sufficient.
     */
    public function witnesses(): bool
    {
        return $this->coverage === Coverage::Witnesses && $this->after === null;
    }

    /**
     * Identifies the semantics independently of callback object identity.
     */
    public function key(): string
    {
        return hash('sha256', serialize([$this->coverage->value, $this->id, $this->version, $this->configuration, $this->before !== null, $this->after !== null]));
    }
}
