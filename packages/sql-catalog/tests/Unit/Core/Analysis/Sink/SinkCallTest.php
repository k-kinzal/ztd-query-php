<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Analysis\Sink;

use Deriver\Deriver;
use Deriver\Deriver\Contributions;
use Deriver\Deriver\DeriverConfig;
use Deriver\Deriver\Evaluation;
use Deriver\Deriver\EvaluationOperation;
use Deriver\Deriver\Evaluator\Call\CallDescription;
use Deriver\Deriver\Evaluator\Call\DecisionKind;
use Deriver\Deriver\Evaluator\Call\Plan\ActionKind;
use Deriver\Deriver\Evaluator\Call\Plan\Expression;
use Deriver\Deriver\Evaluator\Call\Plan\ExpressionKind;
use Deriver\Deriver\Evaluator\Declaration\Parameter;
use Deriver\Deriver\Evaluator\TargetProfile;
use Deriver\Deriver\Evaluator\Term;
use Deriver\Deriver\Evaluator\TermKind;
use Deriver\Deriver\Sources\Source;
use Deriver\Deriver\Sources\SourceRef;
use Deriver\Deriver\Sources\Sources;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SqlCatalog\Core\Analysis\Record;
use SqlCatalog\Core\Analysis\Sink\SinkCall;
use SqlCatalog\Core\Analysis\Sink\SinkModels;
use SqlCatalog\Core\Extension\SinkCallKind;
use SqlCatalog\Core\Extension\SinkRole;
use SqlCatalog\Core\Extension\SinkSpec;

#[CoversClass(SinkCall::class)]
#[UsesClass(Record::class)]
#[UsesClass(SinkModels::class)]
#[UsesClass(SinkSpec::class)]
final class SinkCallTest extends TestCase
{
    public function testDescriptorRegistersThePlanUnderTheSymbol(): void
    {
        $descriptor = (new SinkCall(new SinkSpec('pdo.query', SinkCallKind::Method, 'PDO', 'query', SinkRole::Query, sqlParameter: 0), 'App\\Db::query'))->descriptor();

        self::assertSame('sql-catalog.pdo.query.app\\db::query', $descriptor->id);
        self::assertSame(SinkCall::VERSION, $descriptor->version);
        self::assertSame('App\\Db::query', $descriptor->symbol);
        self::assertSame(0, $descriptor->priority);
        self::assertTrue($descriptor->replaceSource);
        self::assertSame(['p0'], array_map(static fn (Parameter $parameter): string => $parameter->name, $descriptor->signature->parameters));
    }

    public function testDescriptorOfAModelledCallGivesWayToThePlanOfTheExtension(): void
    {
        $descriptor = (new SinkCall(new SinkSpec('app.find', SinkCallKind::Method, 'App\\Repo', 'find', SinkRole::Modelled, model: 'app.repo'), 'App\\Repo::find'))->descriptor();

        self::assertSame(SinkCall::FALLBACK_PRIORITY, $descriptor->priority);
    }

    public function testEvaluateReturnsAStatementRecordStampedWithTheCall(): void
    {
        $code = '<?php function f(PDO $db) { return $db->query("SELECT 1"); }';
        $query = new SinkSpec('pdo.query', SinkCallKind::Method, 'PDO', 'query', SinkRole::Query, sqlParameter: 0);
        $deriver = Deriver::prepare(new Sources([new Source('a.php', $code)]));
        $deriver = $deriver->withConfig(new DeriverConfig(extensions: new Contributions(evaluators: [new SinkCall($query, 'PDO::query')])));

        self::assertSame(
            ['@sql-catalog' => 'statement', 'sink' => 'pdo.query', 'at' => ['a.php', strpos($code, '$db->query'), 1], 'sql' => 'SELECT 1'],
            $deriver->derive('f#return')[0]->result,
        );
    }

    public function testEvaluateRunsAPreparedStatementWithTheValuesBoundToIt(): void
    {
        $code = "<?php\nfunction g(PDO \$db) {\n    \$statement = \$db->prepare('SELECT * FROM t WHERE id = :id');\n    \$statement->bindValue(':id', 7);\n    return \$statement->execute();\n}\n";
        $prepare = new SinkSpec('pdo.prepare', SinkCallKind::Method, 'PDO', 'prepare', SinkRole::Prepare, sqlParameter: 0, handleType: 'PDOStatement');
        $execute = new SinkSpec('pdo.statement.execute', SinkCallKind::Method, 'PDOStatement', 'execute', SinkRole::Execute, valuesParameter: 0);
        $bind = new SinkSpec('pdo.statement.bindValue', SinkCallKind::Method, 'PDOStatement', 'bindValue', SinkRole::Bind, nameParameter: 0, valueParameter: 1);
        $deriver = Deriver::prepare(new Sources([new Source('a.php', $code)]));
        $deriver = $deriver->withConfig(new DeriverConfig(
            evaluators: [(new SinkCall($prepare, 'PDO::prepare'))->evaluator()],
            extensions: new Contributions(evaluators: [new SinkCall($execute, 'PDOStatement::execute'), new SinkCall($bind, 'PDOStatement::bindValue')], stateSlots: (new SinkModels([]))->slots()),
        ));

        $record = $deriver->derive('g#return')[0]->result;

        self::assertInstanceOf(Term::class, $record);
        self::assertSame(Record::EXECUTE, Record::kindOf($record));
        self::assertSame('pdo.statement.execute', Record::field($record, 'sink')?->literal);
        self::assertSame(['a.php', strpos($code, '$statement->execute'), 5], Record::site($record));
        self::assertNull(Record::field($record, 'values')?->literal);
        self::assertSame([':id' => 7], Record::field($record, 'bound')?->native());
        self::assertSame(
            ['@sql-catalog' => 'statement', 'sink' => 'pdo.prepare', 'at' => ['a.php', strpos($code, '$db->prepare'), 3], 'sql' => 'SELECT * FROM t WHERE id = :id'],
            Record::prepared(Record::field($record, 'prepared') ?? Term::constant(null))?->native(),
        );
    }

    public function testEvaluateComposesTextWithTheValuesFormattedIntoIt(): void
    {
        $compose = new SinkSpec('wordpress.prepare', SinkCallKind::Method, 'wpdb', 'prepare', SinkRole::Compose, sqlParameter: 0, valuesFrom: 1);
        $deriver = Deriver::prepare(new Sources([new Source('a.php', '<?php function h(wpdb $wpdb) { return $wpdb->prepare("SELECT %d, %s", 1, "a"); }')]));
        $deriver = $deriver->withConfig(new DeriverConfig(extensions: new Contributions(evaluators: [new SinkCall($compose, 'wpdb::prepare')])));

        self::assertSame(['@sql-catalog' => 'compose', 'sql' => 'SELECT %d, %s', 'values' => [1 => 1, 2 => 'a']], $deriver->derive('h#return')[0]->result);
    }

    public function testEvaluateRecordsTheArgumentsOfAModelledCall(): void
    {
        $code = '<?php function i(App\\Repo $repo) { return $repo->find(5, "x"); }';
        $modelled = new SinkSpec('app.find', SinkCallKind::Method, 'App\\Repo', 'find', SinkRole::Modelled, model: 'app.repo');
        $deriver = Deriver::prepare(new Sources([new Source('a.php', $code)]));
        $deriver = $deriver->withConfig(new DeriverConfig(extensions: new Contributions(evaluators: [new SinkCall($modelled, 'App\\Repo::find')])));

        self::assertSame(
            ['@sql-catalog' => 'model', 'sink' => 'app.find', 'at' => ['a.php', strpos($code, '$repo->find'), 1], 'model' => 'app.repo', 'payload' => [5, 'x']],
            $deriver->derive('i#return')[0]->result,
        );
    }

    #[DataProvider('providerEvaluatePlans')]
    public function testEvaluateHandlesEveryRole(SinkSpec $spec, ActionKind $first): void
    {
        $call = new SinkCall($spec, 'App\\Db::run');
        $decision = $call->evaluate(new CallDescription('App\\Db::run', $call->signature(), new TargetProfile(), source: new SourceRef('s', 'a.php', 10, 20, 2)));

        self::assertSame(DecisionKind::Handled, $decision->kind);
        self::assertSame($first, $decision->plan?->actions[0]->operation);
    }

    /**
     * @return array<string, array{SinkSpec, ActionKind}>
     */
    public static function providerEvaluatePlans(): array
    {
        return [
            'a query' => [new SinkSpec('db.query', SinkCallKind::Method, 'App\\Db', 'run', SinkRole::Query, sqlParameter: 0), ActionKind::Return],
            'a prepare' => [new SinkSpec('db.prepare', SinkCallKind::Method, 'App\\Db', 'run', SinkRole::Prepare, sqlParameter: 0), ActionKind::Return],
            'a run' => [new SinkSpec('db.execute', SinkCallKind::Method, 'App\\Db', 'run', SinkRole::Execute, valuesParameter: 0), ActionKind::Return],
            'a bind' => [new SinkSpec('db.bind', SinkCallKind::Method, 'App\\Db', 'run', SinkRole::Bind, nameParameter: 0, valueParameter: 1), ActionKind::StateWrite],
            'a composition' => [new SinkSpec('db.compose', SinkCallKind::Method, 'App\\Db', 'run', SinkRole::Compose, sqlParameter: 0, valuesFrom: 1), ActionKind::Return],
            'a modelled call' => [new SinkSpec('db.model', SinkCallKind::Method, 'App\\Db', 'run', SinkRole::Modelled, model: 'db'), ActionKind::Return],
        ];
    }

    public function testEvaluateWithoutASourceStampsNoSite(): void
    {
        $call = new SinkCall(new SinkSpec('pdo.query', SinkCallKind::Method, 'PDO', 'query', SinkRole::Query, sqlParameter: 0), 'PDO::query');
        $plan = $call->evaluate(new CallDescription('PDO::query', $call->signature(), new TargetProfile()))->plan;

        self::assertNotNull($plan);
        $record = $plan->actions[0]->operands[0];
        self::assertSame('sql', $record->operands[1]->constant?->literal);
        self::assertSame('at', $record->operands[0]->operands[1]->constant?->literal);
        self::assertSame(TermKind::Constant, $record->operands[0]->operands[2]->constant?->kind);
        self::assertNull($record->operands[0]->operands[2]->constant->literal);
    }

    /**
     * @param list<array{string, bool}> $expected
     */
    #[DataProvider('providerSignature')]
    public function testSignatureNamesTheParametersByPosition(SinkSpec $spec, array $expected): void
    {
        $parameters = (new SinkCall($spec, 'f'))->signature()->parameters;

        self::assertSame($expected, array_map(static fn (Parameter $parameter): array => [$parameter->name, $parameter->variadic], $parameters));
    }

    /**
     * @return array<string, array{SinkSpec, list<array{string, bool}>}>
     */
    public static function providerSignature(): array
    {
        return [
            'text first' => [new SinkSpec('pdo.query', SinkCallKind::Method, 'PDO', 'query', SinkRole::Query, sqlParameter: 0), [['p0', false]]],
            'text second' => [new SinkSpec('mysqli.query', SinkCallKind::FunctionCall, null, 'mysqli_query', SinkRole::Query, sqlParameter: 1), [['p0', false], ['p1', false]]],
            'text and values' => [new SinkSpec('db.query', SinkCallKind::Method, 'Db', 'query', SinkRole::Query, sqlParameter: 0, valuesParameter: 2), [['p0', false], ['p1', false], ['p2', false]]],
            'a name and a value' => [new SinkSpec('pdo.bind', SinkCallKind::Method, 'PDOStatement', 'bindValue', SinkRole::Bind, nameParameter: 0, valueParameter: 1), [['p0', false], ['p1', false]]],
            'values from the second argument' => [new SinkSpec('mysqli.bind', SinkCallKind::Method, 'mysqli_stmt', 'bind_param', SinkRole::Bind, valuesFrom: 1), [['p0', false], ['rest', true]]],
            'text and values from the second argument' => [new SinkSpec('wp.prepare', SinkCallKind::Method, 'wpdb', 'prepare', SinkRole::Compose, sqlParameter: 0, valuesFrom: 1), [['p0', false], ['rest', true]]],
            'a run without values' => [new SinkSpec('mysqli.execute', SinkCallKind::Method, 'mysqli_stmt', 'execute', SinkRole::Execute), []],
            'a modelled call' => [new SinkSpec('app.find', SinkCallKind::Method, 'Repo', 'find', SinkRole::Modelled, model: 'repo'), [['arguments', true]]],
        ];
    }

    public function testSignatureDefaultsAnOmittedArgumentToNull(): void
    {
        $parameters = (new SinkCall(new SinkSpec('pdo.execute', SinkCallKind::Method, 'PDOStatement', 'execute', SinkRole::Execute, valuesParameter: 0), 'PDOStatement::execute'))->signature()->parameters;

        self::assertSame(TermKind::Constant, $parameters[0]->default?->kind);
        self::assertNull($parameters[0]->default->literal);
    }

    public function testStatementRecordsTheTextAndTheValuesInSeparateFields(): void
    {
        $at = Expression::literal(Record::at('a.php', 1, 1));
        $call = new SinkCall(new SinkSpec('db.query', SinkCallKind::Method, 'Db', 'query', SinkRole::Query, sqlParameter: 0, valuesParameter: 1), 'Db::query');

        $values = $call->statement($at);
        $sql = $values->operands[0];
        $site = $sql->operands[0];
        $sink = $site->operands[0];

        self::assertSame(
            ['values', 'sql', 'at', 'sink'],
            [$values->operands[1]->constant?->literal, $sql->operands[1]->constant?->literal, $site->operands[1]->constant?->literal, $sink->operands[1]->constant?->literal],
        );
        self::assertSame([ExpressionKind::Parameter, 'p1'], [$values->operands[2]->operation, $values->operands[2]->name]);
        self::assertSame([ExpressionKind::Parameter, 'p0'], [$sql->operands[2]->operation, $sql->operands[2]->name]);
        self::assertSame($at, $site->operands[2]);
        self::assertSame('db.query', $sink->operands[2]->constant?->literal);
        self::assertSame(['@sql-catalog' => 'statement'], $sink->operands[0]->constant?->native());
    }

    public function testStatementWithoutValuesHasNoValuesField(): void
    {
        $call = new SinkCall(new SinkSpec('pdo.query', SinkCallKind::Method, 'PDO', 'query', SinkRole::Query, sqlParameter: 0), 'PDO::query');

        $sql = $call->statement(Expression::literal(Term::constant(null)));

        self::assertSame('sql', $sql->operands[1]->constant?->literal);
        self::assertSame('at', $sql->operands[0]->operands[1]->constant?->literal);
        self::assertSame('sink', $sql->operands[0]->operands[0]->operands[1]->constant?->literal);
        self::assertSame(ExpressionKind::Constant, $sql->operands[0]->operands[0]->operands[0]->operation);
    }

    public function testPrepareReturnsAStatementObjectHoldingTheText(): void
    {
        $call = new SinkCall(new SinkSpec('pdo.prepare', SinkCallKind::Method, 'PDO', 'prepare', SinkRole::Prepare, sqlParameter: 0, handleType: 'PDOStatement'), 'PDO::prepare');
        $evaluation = new Evaluation(EvaluationOperation::Function, 'PDO::prepare', new SourceRef('s', 'a.php', 42, 60, 3), static fn (int|string $key): Term => Term::constant('SELECT ?'), arguments: [0]);

        $handle = $call->prepare($evaluation);

        self::assertNotNull($handle);
        self::assertSame('sql-catalog:handle:42:a.php', $handle->literal);
        self::assertSame('PDOStatement', $handle->attributes['class']);
        self::assertSame(['@sql-catalog' => 'statement', 'sink' => 'pdo.prepare', 'at' => ['a.php', 42, 3], 'sql' => 'SELECT ?'], Record::prepared($handle)?->native());
    }

    public function testPrepareReadsTheTextAtItsPositionAndDefaultsTheClass(): void
    {
        $call = new SinkCall(new SinkSpec('db.prepare', SinkCallKind::FunctionCall, null, 'db_prepare', SinkRole::Prepare, sqlParameter: 1), 'db_prepare');
        $evaluation = new Evaluation(EvaluationOperation::Function, 'db_prepare', new SourceRef('s', 'a.php', 0, 9), static fn (int|string $key): Term => Term::constant('argument ' . $key), arguments: [0, 1]);

        $handle = $call->prepare($evaluation);

        self::assertNotNull($handle);
        self::assertSame('stdClass', $handle->attributes['class']);
        self::assertSame('argument 1', Record::field(Record::prepared($handle) ?? Term::constant(null), 'sql')?->literal);
    }

    public function testPrepareDeclinesACallWithoutTheText(): void
    {
        $call = new SinkCall(new SinkSpec('pdo.prepare', SinkCallKind::Method, 'PDO', 'prepare', SinkRole::Prepare, sqlParameter: 0), 'PDO::prepare');
        $evaluation = new Evaluation(EvaluationOperation::Function, 'PDO::prepare', new SourceRef('s', 'a.php', 0, 9), static fn (int|string $key): Term => Term::constant(null), arguments: ['query']);

        self::assertNull($call->prepare($evaluation));
    }

    public function testEvaluatorReplacesThePrepareCall(): void
    {
        $evaluator = (new SinkCall(new SinkSpec('pdo.prepare', SinkCallKind::Method, 'PDO', 'prepare', SinkRole::Prepare, sqlParameter: 0), 'App\\Db::prepare'))->evaluator();

        self::assertSame('sql-catalog.pdo.prepare.app\\db::prepare', $evaluator->id);
        self::assertSame(SinkCall::VERSION, $evaluator->version);
        self::assertSame(EvaluationOperation::Function, $evaluator->operation);
        self::assertSame('app\\db::prepare', $evaluator->name);
    }

    public function testBindWritesTheValueUnderItsName(): void
    {
        $plan = (new SinkCall(new SinkSpec('pdo.bind', SinkCallKind::Method, 'PDOStatement', 'bindValue', SinkRole::Bind, nameParameter: 0, valueParameter: 1), 'PDOStatement::bindValue'))->bind();

        self::assertSame([ActionKind::StateWrite, ActionKind::Return], array_map(static fn ($action): ActionKind => $action->operation, $plan->actions));
        self::assertSame(Record::BOUND, $plan->actions[0]->name);
        $value = $plan->actions[0]->operands[1];
        self::assertSame(ExpressionKind::ArraySet, $value->operation);
        self::assertSame([ExpressionKind::State, 'p0', 'p1'], [$value->operands[0]->operation, $value->operands[1]->name, $value->operands[2]->name]);
        self::assertSame([Record::BOUND], $plan->reads);
        self::assertSame([Record::BOUND], $plan->writes);
    }

    public function testBindOfValuesFromAnArgumentOnReplacesTheBoundValues(): void
    {
        $plan = (new SinkCall(new SinkSpec('mysqli.bind', SinkCallKind::Method, 'mysqli_stmt', 'bind_param', SinkRole::Bind, valuesFrom: 1), 'mysqli_stmt::bind_param'))->bind();
        $value = $plan->actions[0]->operands[1];

        self::assertSame([ExpressionKind::Parameter, 'rest'], [$value->operation, $value->name]);
    }

    public function testExecuteReturnsTheRunWithItsStatementAndValues(): void
    {
        $at = Expression::literal(Record::at('a.php', 1, 1));
        $plan = (new SinkCall(new SinkSpec('pdo.execute', SinkCallKind::Method, 'PDOStatement', 'execute', SinkRole::Execute, valuesParameter: 0), 'PDOStatement::execute'))->execute($at);

        $bound = $plan->actions[0]->operands[0];
        $values = $bound->operands[0];
        $prepared = $values->operands[0];
        $site = $prepared->operands[0];

        self::assertSame(ActionKind::Return, $plan->actions[0]->operation);
        self::assertSame(
            ['bound', 'values', 'prepared', 'at', 'sink'],
            [$bound->operands[1]->constant?->literal, $values->operands[1]->constant?->literal, $prepared->operands[1]->constant?->literal, $site->operands[1]->constant?->literal, $site->operands[0]->operands[1]->constant?->literal],
        );
        self::assertSame([ExpressionKind::State, Record::BOUND], [$bound->operands[2]->operation, $bound->operands[2]->name]);
        self::assertSame('p0', $values->operands[2]->name);
        self::assertSame('this', $prepared->operands[2]->name);
        self::assertSame($at, $site->operands[2]);
        self::assertSame([Record::BOUND], $plan->reads);
    }

    #[DataProvider('providerValues')]
    public function testValuesReadsTheValuesArgument(SinkSpec $spec, ExpressionKind $kind, string $name): void
    {
        $values = (new SinkCall($spec, 'f'))->values();

        self::assertSame([$kind, $name], [$values->operation, $values->name]);
    }

    /**
     * @return array<string, array{SinkSpec, ExpressionKind, string}>
     */
    public static function providerValues(): array
    {
        return [
            'an array of values' => [new SinkSpec('db.query', SinkCallKind::Method, 'Db', 'query', SinkRole::Query, sqlParameter: 0, valuesParameter: 1), ExpressionKind::Parameter, 'p1'],
            'values from an argument on' => [new SinkSpec('wp.prepare', SinkCallKind::Method, 'wpdb', 'prepare', SinkRole::Compose, sqlParameter: 0, valuesFrom: 1), ExpressionKind::Parameter, 'rest'],
            'no values' => [new SinkSpec('pdo.query', SinkCallKind::Method, 'PDO', 'query', SinkRole::Query, sqlParameter: 0), ExpressionKind::Constant, ''],
        ];
    }

    public function testArgumentIsTheParameterAtThePositionOrNull(): void
    {
        $call = new SinkCall(new SinkSpec('pdo.query', SinkCallKind::Method, 'PDO', 'query', SinkRole::Query, sqlParameter: 0), 'PDO::query');

        self::assertSame([ExpressionKind::Parameter, 'p2'], [$call->argument(2)->operation, $call->argument(2)->name]);
        self::assertSame(ExpressionKind::Constant, $call->argument(null)->operation);
        self::assertNull($call->argument(null)->constant?->literal);
    }
}
