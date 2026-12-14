<?php

declare(strict_types=1);

namespace SqlCatalog\Extension\Laravel\Plan;

/**
 * What a modelled Laravel call does to a query builder.
 *
 * @visibility public
 *
 * @example The role of a call that runs the query
 *     \SqlCatalog\Extension\Laravel\Plan\CallRole::Terminal->value // => 'terminal'
 */
enum CallRole: string
{
    /**
     * Records itself on the builder and returns it, like `where()`.
     */
    case Mutate = 'mutate';

    /**
     * Returns the builder unchanged, like `toBase()`.
     */
    case Identity = 'identity';

    /**
     * Runs a callback on the builder when a value is truthy, like `when()`.
     */
    case When = 'when';

    /**
     * Runs a callback on the builder when a value is falsy, like `unless()`.
     */
    case Unless = 'unless';

    /**
     * Runs a model's local scope on the builder.
     */
    case Scope = 'scope';

    /**
     * Runs the query, like `get()`.
     */
    case Terminal = 'terminal';

    /**
     * Makes a raw expression, like `DB::raw()`.
     */
    case Raw = 'raw';

    /**
     * Returns a new connection, like `DB::connection()`.
     */
    case Connection = 'connection';
}
