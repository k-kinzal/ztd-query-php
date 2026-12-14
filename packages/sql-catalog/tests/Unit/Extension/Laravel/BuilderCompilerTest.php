<?php

declare(strict_types=1);

namespace Tests\Unit\Extension\Laravel;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SqlCatalog\Core\Evaluation\ArrayEntry;
use SqlCatalog\Core\Evaluation\ArrayTerm;
use SqlCatalog\Core\Evaluation\Domain;
use SqlCatalog\Core\Evaluation\LiteralTerm;
use SqlCatalog\Core\Evaluation\ObjectTerm;
use SqlCatalog\Core\Evaluation\OpaqueTerm;
use SqlCatalog\Core\Evaluation\PatternTerm;
use SqlCatalog\Core\Extension\Model\QueryOutput;
use SqlCatalog\Core\Php\ProgramIndex;
use SqlCatalog\Core\Sql\Dialects;
use SqlCatalog\Core\Text\LiteralText;
use SqlCatalog\Core\Text\TextGeneralization;
use SqlCatalog\Core\Text\TextHole;
use SqlCatalog\Core\Text\TextPattern;
use SqlCatalog\Core\Type\TypeShape;
use SqlCatalog\Extension\Laravel\BuilderCompiler;
use SqlCatalog\Extension\Laravel\Clauses;
use SqlCatalog\Extension\Laravel\Grammar;
use SqlCatalog\Extension\Laravel\ModelMetadata;
use SqlCatalog\Extension\Laravel\Operations;
use SqlCatalog\Extension\Laravel\Predicates;
use SqlCatalog\Extension\Laravel\QueryState;
use SqlCatalog\Extension\Laravel\SelectCompiler;
use SqlCatalog\Extension\Laravel\WriteCompiler;

#[CoversClass(BuilderCompiler::class)]
#[UsesClass(Domain::class)]
#[UsesClass(ArrayTerm::class)]
#[UsesClass(ArrayEntry::class)]
#[UsesClass(ObjectTerm::class)]
#[UsesClass(LiteralTerm::class)]
#[UsesClass(OpaqueTerm::class)]
#[UsesClass(PatternTerm::class)]
#[UsesClass(TextPattern::class)]
#[UsesClass(TextHole::class)]
#[UsesClass(LiteralText::class)]
#[UsesClass(TextGeneralization::class)]
#[UsesClass(TypeShape::class)]
#[UsesClass(QueryOutput::class)]
#[UsesClass(QueryState::class)]
#[UsesClass(Grammar::class)]
#[UsesClass(Clauses::class)]
#[UsesClass(Predicates::class)]
#[UsesClass(SelectCompiler::class)]
#[UsesClass(WriteCompiler::class)]
#[UsesClass(ModelMetadata::class)]
#[UsesClass(Operations::class)]
#[UsesClass(Dialects::class)]
#[UsesClass(ProgramIndex::class)]
final class BuilderCompilerTest extends TestCase
{
    public function testStatementsKeepEveryValueOutOfTheText(): void
    {
        $op = static fn (string $method, Domain ...$args): Domain => Domain::of(new ArrayTerm([new ArrayEntry(Domain::literal('method'), Domain::literal($method)), new ArrayEntry(Domain::literal('args'), QueryState::list(array_values($args)))]));
        $payload = Domain::of(new ArrayTerm([
            new ArrayEntry(Domain::literal('ops'), QueryState::list([$op('table', Domain::literal('users')), $op('where', Domain::literal('name'), Domain::literal("o'hara")), $op('whereIn', Domain::literal('id'), QueryState::list([Domain::literal(1), Domain::literal(2)]))])),
            new ArrayEntry(Domain::literal('method'), Domain::literal('first')),
            new ArrayEntry(Domain::literal('args'), QueryState::list([])),
        ]));
        $outputs = (new BuilderCompiler(new ProgramIndex(), \SqlCatalog\Facade\Builtins::dialects(), 'pgsql'))->statements($payload);
        self::assertSame('select * from "users" where "name" = ? and "id" in (?, ?) limit 1', $outputs[0]->sql->soleLiteral()?->value);
        self::assertSame(["o'hara", 1, 2], array_map(static fn (Domain $value): mixed => $value->soleLiteral()?->value, $outputs[0]->bindings->soleArray()?->positional() ?? []));
    }

    public function testStatementsKeepAnUnknownRunOrNamedArgumentsOpen(): void
    {
        $compiler = new BuilderCompiler(new ProgramIndex(), \SqlCatalog\Facade\Builtins::dialects(), 'sqlite');
        self::assertFalse($compiler->statements(Domain::of(new ArrayTerm([new ArrayEntry(Domain::literal('ops'), QueryState::list([]))])))[0]->sql->isExact());
        $named = Domain::of(new ArrayTerm([
            new ArrayEntry(Domain::literal('ops'), QueryState::list([])),
            new ArrayEntry(Domain::literal('method'), Domain::literal('get')),
            new ArrayEntry(Domain::literal('args'), Domain::of(new ArrayTerm([new ArrayEntry(Domain::literal('columns'), Domain::literal('id'))]))),
        ]));
        self::assertEquals((new QueryState())->reject('Named or unpacked Laravel arguments are not modelled')->get('problem'), $compiler->statements($named)[0]->sql);
    }

    public function testOutputsListsEveryStatementAPaginatedOrEagerReadIssues(): void
    {
        $compiler = new BuilderCompiler(new ProgramIndex(), \SqlCatalog\Facade\Builtins::dialects(), 'sqlite');
        $state = new QueryState(['dialect' => Domain::literal('sqlite'), 'table' => Domain::literal('users'), 'where' => QueryState::list([Domain::literal('"a" = ?')]), 'whereBindings' => QueryState::list([Domain::literal(1)])]);
        $outputs = $compiler->outputs($state, 'paginate', [Domain::literal(10)]);
        self::assertCount(2, $outputs);
        self::assertSame('select count(*) as "aggregate" from "users" where "a" = ?', $outputs[0][0]->soleLiteral()?->value);
        $eager = $compiler->outputs($state->with('eager', Domain::literal(true)), 'get', []);
        self::assertCount(2, $eager);
        self::assertFalse($eager[1][0]->isExact());
        self::assertCount(1, $compiler->outputs($state->with('eager', Domain::literal(true)), 'delete', []));
        self::assertCount(1, $compiler->outputs($state->reject('macro'), 'paginate', []));
    }

    public function testPrepareAppliesTheSoftDeleteScopeAfterGroupingADisjunction(): void
    {
        $compiler = new BuilderCompiler(new ProgramIndex(), \SqlCatalog\Facade\Builtins::dialects(), 'sqlite');
        $predicates = new Predicates(new Grammar(\SqlCatalog\Facade\Builtins::dialects()->find('sqlite')));
        $state = new QueryState(['dialect' => Domain::literal('sqlite'), 'table' => Domain::literal('users'), 'softDeletes' => Domain::literal(true), 'deletedColumn' => Domain::literal('deleted_at'), 'timestamps' => Domain::literal(true)]);
        $either = $predicates->add($predicates->add($state, Domain::literal('"a" = ?'), [Domain::literal(1)]), Domain::literal('"b" = ?'), [Domain::literal(2)], 'or');
        self::assertSame(['("a" = ? or "b" = ?)', 'and "users"."deleted_at" is null'], array_map(static fn (Domain $part): mixed => $part->soleLiteral()?->value, $compiler->prepare($either, 'get')->items('where')));
        self::assertSame([], $compiler->prepare($state->with('trashed', Domain::literal('withtrashed')), 'get')->items('where'));
        self::assertEquals((new QueryState())->reject('Eloquent timestamped writes are not modelled')->get('problem'), $compiler->prepare($state, 'increment')->get('problem'));
        self::assertEquals((new QueryState())->reject('Eloquent soft-delete writes are not modelled')->get('problem'), $compiler->prepare($state->with('timestamps', Domain::literal(false)), 'delete')->get('problem'));
        self::assertEquals((new QueryState())->reject('Laravel connection dialect is unresolved')->get('problem'), $compiler->prepare(new QueryState(['table' => Domain::literal('users')]), 'get')->get('problem'));
    }

    public function testDispatchRoutesReadsAndWritesToTheirCompilers(): void
    {
        $compiler = new BuilderCompiler(new ProgramIndex(), \SqlCatalog\Facade\Builtins::dialects(), 'sqlite');
        $grammar = new Grammar(\SqlCatalog\Facade\Builtins::dialects()->find('sqlite'));
        $state = new QueryState(['dialect' => Domain::literal('sqlite'), 'table' => Domain::literal('users')]);
        self::assertSame('select * from "users"', $compiler->dispatch($state, 'cursor', [], $grammar)[0]->soleLiteral()?->value);
        self::assertSame('delete from "users"', $compiler->dispatch($state, 'delete', [], $grammar)[0]->soleLiteral()?->value);
    }
}
