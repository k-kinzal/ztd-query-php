<?php

declare(strict_types=1);

namespace Deriver\Deriver\Evaluator\Call\Provider;

/**
 * Optional reverse lookup for providers that can enumerate every written method
 * spelling that might select a particular implementation.
 * @visibility public
 * @example Looking up an alias
 *     $binding = new \Deriver\Deriver\Evaluator\Call\Provider\MethodBinding('container', '1', 'publish', ['Bus::send']);
 *     $binding->methodsFor('Bus::send') // => ['publish']
 */
interface IndexedDispatchProvider extends DispatchProvider
{
    /**
     * @return list<string> Conservative source spellings for this target, including aliases
     */
    public function methodsFor(string $symbol): array;
}
