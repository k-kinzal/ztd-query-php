<?php

declare(strict_types=1);

namespace Deriver\Deriver\Selection;

use Deriver\Deriver\Evaluator\Index\DefinitionIndex;
use Deriver\Deriver\Evaluator\Request\CalleesQuery;
use Deriver\Deriver\Evaluator\Request\Query;
use Deriver\Deriver\Evaluator\Request\ReturnQuery;
use Deriver\Deriver\Evaluator\Request\StateQuery;
use Deriver\Deriver\Evaluator\Request\TupleQuery;
use Deriver\Deriver\Evaluator\Request\ValueQuery;
use Deriver\Deriver\Lowerer\Declaration\CallableIdentity;
use Deriver\Deriver\Lowerer\Graph\ExpressionRef;
use Deriver\Deriver\Lowerer\Graph\PointRef;
use Deriver\Deriver\Lowerer\Graph\Program;
use Deriver\Exception\InvalidInputException;

/**
 * Rejects foreign, fabricated, and incompatible observation references.
 * @visibility parent
 * @visibility Deriver\Deriver\Execution
 */
final class QueryValidation
{
    /**
     * @param Program $program Captured graph index
     * @param string $snapshotId Snapshot identity
     */
    public function __construct(public readonly Program $program, public readonly string $snapshotId, private readonly ?DefinitionIndex $index = null)
    {
    }

    /**
     * Validates all query references and returns their callable owner.
     * @param Query $query Observation contract
     * @return string Owning callable
     * @throws InvalidInputException If any reference is invalid
     */
    public function owner(Query $query): string
    {
        $owner = $this->observation($query);
        $scope = $query->scope();
        foreach ($scope->entries as $entry) {
            $this->entry($entry);
        }
        foreach ($scope->path->callers ?? [] as $caller) {
            if ($caller !== '...' && $this->program->callable($caller) === null) {
                throw new InvalidInputException('Call path target is not a captured callable: ' . $caller);
            }
        }
        return $owner;
    }

    /**
     * Resolves the observation before consulting a supported query's scope.
     * @throws InvalidInputException If the observation is invalid or unsupported
     */
    public function observation(Query $query): string
    {
        if ($query instanceof \Deriver\Deriver\Evaluator\Request\ParameterQuery) {
            foreach ($this->program->callable($query->symbol)->parameters ?? [] as $parameter) {
                if ($parameter->name === $query->parameter) {
                    return $query->symbol;
                }
            }
            throw new InvalidInputException('The target is not a captured formal parameter.');
        }
        if ($query instanceof ReturnQuery) {
            if ($query->symbol === '') {
                throw new InvalidInputException('Return queries require a callable symbol.');
            }
            return $query->symbol;
        }
        $reference = match (true) {
            $query instanceof ValueQuery => $query->expression,
            $query instanceof StateQuery, $query instanceof TupleQuery, $query instanceof CalleesQuery => $query->point,
            default => throw new InvalidInputException('Unsupported query implementation.'),
        };
        $this->reference($reference, $query instanceof CalleesQuery);
        if ($query instanceof TupleQuery) {
            if ($query->values === []) {
                throw new InvalidInputException('Tuple queries require at least one expression.');
            }
            foreach ($query->values as $expression) {
                $this->reference($expression);
                if ((new CallableIdentity())->key($expression->callable) !== (new CallableIdentity())->key($reference->callable)) {
                    throw new InvalidInputException('Tuple expressions must belong to the observation callable.');
                }
            }
        }
        return $reference->callable;
    }

    /**
     * Ensures an explicit invocation cannot silently fall back to unrelated callers.
     * @throws InvalidInputException If the entry or an argument is absent or ambiguous
     */
    public function entry(\Deriver\Deriver\Evaluator\Request\EntryPoint $entry): void
    {
        $body = $this->program->callable($entry->symbol);
        if ($body === null) {
            throw new InvalidInputException('Entry is not a captured callable: ' . $entry->symbol);
        }
        $names = array_column($body->parameters, 'name');
        $seen = [];
        foreach ($entry->arguments as $key => $value) {
            $name = is_int($key) ? ($names[$key] ?? null) : $key;
            if ($name === null || !in_array($name, $names, true) || isset($seen[$name])) {
                throw new InvalidInputException('Invalid or repeated entry argument: ' . $key);
            }
            $seen[$name] = true;
        }
        if (array_diff_key($entry->captures, $body->captures) !== []) {
            throw new InvalidInputException('An entry capture is not declared by the selected closure.');
        }
    }

    /**
     * Checks an expression or point against a captured instruction.
     * @param ExpressionRef|PointRef $reference Public source reference
     * @throws InvalidInputException If the reference cannot identify the requested graph position
     */
    public function reference(ExpressionRef|PointRef $reference, bool $call = false): void
    {
        if ($reference->source->snapshotId !== $this->snapshotId) {
            throw new InvalidInputException('Source reference belongs to a different snapshot.');
        }
        $graph = ($this->index ?? new DefinitionIndex($this->program))->graph($reference->callable);
        $register = $reference instanceof PointRef ? ($graph->instructions[$reference->instruction] ?? null) : $reference->register;
        $instruction = $register === null ? null : ($graph->definitions[$register] ?? null);
        if ($instruction === null || $reference->source->path !== $instruction->source->path || $reference->source->start !== $instruction->source->start || $reference->source->end !== $instruction->source->end) {
            throw new InvalidInputException('Observation reference does not identify an instruction in this snapshot.');
        }
        if ($call && !in_array($instruction->operation, ['invoke', 'invoke-method', 'invoke-static', 'new'], true)) {
            throw new InvalidInputException('Callee queries require an invocation.');
        }
    }
}
