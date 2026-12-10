<?php

declare(strict_types=1);

namespace SqlSemantics\Platform\MySql\Lowering;

use InvalidArgumentException;

/**
 * Shipped grammar production signatures for a single MySQL release.
 *
 * @visibility SqlSemantics\Platform\MySql
 */
final class Productions
{
    /**
     * @param list<string> $signatures
     */
    public function __construct(public readonly array $signatures)
    {
    }

    /**
     * Loads a shipped production list from a PHP file under resources/productions/.
     *
     * @throws InvalidArgumentException When the production file cannot be loaded
     */
    public static function load(string $path): self
    {
        if (!is_file($path)) {
            throw new InvalidArgumentException('Unknown production table: ' . $path);
        }
        $data = require $path;
        if (!is_array($data)) {
            throw new InvalidArgumentException('Invalid production table: ' . $path);
        }
        $signatures = [];
        foreach ($data as $rules) {
            if (!is_array($rules)) {
                continue;
            }
            foreach ($rules as $rule) {
                if (is_string($rule)) {
                    $signatures[] = $rule;
                }
            }
        }

        return new self($signatures);
    }
}
