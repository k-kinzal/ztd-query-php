<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Analysis\Sink;

use Deriver\Deriver;
use Deriver\Deriver\Evaluator\Call\CallEvaluator;
use Deriver\Deriver\Evaluator\Call\State\InvalidationPolicy;
use Deriver\Deriver\MicroEvaluator;
use Deriver\Deriver\Sources\Source;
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

#[CoversClass(SinkModels::class)]
#[UsesClass(Record::class)]
#[UsesClass(SinkCall::class)]
#[UsesClass(SinkSpec::class)]
final class SinkModelsTest extends TestCase
{
    public function testPreparesReplaceEachPrepareCallItCanBeReachedBy(): void
    {
        $declarations = Deriver::prepare(new Sources([new Source('a.php', '<?php class Db extends PDO { public function log(): void {} }')]))->declarations();
        $models = new SinkModels([
            new SinkSpec('pdo.query', SinkCallKind::Method, 'PDO', 'query', SinkRole::Query, sqlParameter: 0),
            new SinkSpec('pdo.prepare', SinkCallKind::Method, 'PDO', 'prepare', SinkRole::Prepare, sqlParameter: 0),
            new SinkSpec('pdo.prepare.again', SinkCallKind::Method, 'pdo', 'PREPARE', SinkRole::Prepare, sqlParameter: 0),
        ]);

        $evaluators = $models->prepares($declarations);

        self::assertSame(['sql-catalog.pdo.prepare.pdo::prepare', 'sql-catalog.pdo.prepare.db::prepare'], array_map(static fn (MicroEvaluator $evaluator): string => $evaluator->id, $evaluators));
    }

    public function testEvaluatorsModelEveryOtherCallUnderEachSymbol(): void
    {
        $declarations = Deriver::prepare(new Sources([new Source('a.php', '<?php class Db extends PDO { public function log(): void {} }')]))->declarations();
        $models = new SinkModels([
            new SinkSpec('pdo.query', SinkCallKind::Method, 'PDO', 'query', SinkRole::Query, sqlParameter: 0),
            new SinkSpec('pdo.prepare', SinkCallKind::Method, 'PDO', 'prepare', SinkRole::Prepare, sqlParameter: 0),
            new SinkSpec('mysqli.query', SinkCallKind::FunctionCall, null, 'mysqli_query', SinkRole::Query, sqlParameter: 1),
            new SinkSpec('pdo.query.again', SinkCallKind::Method, 'PDO', 'QUERY', SinkRole::Query, sqlParameter: 0),
        ]);

        $evaluators = $models->evaluators($declarations);

        self::assertSame(
            ['sql-catalog.pdo.query.pdo::query', 'sql-catalog.pdo.query.db::query', 'sql-catalog.mysqli.query.mysqli_query'],
            array_map(static fn (CallEvaluator $evaluator): string => $evaluator->descriptor()->id, $evaluators),
        );
    }

    public function testSymbolsAddTheSourceClassesThatInheritTheMethod(): void
    {
        $code = '<?php
            class Db extends PDO { public function log(): void {} }
            class AuditedDb extends Db { public function audit(): void {} }
            class OwnQuery extends PDO { public function query($sql) { return null; } }
            class Unrelated { public function query($sql) { return null; } }';
        $declarations = Deriver::prepare(new Sources([new Source('a.php', $code)]))->declarations();
        $sink = new SinkSpec('pdo.query', SinkCallKind::Method, 'PDO', 'query', SinkRole::Query, sqlParameter: 0);

        self::assertEqualsCanonicalizing(['PDO::query', 'Db::query', 'AuditedDb::query'], (new SinkModels([$sink]))->symbols($sink, $declarations));
    }

    #[DataProvider('providerSymbolsOfFunctions')]
    public function testSymbolsOfAFunctionIsItsName(SinkSpec $sink): void
    {
        $declarations = Deriver::prepare(new Sources([new Source('a.php', '<?php class Db extends PDO { public function log(): void {} }')]))->declarations();

        self::assertSame([$sink->name], (new SinkModels([$sink]))->symbols($sink, $declarations));
    }

    /**
     * @return array<string, array{SinkSpec}>
     */
    public static function providerSymbolsOfFunctions(): array
    {
        return [
            'a function' => [new SinkSpec('mysqli.query', SinkCallKind::FunctionCall, null, 'mysqli_query', SinkRole::Query, sqlParameter: 1)],
            'a method on no class' => [new SinkSpec('any.query', SinkCallKind::Method, null, 'query', SinkRole::Query, sqlParameter: 0)],
        ];
    }

    #[DataProvider('providerInherits')]
    public function testInheritsTellsWhetherAClassReachesTheLibraryMethod(string $class, bool $expected): void
    {
        $code = '<?php
            interface Connection {}
            class Db extends PDO { public function log(): void {} }
            class Child extends Db {}
            class OwnQuery extends PDO { public function query($sql) { return null; } }
            class Implementer implements Connection { public function log(): void {} }
            class Framework extends Vendor\Base {}';
        $declarations = Deriver::prepare(new Sources([new Source('a.php', $code)]))->declarations();
        $models = new SinkModels([], ['Framework' => ['PDO']]);

        self::assertSame($expected, $models->inherits($class, 'PDO', 'query', $declarations) || $models->inherits($class, 'Connection', 'query', $declarations));
    }

    /**
     * @return array<string, array{string, bool}>
     */
    public static function providerInherits(): array
    {
        return [
            'the library class itself' => ['pdo', true],
            'a direct subclass' => ['Db', true],
            'a subclass of a subclass' => ['Child', true],
            'a subclass declaring the method' => ['OwnQuery', false],
            'an implementation of the interface' => ['Implementer', true],
            'a class whose library ancestors are known' => ['Framework', true],
            'a class outside the source' => ['Vendor\\Other', false],
        ];
    }

    public function testInheritsStopsAtACycle(): void
    {
        $declarations = Deriver::prepare(new Sources([new Source('a.php', '<?php class A extends B {} class B extends A {}')]))->declarations();

        self::assertFalse((new SinkModels([]))->inherits('A', 'PDO', 'query', $declarations));
    }

    public function testClassesListsTheGivenClassesAndThoseWithAMethod(): void
    {
        $declarations = Deriver::prepare(new Sources([new Source('a.php', '<?php class Db extends PDO { public function log(): void {} } class Empty_ extends PDO {} function helper() {}')]))->declarations();

        self::assertSame(['Empty_', 'Db'], (new SinkModels([], [], ['Empty_', 'db']))->classes($declarations));
        self::assertSame(['Db'], (new SinkModels([]))->classes($declarations));
    }

    public function testSlotsKeepTheBoundValuesAcrossUnmodelledCalls(): void
    {
        $slots = (new SinkModels([]))->slots();

        self::assertCount(1, $slots);
        self::assertSame(Record::BOUND, $slots[0]->id);
        self::assertSame('array', $slots[0]->type);
        self::assertSame([], $slots[0]->initial?->native());
        self::assertSame(InvalidationPolicy::Preserve, $slots[0]->invalidation);
    }

    public function testNamesListTheCallsToLookForOnce(): void
    {
        $models = new SinkModels([
            new SinkSpec('pdo.query', SinkCallKind::Method, 'PDO', 'query', SinkRole::Query, sqlParameter: 0),
            new SinkSpec('db.query', SinkCallKind::Method, 'Db', 'Query', SinkRole::Query, sqlParameter: 0),
            new SinkSpec('pdo.prepare', SinkCallKind::Method, 'PDO', 'prepare', SinkRole::Prepare, sqlParameter: 0),
            new SinkSpec('pdo.execute', SinkCallKind::Method, 'PDOStatement', 'execute', SinkRole::Execute, valuesParameter: 0),
            new SinkSpec('pdo.bind', SinkCallKind::Method, 'PDOStatement', 'bindValue', SinkRole::Bind, nameParameter: 0, valueParameter: 1),
            new SinkSpec('wp.prepare', SinkCallKind::Method, 'wpdb', 'format', SinkRole::Compose, sqlParameter: 0, valuesFrom: 1),
            new SinkSpec('app.find', SinkCallKind::Method, 'Repo', 'find', SinkRole::Modelled, model: 'repo'),
            new SinkSpec('mysqli.query', SinkCallKind::FunctionCall, null, 'mysqli_query', SinkRole::Query, sqlParameter: 1),
        ]);

        self::assertSame(['Query', 'prepare', 'execute', 'find', 'mysqli_query'], $models->names());
    }

    public function testFunctionSinkNamesTheSinkOfAFunction(): void
    {
        $models = new SinkModels([
            new SinkSpec('pdo.query', SinkCallKind::Method, 'PDO', 'query', SinkRole::Query, sqlParameter: 0),
            new SinkSpec('mysqli.query', SinkCallKind::FunctionCall, null, 'mysqli_query', SinkRole::Query, sqlParameter: 1),
        ]);

        self::assertSame('mysqli.query', $models->functionSink('\\MYSQLI_QUERY'));
        self::assertNull($models->functionSink('query'));
        self::assertNull($models->functionSink('mysqli_prepare'));
    }

    #[DataProvider('providerCarriesText')]
    public function testCarriesTextTellsWhetherAMethodSendsStatementText(string $name, bool $expected): void
    {
        $models = new SinkModels([
            new SinkSpec('pdo.query', SinkCallKind::Method, 'PDO', 'query', SinkRole::Query, sqlParameter: 0),
            new SinkSpec('pdo.prepare', SinkCallKind::Method, 'PDO', 'prepare', SinkRole::Prepare, sqlParameter: 0),
            new SinkSpec('pdo.execute', SinkCallKind::Method, 'PDOStatement', 'execute', SinkRole::Execute, valuesParameter: 0),
            new SinkSpec('app.find', SinkCallKind::Method, 'Repo', 'find', SinkRole::Modelled, model: 'repo'),
            new SinkSpec('mysqli.query', SinkCallKind::FunctionCall, null, 'mysqli_query', SinkRole::Query, sqlParameter: 1),
        ]);

        self::assertSame($expected, $models->carriesText($name));
    }

    /**
     * @return array<string, array{string, bool}>
     */
    public static function providerCarriesText(): array
    {
        return [
            'a query' => ['QUERY', true],
            'a prepare' => ['prepare', true],
            'a modelled call' => ['find', true],
            'a run' => ['execute', false],
            'a function' => ['mysqli_query', false],
            'another method' => ['fetch', false],
        ];
    }
}
