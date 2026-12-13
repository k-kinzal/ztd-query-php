<?php

declare(strict_types=1);

namespace SqlCatalog\Core\Extension\Model;

use SqlCatalog\Core\Evaluation\Domain;

/**
 * Compiles the statements a modelled call sends from the payload its model recorded.
 *
 * A model registered for a database call returns a record of kind `model`
 * naming this compiler's key and carrying a payload, such as the operations
 * applied to a query builder. The payload arrives with one value per branch
 * already chosen, so the compiler builds one statement text and its values.
 *
 * @visibility public
 *
 * @example A compiler for a single statement
 *     $compiler = new class () implements \SqlCatalog\Core\Extension\Model\RecordCompilerInterface {
 *         public function statements(\SqlCatalog\Core\Evaluation\Domain $payload): array {
 *             return [new \SqlCatalog\Core\Extension\Model\QueryOutput(\SqlCatalog\Core\Evaluation\Domain::literal('SELECT 1'), \SqlCatalog\Core\Evaluation\Domain::literal(null))];
 *         }
 *     };
 *     count($compiler->statements(\SqlCatalog\Core\Evaluation\Domain::literal(null))) // => 1
 */
interface RecordCompilerInterface
{
    /**
     * The statements one execution sends, each with the array of values bound to it.
     *
     * @return list<QueryOutput>
     */
    public function statements(Domain $payload): array;
}
