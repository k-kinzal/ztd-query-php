<?php

declare(strict_types=1);

namespace Tests\Unit\Extension\Laravel;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SqlCatalog\Core\Evaluation\ArrayEntry;
use SqlCatalog\Core\Evaluation\ArrayTerm;
use SqlCatalog\Core\Evaluation\Domain;
use SqlCatalog\Core\Evaluation\LiteralTerm;
use SqlCatalog\Core\Evaluation\ObjectTerm;
use SqlCatalog\Core\Evaluation\OpaqueTerm;
use SqlCatalog\Core\Evaluation\PatternTerm;
use SqlCatalog\Core\Php\ClassShape;
use SqlCatalog\Core\Php\ParsedFile;
use SqlCatalog\Core\Php\ProgramIndex;
use SqlCatalog\Core\Php\ProgramIndexBuilder;
use SqlCatalog\Core\Php\SourceParser;
use SqlCatalog\Core\Php\TypeReader;
use SqlCatalog\Core\Sql\Dialects;
use SqlCatalog\Core\Text\LiteralText;
use SqlCatalog\Core\Text\TextGeneralization;
use SqlCatalog\Core\Text\TextHole;
use SqlCatalog\Core\Text\TextPattern;
use SqlCatalog\Core\Type\TypeShape;
use SqlCatalog\Extension\Laravel\Clauses;
use SqlCatalog\Extension\Laravel\Grammar;
use SqlCatalog\Extension\Laravel\ModelMetadata;
use SqlCatalog\Extension\Laravel\Operations;
use SqlCatalog\Extension\Laravel\Plan\BuilderPlans;
use SqlCatalog\Extension\Laravel\Predicates;
use SqlCatalog\Extension\Laravel\QueryState;
use SqlCatalog\Extension\Laravel\SelectCompiler;

#[CoversClass(Operations::class)]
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
#[UsesClass(QueryState::class)]
#[UsesClass(Grammar::class)]
#[UsesClass(Clauses::class)]
#[UsesClass(Predicates::class)]
#[UsesClass(SelectCompiler::class)]
#[UsesClass(ModelMetadata::class)]
#[UsesClass(Dialects::class)]
#[UsesClass(ProgramIndex::class)]
#[UsesClass(ProgramIndexBuilder::class)]
#[UsesClass(SourceParser::class)]
#[UsesClass(ParsedFile::class)]
#[UsesClass(ClassShape::class)]
#[UsesClass(TypeReader::class)]
final class OperationsTest extends TestCase
{
    public function testReplayUsesTheGrammarOfBuildersWhoseConnectionDoesNotSay(): void
    {
        $state = (new Operations(new ProgramIndex(), \SqlCatalog\Facade\Builtins::dialects(), 'mysql'))->replay(QueryState::list([]));
        self::assertSame('mysql', $state->string('dialect'));
    }

    public function testReplayRejectsOperationsItCannotList(): void
    {
        $operations = new Operations(new ProgramIndex(), \SqlCatalog\Facade\Builtins::dialects(), 'sqlite');
        self::assertArrayHasKey('problem', $operations->replay(Domain::unknown())->fields);
        self::assertArrayHasKey('problem', $operations->replay(Domain::of(new ArrayTerm([], false)))->fields);
    }

    public function testRunReadsANestedClosureAsOneGroup(): void
    {
        $op = static fn (string $method, int $depth, string|int ...$args): Domain => Domain::of(new ArrayTerm([new ArrayEntry(Domain::literal('method'), Domain::literal($method)), new ArrayEntry(Domain::literal('args'), QueryState::list(array_map(Domain::literal(...), array_values($args)))), new ArrayEntry(Domain::literal('depth'), Domain::literal($depth))]));
        $nest = static fn (string $boolean, int $depth): Domain => Domain::of(new ArrayTerm([new ArrayEntry(Domain::literal('method'), Domain::literal('@nest')), new ArrayEntry(Domain::literal('args'), QueryState::list([Domain::unknown()])), new ArrayEntry(Domain::literal('depth'), Domain::literal($depth)), new ArrayEntry(Domain::literal('boolean'), Domain::literal($boolean))]));
        $operations = new Operations(new ProgramIndex(), \SqlCatalog\Facade\Builtins::dialects(), 'sqlite');
        $state = $operations->run([$op('table', 0, 'users'), $op('where', 0, 'a', 1), $nest('orWhere', 0), $op('where', 1, 'b', 2), $nest('where', 1), $op('whereNull', 2, 'c'), $op('orWhere', 2, 'd', 3), $op('limit', 0, 5)], new QueryState(['dialect' => Domain::literal('sqlite')]));
        self::assertSame('"a" = ? or ("b" = ? and ("c" is null or "d" = ?))', $state->get('where')->soleArray()?->positional() === null ? '' : implode(' ', array_map(static fn (Domain $part): string => (string) $part->soleLiteral()?->value, $state->items('where'))));
        self::assertSame([1, 2, 3], array_map(static fn (Domain $value): mixed => $value->soleLiteral()?->value, $state->items('whereBindings')));
        self::assertSame(5, $state->get('limit')->soleLiteral()?->value);
    }

    public function testRunGroupsWhatALocalScopeAddsWithADisjunction(): void
    {
        $op = static fn (string $method, int $depth, string|int ...$args): Domain => Domain::of(new ArrayTerm([new ArrayEntry(Domain::literal('method'), Domain::literal($method)), new ArrayEntry(Domain::literal('args'), QueryState::list(array_map(Domain::literal(...), array_values($args)))), new ArrayEntry(Domain::literal('depth'), Domain::literal($depth))]));
        $state = (new Operations(new ProgramIndex(), \SqlCatalog\Facade\Builtins::dialects(), 'sqlite'))->run([$op('table', 0, 'users'), $op('where', 0, 't', 7), $op('@scope', 0), $op('where', 1, 'a', 1), $op('orWhere', 1, 'b', 2)], new QueryState(['dialect' => Domain::literal('sqlite')]));
        self::assertSame(['"t" = ?', 'and ("a" = ? or "b" = ?)'], array_map(static fn (Domain $part): mixed => $part->soleLiteral()?->value, $state->items('where')));
    }

    public function testRunRejectsAGroupWhoseDepthIsUnknown(): void
    {
        $nest = Domain::of(new ArrayTerm([new ArrayEntry(Domain::literal('method'), Domain::literal('@scope')), new ArrayEntry(Domain::literal('depth'), Domain::unknown())]));
        self::assertArrayHasKey('problem', (new Operations(new ProgramIndex(), new Dialects(), null))->run([$nest], new QueryState())->fields);
    }

    /**
     * @return iterable<string, array{list<int|null>, int, int|null}>
     */
    public static function providerDepths(): iterable
    {
        yield 'a group to the end' => [[0, 1, 2, 1], 0, 3];
        yield 'a group ended by a shallower operation' => [[0, 1, 0], 0, 1];
        yield 'an empty group' => [[0, 0], 0, 0];
        yield 'an unknown depth' => [[0, 1, null], 0, null];
        yield 'a start whose depth is unknown' => [[null, 1], 0, null];
    }

    /**
     * @param list<int|null> $depths
     */
    #[DataProvider('providerDepths')]
    public function testClosingFindsTheLastOperationOfTheGroup(array $depths, int $start, ?int $expected): void
    {
        $ops = array_map(static fn (?int $depth): Domain => Domain::of(new ArrayTerm([new ArrayEntry(Domain::literal('depth'), $depth === null ? Domain::unknown() : Domain::literal($depth))])), $depths);
        self::assertSame($expected, Operations::closing($ops, $start));
    }

    public function testDepthIsZeroWhenTheOperationDoesNotSay(): void
    {
        self::assertSame(0, Operations::depth(Domain::of(new ArrayTerm([]))));
        self::assertSame(2, Operations::depth(Domain::of(new ArrayTerm([new ArrayEntry(Domain::literal('depth'), Domain::literal(2))]))));
        self::assertNull(Operations::depth(Domain::of(new ArrayTerm([new ArrayEntry(Domain::literal('depth'), Domain::literal('2'))]))));
    }

    public function testNameIsTheMethodWhenItIsKnown(): void
    {
        self::assertSame('where', Operations::name(['method' => Domain::literal('where')]));
        self::assertNull(Operations::name(['method' => Domain::unknown()]));
        self::assertNull(Operations::name([]));
    }

    public function testApplyRejectsAnUnknownMethodOrNamedArguments(): void
    {
        $operations = new Operations(new ProgramIndex(), \SqlCatalog\Facade\Builtins::dialects(), 'sqlite');
        self::assertArrayHasKey('problem', $operations->apply(new QueryState(), Domain::of(new ArrayTerm([])))->fields);
        $named = Domain::of(new ArrayTerm([new ArrayEntry(Domain::literal('method'), Domain::literal('where')), new ArrayEntry(Domain::literal('args'), Domain::of(new ArrayTerm([new ArrayEntry(Domain::literal('column'), Domain::literal('id'))])))]));
        self::assertEquals((new QueryState())->reject('Named or unpacked Laravel arguments are not modelled')->get('problem'), $operations->apply(new QueryState(), $named)->get('problem'));
    }

    public function testArgumentsAreKnownOnlyByPosition(): void
    {
        $operations = new Operations(new ProgramIndex(), new Dialects(), null);
        self::assertSame(['id'], array_map(static fn (Domain $value): mixed => $value->soleLiteral()?->value, $operations->arguments(QueryState::list([Domain::literal('id')])) ?? []));
        self::assertNull($operations->arguments(Domain::of(new ArrayTerm([], false))));
        self::assertNull($operations->arguments(Domain::unknown()));
    }

    public function testValueReadsRawExpressionsAtAnyDepth(): void
    {
        $raw = Domain::of(new ArrayTerm([new ArrayEntry(Domain::literal(BuilderPlans::RAW), Domain::literal('count(*)'))]));
        $value = (new Operations(new ProgramIndex(), new Dialects(), null))->value(QueryState::list([$raw, Domain::literal('id')]));
        $object = $value->soleArray()?->positional()[0]->terms[0] ?? null;
        self::assertInstanceOf(ObjectTerm::class, $object);
        self::assertSame(Grammar::EXPRESSION, $object->className);
        self::assertSame('id', $value->soleArray()?->positional()[1]->soleLiteral()?->value);
    }

    /**
     * @return iterable<string, array{string, list<string>, string, Domain}>
     */
    public static function providerMarkers(): iterable
    {
        yield 'the connection grammar' => ['@connection', ['mysql'], 'dialect', Domain::literal('mysql')];
        yield 'a table' => ['table', ['users'], 'key', Domain::literal('id')];
        yield 'an unmodelled effect' => ['@unmodelled', ['Unmodelled Laravel execution effects: sole'], 'problem', (new QueryState())->reject('Unmodelled Laravel execution effects: sole')->get('problem')];
        yield 'a misplaced group' => ['@nest', [], 'problem', (new QueryState())->reject('Laravel closure or scope is not well formed')->get('problem')];
        yield 'eager loading without a model' => ['with', ['posts'], 'problem', (new QueryState())->reject('Eager loading needs an Eloquent model')->get('problem')];
        yield 'removing every global scope' => ['withoutglobalscopes', [], 'trashed', Domain::literal('withtrashed')];
        yield 'removing a chosen global scope' => ['withoutglobalscopes', ['tenant'], 'problem', (new QueryState())->reject('Removing chosen Eloquent global scopes is not modelled')->get('problem')];
    }

    /**
     * @param list<string> $arguments
     */
    #[DataProvider('providerMarkers')]
    public function testMarkerAppliesTheOperationsTheModelsWrite(string $method, array $arguments, string $field, Domain $expected): void
    {
        $state = (new Operations(new ProgramIndex(), \SqlCatalog\Facade\Builtins::dialects(), 'sqlite'))->marker(new QueryState(['dialect' => Domain::literal('sqlite')]), $method, array_map(Domain::literal(...), $arguments));
        self::assertEquals($expected, $state?->get($field));
    }

    public function testMarkerLeavesOrdinaryCallsToMutate(): void
    {
        self::assertNull((new Operations(new ProgramIndex(), \SqlCatalog\Facade\Builtins::dialects(), 'sqlite'))->marker(new QueryState(), 'where', []));
    }

    public function testMutateAppliesAPredicateOrClauseAndRejectsOtherCalls(): void
    {
        $operations = new Operations(new ProgramIndex(), \SqlCatalog\Facade\Builtins::dialects(), 'sqlite');
        $state = new QueryState(['dialect' => Domain::literal('sqlite')]);
        self::assertSame('"id" = ?', $operations->mutate($state, 'where', [Domain::literal('id'), Domain::literal(1)])->items('where')[0]->soleLiteral()?->value);
        self::assertSame(3, $operations->mutate($state, 'limit', [Domain::literal(3)])->get('limit')->soleLiteral()?->value);
        self::assertEquals((new QueryState())->reject('Unmodelled Laravel effect: lockforupdate')->get('problem'), $operations->mutate($state, 'lockforupdate', [])->get('problem'));
    }

    public function testModelReadsTheMetadataOfTheModelClass(): void
    {
        $index = (new ProgramIndexBuilder())->build([(new SourceParser())->parse('a.php', '<?php class Person extends \\Illuminate\\Database\\Eloquent\\Model { protected $table = "people"; }')]);
        $operations = new Operations($index, \SqlCatalog\Facade\Builtins::dialects(), 'sqlite');
        self::assertSame('people', $operations->model(new QueryState(), [Domain::literal('Person')])->string('table'));
        self::assertEquals((new QueryState())->reject('Eloquent model class is unknown')->get('problem'), $operations->model(new QueryState(), [Domain::unknown()])->get('problem'));
    }

    public function testScopeKeepsAScopeWithoutPredicatesAsItIs(): void
    {
        $state = new QueryState(['dialect' => Domain::literal('sqlite')]);
        self::assertSame($state, (new Operations(new ProgramIndex(), \SqlCatalog\Facade\Builtins::dialects(), 'sqlite'))->scope($state, []));
    }

    /**
     * @return iterable<string, array{string, string|null}>
     */
    public static function providerTrashed(): iterable
    {
        yield 'withTrashed' => ['withtrashed', null];
        yield 'onlyTrashed' => ['onlytrashed', '"users"."deleted_at" is not null'];
        yield 'withoutTrashed' => ['withouttrashed', '"users"."deleted_at" is null'];
    }

    #[DataProvider('providerTrashed')]
    public function testTrashedRemovesTheGlobalScopeAndAddsItsOwnTest(string $method, ?string $predicate): void
    {
        $state = new QueryState(['dialect' => Domain::literal('sqlite'), 'table' => Domain::literal('users'), 'softDeletes' => Domain::literal(true), 'deletedColumn' => Domain::literal('deleted_at')]);
        $after = (new Operations(new ProgramIndex(), \SqlCatalog\Facade\Builtins::dialects(), 'sqlite'))->trashed($state, $method, []);
        self::assertSame('withtrashed', $after->string('trashed'));
        self::assertSame($predicate, ($after->items('where')[0] ?? Domain::literal(null))->soleLiteral()?->value);
    }

    public function testTrashedRejectsAModelWithoutSoftDeletes(): void
    {
        self::assertEquals((new QueryState())->reject('Laravel onlytrashed is not modelled here')->get('problem'), (new Operations(new ProgramIndex(), \SqlCatalog\Facade\Builtins::dialects(), 'sqlite'))->trashed(new QueryState(), 'onlytrashed', [])->get('problem'));
    }

    /**
     * @return iterable<string, array{string, int, string|null}>
     */
    public static function providerNestedOverloads(): iterable
    {
        yield 'where' => ['where', 1, null];
        yield 'orWhere' => ['orWhere', 1, null];
        yield 'two arguments' => ['where', 2, 'Laravel nested predicate overload is not modelled'];
        yield 'another method' => ['whereNull', 1, 'Laravel nested predicate overload is not modelled'];
    }

    #[DataProvider('providerNestedOverloads')]
    public function testNestedAcceptsOnlyAClosureGivenToWhereOrOrWhere(string $boolean, int $count, ?string $problem): void
    {
        $fields = ['boolean' => Domain::literal($boolean), 'args' => QueryState::list(array_fill(0, $count, Domain::unknown()))];
        $state = (new Operations(new ProgramIndex(), \SqlCatalog\Facade\Builtins::dialects(), 'sqlite'))->nested(new QueryState(['dialect' => Domain::literal('sqlite')]), $fields, []);
        self::assertEquals($problem === null ? Domain::literal(null) : (new QueryState())->reject($problem)->get('problem'), $state->get('problem'));
    }

    public function testNestedRejectsAClosureWithUnmodelledEffectsAndKeepsOnlyItsPredicates(): void
    {
        $op = static fn (string $method, string|int ...$args): Domain => Domain::of(new ArrayTerm([new ArrayEntry(Domain::literal('method'), Domain::literal($method)), new ArrayEntry(Domain::literal('args'), QueryState::list(array_map(Domain::literal(...), array_values($args))))]));
        $operations = new Operations(new ProgramIndex(), \SqlCatalog\Facade\Builtins::dialects(), 'sqlite');
        $state = new QueryState(['dialect' => Domain::literal('sqlite')]);
        $fields = ['boolean' => Domain::literal('where'), 'args' => QueryState::list([Domain::unknown()])];
        self::assertEquals((new QueryState())->reject('Nested Laravel predicate has unmodelled effects')->get('problem'), $operations->nested($state, $fields, [$op('customFilter')])->get('problem'));
        $nested = $operations->nested($state, $fields, [$op('where', 'a', 1), $op('limit', 3)]);
        self::assertSame(['("a" = ?)'], array_map(static fn (Domain $part): mixed => $part->soleLiteral()?->value, $nested->items('where')));
        self::assertNull($nested->get('limit')->soleLiteral()?->value);
    }

    public function testGrammarIsTheOneOfTheStateDialect(): void
    {
        $grammar = (new Operations(new ProgramIndex(), \SqlCatalog\Facade\Builtins::dialects(), 'sqlite'))->grammar(new QueryState(['dialect' => Domain::literal('mysql')]));
        self::assertSame('`users`', $grammar->wrapName('users')->soleLiteral()?->value);
    }
}
