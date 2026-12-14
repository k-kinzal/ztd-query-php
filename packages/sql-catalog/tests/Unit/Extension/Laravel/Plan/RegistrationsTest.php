<?php

declare(strict_types=1);

namespace Tests\Unit\Extension\Laravel\Plan;

use Deriver\Deriver\Evaluator\Call\CallEvaluator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SqlCatalog\Core\Analysis\Sink\SinkCall;
use SqlCatalog\Core\Extension\SinkCallKind;
use SqlCatalog\Core\Extension\SinkRole;
use SqlCatalog\Core\Extension\SinkSpec;
use SqlCatalog\Core\Php\ClassShape;
use SqlCatalog\Core\Php\MethodShape;
use SqlCatalog\Core\Php\ParameterShape;
use SqlCatalog\Core\Php\ParsedFile;
use SqlCatalog\Core\Php\ProgramIndex;
use SqlCatalog\Core\Php\ProgramIndexBuilder;
use SqlCatalog\Core\Php\SourceParser;
use SqlCatalog\Core\Php\TypeReader;
use SqlCatalog\Core\Sql\Dialects;
use SqlCatalog\Core\Sql\StatementKind;
use SqlCatalog\Core\Type\TypeShape;
use SqlCatalog\Extension\Laravel\ModelMetadata;
use SqlCatalog\Extension\Laravel\Plan\BuilderCall;
use SqlCatalog\Extension\Laravel\Plan\BuilderPlans;
use SqlCatalog\Extension\Laravel\Plan\CallRole;
use SqlCatalog\Extension\Laravel\Plan\Registrations;

#[CoversClass(Registrations::class)]
#[UsesClass(BuilderCall::class)]
#[UsesClass(CallRole::class)]
#[UsesClass(SinkCall::class)]
#[UsesClass(SinkSpec::class)]
#[UsesClass(Dialects::class)]
#[UsesClass(ModelMetadata::class)]
#[UsesClass(ProgramIndex::class)]
#[UsesClass(ProgramIndexBuilder::class)]
#[UsesClass(SourceParser::class)]
#[UsesClass(ClassShape::class)]
#[UsesClass(MethodShape::class)]
#[UsesClass(ParameterShape::class)]
#[UsesClass(ParsedFile::class)]
#[UsesClass(TypeReader::class)]
#[UsesClass(TypeShape::class)]
final class RegistrationsTest extends TestCase
{
    public function testBuilderNamesTheSinkOfEachTerminalItIsGiven(): void
    {
        $registrations = new Registrations(new ProgramIndex(), new Dialects(), ['get' => StatementKind::Select]);
        self::assertSame(['laravel.query.get'], array_map(static fn (BuilderCall $call): string => $call->sink, array_values(array_filter($registrations->builder(BuilderPlans::QUERY, 'laravel.query.', null), static fn (BuilderCall $call): bool => $call->role === CallRole::Terminal))));
    }

    public function testEvaluatorsRegisterOneModelPerSymbol(): void
    {
        $index = (new ProgramIndexBuilder())->build([(new SourceParser())->parse('a.php', '<?php class User extends \\Illuminate\\Database\\Eloquent\\Model { public function scopeActive($q) {} public function where() {} } class Db extends \\Illuminate\\Database\\MySqlConnection {}')]);
        $symbols = array_map(static fn (CallEvaluator $call): string => $call->descriptor()->symbol, (new Registrations($index, \SqlCatalog\Facade\Builtins::dialects(), ['get' => StatementKind::Select]))->evaluators('sqlite'));
        self::assertSame(count($symbols), count(array_unique(array_map(strtolower(...), $symbols))));
        self::assertContains('Illuminate\\Support\\Facades\\DB::table', $symbols);
        self::assertContains('Illuminate\\Database\\Eloquent\\Builder::active', $symbols);
        self::assertContains('User::active', $symbols);
        self::assertContains('Db::table', $symbols);
        self::assertNotContains('User::where', $symbols);
    }

    public function testFacadeModelsTheDatabaseFacadeCalls(): void
    {
        $calls = (new Registrations(new ProgramIndex(), new Dialects(), []))->facade();
        self::assertSame(['table' => CallRole::Mutate, 'query' => CallRole::Identity, 'raw' => CallRole::Raw, 'connection' => CallRole::Connection], array_combine(array_map(static fn (BuilderCall $call): string => $call->method, $calls), array_map(static fn (BuilderCall $call): CallRole => $call->role, $calls)));
        self::assertSame(Registrations::CONNECTION, $calls[3]->result);
    }

    public function testConnectionStartsBuildersWithTheGrammarOfTheConnection(): void
    {
        $registrations = new Registrations(new ProgramIndex(), new Dialects(), []);
        self::assertSame([['method' => '@connection', 'args' => ['mysql']]], $registrations->connection('Illuminate\\Database\\MySqlConnection', 'mysql')[0]->start['ops'] ?? null);
        self::assertSame([], $registrations->connection(Registrations::CONNECTION, null)[0]->start['ops'] ?? null);
    }

    public function testAliasesModelTheRawCallsOnTheFrameworkConnectionClassesOnly(): void
    {
        $select = new SinkSpec('laravel.select', SinkCallKind::Method, Registrations::CONNECTION, 'select', SinkRole::Query);
        $registrations = new Registrations(new ProgramIndex(), new Dialects(), [], [$select]);
        self::assertSame(['Illuminate\\Database\\MySqlConnection::select'], array_map(static fn (SinkCall $call): string => $call->symbol, $registrations->aliases('Illuminate\\Database\\MySqlConnection')));
        self::assertSame([], $registrations->aliases(Registrations::CONNECTION));
        self::assertSame([], $registrations->aliases('App\\Db'));
    }

    public function testBuilderModelsEveryMutatorConditionalIdentityAndTerminal(): void
    {
        $calls = (new Registrations(new ProgramIndex(), new Dialects(), ['get' => StatementKind::Select, 'first' => StatementKind::Select]))->builder(BuilderPlans::QUERY, 'laravel.query.', null);
        self::assertCount(count(Registrations::MUTATORS) + 6, $calls);
        self::assertSame(['method' => 'limit', 'args' => [1]], $calls[count($calls) - 1]->effect);
    }

    public function testModelForwardsToABuilderForTheModelExceptForMethodsTheSourceDeclares(): void
    {
        $index = (new ProgramIndexBuilder())->build([(new SourceParser())->parse('a.php', '<?php class Base extends \\Illuminate\\Database\\Eloquent\\Model { public function orderBy() {} } class User extends Base { public function scopeActive($q) {} }')]);
        $model = (new Registrations($index, new Dialects(), ['get' => StatementKind::Select]))->model('User');
        $calls = array_combine(array_map(static fn (BuilderCall $call): string => $call->method, $model), $model);
        self::assertSame([['method' => '@model', 'args' => ['User']]], $calls['get']->start['ops'] ?? null);
        self::assertSame('laravel.model.static.get', $calls['get']->sink);
        self::assertSame(CallRole::Scope, $calls['active']->role);
        self::assertSame('laravel.model.save', $calls['save']->sink);
        self::assertSame('@unmodelled', $calls['save']->start['ops'][1]['method'] ?? null);
        self::assertArrayNotHasKey('orderBy', $calls);
    }

    public function testScopesNameEachLocalScopeWithoutItsPrefix(): void
    {
        $index = (new ProgramIndexBuilder())->build([(new SourceParser())->parse('a.php', '<?php class User extends \\Illuminate\\Database\\Eloquent\\Model { public function scopeForTenant($q) {} public function scope() {} }')]);
        $calls = (new Registrations($index, new Dialects(), []))->scopes(BuilderPlans::ELOQUENT, null);
        self::assertSame([['Illuminate\\Database\\Eloquent\\Builder::forTenant', 'scopeForTenant']], array_map(static fn (BuilderCall $call): array => [$call->symbol, $call->scope], $calls));
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>|null}>
     */
    public static function providerEffects(): iterable
    {
        yield 'first' => ['first', ['method' => 'limit', 'args' => [1]]];
        yield 'value' => ['value', ['method' => 'limit', 'args' => [1]]];
        yield 'sole' => ['sole', ['method' => 'limit', 'args' => [2]]];
        yield 'find' => ['find', ['method' => '@find']];
        yield 'get' => ['get', null];
        yield 'paginate' => ['paginate', null];
        yield 'an unknown run' => ['upsert', ['method' => '@unmodelled', 'args' => ['Unmodelled Laravel execution effects: upsert']]];
    }

    /**
     * @param array<string, mixed>|null $expected
     */
    #[DataProvider('providerEffects')]
    public function testEffectIsWhatAQueryRunLeavesOnItsBuilder(string $method, ?array $expected): void
    {
        self::assertSame($expected, (new Registrations(new ProgramIndex(), new Dialects(), []))->effect($method));
    }

    public function testConnectionClassesIncludeSourceClassesExtendingAConnection(): void
    {
        $index = (new ProgramIndexBuilder())->build([(new SourceParser())->parse('a.php', '<?php class Db extends \\Illuminate\\Database\\PostgresConnection {} class Other {}')]);
        $classes = (new Registrations($index, new Dialects(), []))->connectionClasses();
        self::assertSame([...Registrations::CONNECTIONS, 'Db'], $classes);
    }

    public function testDialectClassIsTheNearestAncestorWithAKnownGrammar(): void
    {
        $index = (new ProgramIndexBuilder())->build([(new SourceParser())->parse('a.php', '<?php class Db extends \\Illuminate\\Database\\PostgresConnection {} class Replica extends Db {} class Loop extends Loop {}')]);
        $registrations = new Registrations($index, \SqlCatalog\Facade\Builtins::dialects(), []);
        self::assertSame('Illuminate\\Database\\PostgresConnection', $registrations->dialectClass('Replica'));
        self::assertSame('Loop', $registrations->dialectClass('Loop'));
    }

    public function testModelClassesAreTheEloquentModelsTheSourceDeclares(): void
    {
        $index = (new ProgramIndexBuilder())->build([(new SourceParser())->parse('a.php', '<?php class User extends \\Illuminate\\Database\\Eloquent\\Model {} class Plain {}')]);
        self::assertSame(['User'], (new Registrations($index, new Dialects(), []))->modelClasses());
    }
}
