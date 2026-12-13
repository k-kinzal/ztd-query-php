<?php

declare(strict_types=1);

namespace Deriver\Deriver\Selection;

use Deriver\Deriver\Evaluator\Request\Observation\Observation;
use Deriver\Deriver\Evaluator\Request\ParameterQuery;
use Deriver\Deriver\Evaluator\Request\Query as AnalysisQuery;
use Deriver\Deriver\Evaluator\Request\ReturnQuery;
use Deriver\Deriver\Evaluator\Request\ValueQuery;
use Deriver\Deriver\Lowerer\Declaration\CallableIdentity;
use Deriver\Deriver\Lowerer\Declaration\Index;
use Deriver\Deriver\Query;
use Deriver\Deriver\Sources\Path;
use Deriver\Exception\InvalidInputException;

/**
 * Resolves selector fields against the captured source before deriving candidates.
 * @visibility root
 */
final class SelectorResolution
{
    private readonly CallObservations $observations;

    /**
     * Source base directory captured before any queries or profile changes.
     */
    public readonly string $directory;
    /**
     * @var array<string, list<string>> Captured paths by absolute spelling
     */
    private array $paths = [];
    /**
     * @var array<string, array<string, list<Observation>>> Lowered call positions for requested owners only
     */
    private array $locations = [];

    /**
     * @param Index $program Captured declarations and lazy graphs
     * @throws InvalidInputException If the source base directory cannot be determined
     */
    public function __construct(public readonly Index $program, ?string $directory = null, ?CallObservations $observations = null)
    {
        $this->observations = $observations ?? new CallObservations($program);
        $directory ??= getcwd();
        if ($directory === false) {
            throw new InvalidInputException('Cannot resolve the current directory for source selectors.');
        }
        $this->directory = $directory;
        foreach ($program->files as $source) {
            $this->paths[$this->absolute($source->path)][] = $source->path;
        }
    }

    /**
     * Binds a return, formal parameter, or source call argument to the analysis request.
     * @throws InvalidInputException If the selector is unsupported or its target is absent
     */
    public function resolve(Query $query): AnalysisQuery
    {
        $scope = $query->path === [] ? null : \Deriver\Deriver\Evaluator\Request\QueryScope::through(new \Deriver\Deriver\Evaluator\Request\CallPath($query->path));
        foreach ($query->path as $caller) {
            if ($caller !== '...' && $this->program->callable($caller) === null) {
                throw new InvalidInputException('Call path target is not a captured callable: ' . $caller);
            }
        }
        if ($query->line === null && $query->selector === 'return' && $query->arguments === []) {
            if ($this->program->callable($query->target) === null) {
                throw new InvalidInputException('Return target is not a captured callable: ' . $query->target);
            }
            return new ReturnQuery($query->target, $scope);
        }
        if ($query->line === null && $query->selector === 'parameter' && count($query->arguments) === 1 && is_string($query->arguments[0])) {
            return new ParameterQuery($query->target, $query->arguments[0], $scope);
        }
        if ($query->line !== null && $query->selector === 'argument' && count($query->arguments) === 1) {
            $scope = $query->path === [] ? null : \Deriver\Deriver\Evaluator\Request\QueryScope::through(new \Deriver\Deriver\Evaluator\Request\CallPath($query->path, true));
            return new ValueQuery($this->callAt($query)->argument($query->arguments[0]), scope: $scope);
        }
        throw new InvalidInputException('Supported selectors are callable#return, callable#parameter(name), and path:line:column#argument(index-or-name).');
    }

    /**
     * Selects the call beginning at the exact line and byte column in a captured file.
     * Relative paths are resolved against the working directory captured during preparation.
     * @throws InvalidInputException If no unique source call matches the selector
     */
    public function callAt(Query $query): Observation
    {
        $matches = [];
        foreach ($this->paths[$this->absolute($query->target)] ?? [] as $path) {
            foreach ($this->program->ownersAt($path, $query->line ?? 0, $query->column ?? 0) as $owner) {
                $this->locations[$owner] ??= $this->positions($owner);
                array_push($matches, ...($this->locations[$owner][$query->line . ':' . $query->column] ?? []));
            }
        }
        if (count($matches) !== 1) {
            throw new InvalidInputException('Source selector must identify exactly one captured call: ' . $query->toString());
        }
        return $matches[0];
    }

    /**
     * @return array<string, list<Observation>> Every occurrence, including calls sharing their starting position
     */
    public function positions(string $owner): array
    {
        $body = $this->program->callable($owner);
        $positions = [];
        if ($body !== null) {
            foreach ($this->observations->within($body, '*') as $site) {
                $positions[$site->source->line . ':' . $site->source->column][] = $site;
            }
        }
        return $positions;
    }

    /**
     * @return list<Observation> Calls filtered before lowering unrelated files
     */
    public function calls(string $symbol, ?string $path): array
    {
        $paths = $path === null ? null : ($this->paths[$this->absolute($path)] ?? []);
        return $this->observations->find($symbol, $paths === null ? null : fn (string $owner): bool => in_array($this->program->declarations[(new CallableIdentity())->key($owner)]->path, $paths, true));
    }

    /**
     * Resolves the spelling against the directory captured at preparation.
     */
    public function absolute(string $path): string
    {
        $path = str_replace('\\', '/', $path);
        return Path::normalize(str_starts_with($path, '/') || preg_match('~\A[A-Za-z]:/~', $path) === 1 ? $path : $this->directory . '/' . $path);
    }
}
