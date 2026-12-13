<?php

declare(strict_types=1);

namespace Tests\Fake;

use ZtdQuery\Connection\ConnectionInterface;
use ZtdQuery\Platform;
use ZtdQuery\Platform\CopySupport;
use ZtdQuery\Platform\ForeignKeySetting;
use ZtdQuery\Platform\MissingResultColumnTypeResolver;
use ZtdQuery\Platform\ParameterBindingCompiler;
use ZtdQuery\Platform\ResultColumnTypeResolver;
use ZtdQuery\Rewrite\SqlRewriter;
use ZtdQuery\Schema\TableDefinitionRegistry;
use ZtdQuery\Schema\ViewDefinitionSet;
use ZtdQuery\Shadow\ShadowStore;

/**
 * A platform whose sessions check foreign keys only while a switch says they do, as a SQLite connection does.
 */
final class SwitchedForeignKeysPlatform implements Platform, ForeignKeySetting
{
    /**
     * Whether a session checks foreign keys now.
     */
    public bool $enforced = false;

    /**
     * The connections the setting was asked of, in order.
     *
     * @var list<ConnectionInterface>
     */
    public array $askedOf = [];

    /**
     * Retain the rewriter every executor is given.
     */
    public function __construct(private readonly SqlRewriter $rewriter)
    {
    }

    /**
     * {@inheritDoc}
     */
    public function enforcesForeignKeys(ConnectionInterface $connection): bool
    {
        $this->askedOf[] = $connection;

        return $this->enforced;
    }

    /**
     * {@inheritDoc}
     */
    public function reflectSchema(ConnectionInterface $connection): TableDefinitionRegistry
    {
        return new TableDefinitionRegistry();
    }

    /**
     * {@inheritDoc}
     */
    public function reflectViews(ConnectionInterface $connection): ViewDefinitionSet
    {
        return new ViewDefinitionSet();
    }

    /**
     * {@inheritDoc}
     */
    public function createRewriter(ShadowStore $store, TableDefinitionRegistry $registry, ViewDefinitionSet $views): SqlRewriter
    {
        return $this->rewriter;
    }

    /**
     * {@inheritDoc}
     */
    public function copySupport(): ?CopySupport
    {
        return null;
    }

    /**
     * {@inheritDoc}
     */
    public function parameterBindingCompiler(): ?ParameterBindingCompiler
    {
        return null;
    }

    /**
     * {@inheritDoc}
     */
    public function resultColumnTypeResolver(): ResultColumnTypeResolver
    {
        return new MissingResultColumnTypeResolver();
    }
}
