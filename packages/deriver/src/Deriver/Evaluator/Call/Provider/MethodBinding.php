<?php

declare(strict_types=1);

namespace Deriver\Deriver\Evaluator\Call\Provider;

use Deriver\Exception\InvalidInputException;
use Override;

/**
 * Adds or closes a framework binding within an optional entry and lexical caller.
 * @visibility public
 * @example Providing a binding for one framework entry
 *     $rule = new \Deriver\Deriver\Evaluator\Call\Provider\MethodBinding('app.mailer', '1', 'send', ['Local::send'], entry: 'checkout', exhaustive: true, assumptions: ['local profile']);
 *     $rule->methodsFor('Local::send') // => ['send']
 */
final class MethodBinding implements IndexedDispatchProvider
{
    /**
     * @param list<string> $targets Implementation symbols
     * @param list<string> $assumptions Facts that justify the binding
     * @throws InvalidInputException If a binding has no method, targets or justification for exclusivity
     */
    public function __construct(
        private readonly string $id,
        private readonly string $version,
        public readonly string $method,
        public readonly array $targets,
        public readonly ?string $entry = null,
        public readonly ?string $owner = null,
        public readonly ?string $receiverType = null,
        public readonly bool $exhaustive = false,
        public readonly array $assumptions = [],
        public readonly bool $static = false,
    ) {
        $trim = static fn (string $value): string => trim($value, " \n\r\t\v\x00");
        if ($trim($method) === '' || $targets === [] || in_array('', array_map($trim, $targets), true) || $exhaustive && ($assumptions === [] || in_array('', array_map($trim, $assumptions), true))) {
            throw new InvalidInputException('A binding requires a method, targets and assumptions for an exhaustive decision.');
        }
    }

    /**
     * Identifies the rule in dispatch evidence.
     */
    #[Override]
    public function id(): string
    {
        return $this->id;
    }

    /**
     * Names the version of the consumer contract.
     */
    #[Override]
    public function version(): string
    {
        return $this->version;
    }

    /**
     * @return list<string> Written methods to check when tracing a formal parameter
     */
    #[Override]
    public function methodsFor(string $symbol): array
    {
        foreach ($this->targets as $target) {
            if (strcasecmp($symbol, $target) === 0) {
                return [$this->method];
            }
        }
        return [];
    }

    /**
     * Applies only to the declared site and invocation scope.
     */
    #[Override]
    public function resolve(DispatchRequest $request): DispatchDecision
    {
        $type = $request->static ? $request->receiver->literal : ($request->receiver->attributes['class'] ?? $request->receiver->attributes['type'] ?? '');
        if ($request->static !== $this->static || strcasecmp($this->method, $request->method) !== 0
            || $this->entry !== null && strcasecmp($this->entry, $request->entry) !== 0
            || $this->owner !== null && strcasecmp($this->owner, $request->owner) !== 0
            || $this->receiverType !== null && strcasecmp($this->receiverType, (string) $type) !== 0) {
            return new DispatchDecision();
        }
        return new DispatchDecision(array_map(static fn (string $target): DispatchTarget => new DispatchTarget($target), $this->targets), $this->exhaustive, $this->assumptions);
    }
}
