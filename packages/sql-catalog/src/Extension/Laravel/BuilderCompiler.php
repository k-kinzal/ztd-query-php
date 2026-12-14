<?php

declare(strict_types=1);

namespace SqlCatalog\Extension\Laravel;

use Override;
use SqlCatalog\Core\Evaluation\Domain;
use SqlCatalog\Core\Extension\Model\QueryOutput;
use SqlCatalog\Core\Extension\Model\RecordCompilerInterface;
use SqlCatalog\Core\Php\ProgramIndex;
use SqlCatalog\Core\Sql\Dialects;
use SqlCatalog\Core\Text\Origin;
use SqlCatalog\Core\Type\TypeShape;

/**
 * Compiles the statements a query run on a Laravel builder sends.
 *
 * The payload of the run's record holds `ops`, the operations recorded on the
 * builder, `method`, the call that ran the query, and `args`, its arguments.
 * The statement text takes a `?` for every value, and the values go into the
 * bindings in the order Laravel binds them, so a value never becomes part of
 * the text.
 *
 * @visibility public
 *
 * @example Compiling `DB::table('users')->where('id', 7)->get()`
 *     $op = static fn (string $method, array $args): \SqlCatalog\Core\Evaluation\Domain => \SqlCatalog\Core\Evaluation\Domain::of(new \SqlCatalog\Core\Evaluation\ArrayTerm([
 *         new \SqlCatalog\Core\Evaluation\ArrayEntry(\SqlCatalog\Core\Evaluation\Domain::literal('method'), \SqlCatalog\Core\Evaluation\Domain::literal($method)),
 *         new \SqlCatalog\Core\Evaluation\ArrayEntry(\SqlCatalog\Core\Evaluation\Domain::literal('args'), \SqlCatalog\Extension\Laravel\QueryState::list(array_map(\SqlCatalog\Core\Evaluation\Domain::literal(...), $args))),
 *     ]));
 *     $payload = \SqlCatalog\Core\Evaluation\Domain::of(new \SqlCatalog\Core\Evaluation\ArrayTerm([
 *         new \SqlCatalog\Core\Evaluation\ArrayEntry(\SqlCatalog\Core\Evaluation\Domain::literal('ops'), \SqlCatalog\Extension\Laravel\QueryState::list([$op('table', ['users']), $op('where', ['id', 7])])),
 *         new \SqlCatalog\Core\Evaluation\ArrayEntry(\SqlCatalog\Core\Evaluation\Domain::literal('method'), \SqlCatalog\Core\Evaluation\Domain::literal('get')),
 *         new \SqlCatalog\Core\Evaluation\ArrayEntry(\SqlCatalog\Core\Evaluation\Domain::literal('args'), \SqlCatalog\Extension\Laravel\QueryState::list([])),
 *     ]));
 *     $output = (new \SqlCatalog\Extension\Laravel\BuilderCompiler(new \SqlCatalog\Core\Php\ProgramIndex(), \SqlCatalog\Facade\Builtins::dialects(), 'sqlite'))->statements($payload)[0];
 *     [$output->sql->soleLiteral()?->value, $output->bindings->soleArray()?->positional()[0]->soleLiteral()?->value] // => ['select * from "users" where "id" = ?', 7]
 */
final class BuilderCompiler implements RecordCompilerInterface
{
    /**
     * @param ProgramIndex $index The declarations of the analyzed source, for model metadata
     * @param Dialects $dialects The SQL grammars, by name
     * @param string|null $dialect The grammar of builders whose connection does not say
     */
    public function __construct(private readonly ProgramIndex $index, private readonly Dialects $dialects, private readonly ?string $dialect)
    {
    }

    /**
     * Every statement one query run sends, each with its bindings.
     *
     * @return list<QueryOutput>
     */
    #[Override]
    public function statements(Domain $payload): array
    {
        $fields = $payload->soleArray()?->named() ?? [];
        $operations = new Operations($this->index, $this->dialects, $this->dialect);
        $state = $operations->replay($fields['ops'] ?? Domain::unknown());
        $method = ($fields['method'] ?? Domain::literal(null))->soleLiteral()?->value;
        $arguments = $operations->arguments($fields['args'] ?? QueryState::list([]));
        if ($arguments === null) {
            $state = $state->reject('Named or unpacked Laravel arguments are not modelled');
        }
        if (!is_string($method)) {
            return [new QueryOutput(Domain::opaque(TypeShape::of(['string']), Origin::Call, 'Laravel query run is unknown'), Domain::unknown())];
        }

        return array_map(static fn (array $output): QueryOutput => new QueryOutput($output[0], $output[1]), $this->outputs($state, strtolower($method), $arguments ?? []));
    }

    /**
     * @param list<Domain> $arguments
     * @return list<array{Domain, Domain}> Every statement one execution issues, each with its own bindings.
     */
    public function outputs(QueryState $state, string $method, array $arguments): array
    {
        $state = $this->prepare($state, $method);
        $grammar = new Grammar($this->dialects->find($state->string('dialect')));
        if (isset($state->fields['problem'])) {
            return [[$state->get('problem'), Domain::unknown()]];
        }
        $outputs = [];
        if ($method === 'paginate') {
            $outputs[] = (new SelectCompiler($grammar))->total($state);
        }
        $outputs[] = $this->dispatch($state, $method, $arguments, $grammar);
        if ($state->get('eager')->soleLiteral()?->value === true && in_array($method, SelectCompiler::READS, true)) {
            $outputs[] = [Domain::opaque(TypeShape::of(['string']), Origin::Call, 'Eloquent eager load is not reconstructed'), Domain::unknown()];
        }

        return $outputs;
    }

    /**
     * The state with the dialect checked, global scopes applied and unmodelled writes marked.
     */
    public function prepare(QueryState $state, string $method): QueryState
    {
        if ($this->dialects->find($state->string('dialect')) === null) {
            $state = $state->reject('Laravel connection dialect is unresolved');
        }
        $predicates = new Predicates(new Grammar($this->dialects->find($state->string('dialect'))));
        if ($state->get('softDeletes')->soleLiteral()?->value === true && $state->string('trashed') !== 'withtrashed') {
            $start = count($state->items('where'));
            $column = $state->get('table')->concat(Domain::literal('.'))->concat($state->get('deletedColumn'));
            $state = $predicates->regroup($predicates->nulls($state, [$column], 'and', false), $start);
        }
        if ($method === 'delete' && $state->get('softDeletes')->soleLiteral()?->value === true) {
            $state = $state->reject('Eloquent soft-delete writes are not modelled');
        }
        if (in_array($method, ['update', 'increment', 'decrement'], true) && $state->get('timestamps')->soleLiteral()?->value === true) {
            $state = $state->reject('Eloquent timestamped writes are not modelled');
        }

        return $state;
    }

    /**
     * @param list<Domain> $arguments
     * @return array{Domain, Domain} The read or write compiler's statement for a prepared state.
     */
    public function dispatch(QueryState $state, string $method, array $arguments, Grammar $grammar): array
    {
        if (in_array($method, SelectCompiler::READS, true)) {
            return (new SelectCompiler($grammar))->compile($state, $method, $arguments);
        }

        return (new WriteCompiler($grammar))->compile($state, $method, $arguments);
    }
}
