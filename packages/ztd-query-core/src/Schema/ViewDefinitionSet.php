<?php

declare(strict_types=1);

namespace ZtdQuery\Schema;

/**
 * The views a database has, in an order they can be created in.
 *
 * A view may select from another, so recreating them in the shadow means
 * having the ones a view depends on before it.
 */
final class ViewDefinitionSet
{
    /** @var array<string, ViewDefinition> */
    private array $definitions = [];

    /**
     * The namespace the set reads and writes, such as the current database of a MySQL session.
     */
    private ?string $namespace = null;

    /**
     * The views of the other namespaces, keyed by namespace.
     *
     * @var array<string, array<string, ViewDefinition>>
     */
    private array $namespaces = [];

    /**
     * Makes the views of a namespace the ones the set reads and writes.
     *
     * Views are named within a namespace, as the views of a MySQL database are. The views of the other namespaces
     * are kept. The set starts in the null namespace.
     */
    public function useNamespace(?string $namespace): void
    {
        if ($namespace === $this->namespace) {
            return;
        }
        $this->namespaces[(string) $this->namespace] = $this->definitions;
        $this->definitions = $this->namespaces[(string) $namespace] ?? [];
        unset($this->namespaces[(string) $namespace]);
        $this->namespace = $namespace;
    }

    /**
     * Register.
     *
     * @param string $viewName
     * @param ViewDefinition $definition
     */
    public function register(string $viewName, ViewDefinition $definition): void
    {
        $this->definitions[$viewName] = $definition;
    }

    /**
     * Reports whether.
     *
     * @param string $viewName
     * @return bool
     */
    public function has(string $viewName): bool
    {
        return isset($this->definitions[$viewName]);
    }

    /**
     * Reports whether any views.
     *
     * @return bool
     */
    public function hasAnyViews(): bool
    {
        return $this->definitions !== [];
    }

    /**
     * @return array<string, ViewDefinition>
     */
    public function orderedDefinitions(): array
    {
        $remaining = $this->definitions;
        $ordered = [];
        while ($remaining !== []) {
            $progress = false;
            foreach ($remaining as $viewName => $definition) {
                $pendingDependencies = array_filter(
                    $definition->dependencies,
                    static fn (string $dependency): bool => isset($remaining[$dependency]),
                );
                if ($pendingDependencies !== []) {
                    continue;
                }
                $ordered[$viewName] = $definition;
                unset($remaining[$viewName]);
                $progress = true;
            }
            if (!$progress) {
                foreach ($remaining as $viewName => $definition) {
                    $ordered[$viewName] = $definition;
                }
                break;
            }
        }

        return $ordered;
    }
}
