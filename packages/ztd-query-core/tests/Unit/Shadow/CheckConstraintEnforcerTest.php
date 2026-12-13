<?php

declare(strict_types=1);

namespace Tests\Unit\Shadow;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Tests\Fake\EvaluatingCheckDialect;
use Tests\Fake\FakeCheckDialect;
use Tests\Fake\FakeConnection;
use Tests\Fake\FakeStatement;
use ZtdQuery\Connection\Exception\DatabaseException;
use ZtdQuery\Exception\Constraint\CheckViolationException;
use ZtdQuery\Schema\CheckConstraint;
use ZtdQuery\Schema\RowSet;
use ZtdQuery\Schema\TableDefinition;
use ZtdQuery\Schema\TableDefinitionRegistry;
use ZtdQuery\Shadow\CheckConstraintEnforcer;
use ZtdQuery\Shadow\ShadowStore;
use ZtdQuery\Shadow\StatementRowChecks;

#[CoversClass(CheckConstraintEnforcer::class)]
#[UsesClass(CheckConstraint::class)]
#[UsesClass(CheckViolationException::class)]
#[UsesClass(DatabaseException::class)]
#[UsesClass(RowSet::class)]
#[UsesClass(ShadowStore::class)]
#[UsesClass(TableDefinition::class)]
#[UsesClass(TableDefinitionRegistry::class)]
#[UsesClass(FakeStatement::class)]
#[UsesClass(StatementRowChecks::class)]
final class CheckConstraintEnforcerTest extends TestCase
{
    public function testEnforceRefusesWithTheConstraintTheDatabaseReports(): void
    {
        $store = new ShadowStore();
        $registry = new TableDefinitionRegistry();
        $registry->register('t', new TableDefinition(['qty'], [], [], [], [], checkConstraints: [new CheckConstraint('a', 'qty > 0'), new CheckConstraint('b', 'qty < 9')]));
        $before = $store->snapshot();
        $store->set('t', [['qty' => 20]]);
        $connection = new FakeConnection(['PROBE t 0,1' => [['broken' => '1']]]);

        $this->expectException(CheckViolationException::class);
        $this->expectExceptionMessage('broken b');

        (new CheckConstraintEnforcer($store, $registry, new FakeCheckDialect(), $connection))->enforce($before, $registry->snapshot(), 'INSERT');
    }

    public function testEnforceKeepsRowsTheDatabaseFindsNoConstraintBroken(): void
    {
        $store = new ShadowStore();
        $registry = new TableDefinitionRegistry();
        $registry->register('t', new TableDefinition(['qty'], [], [], [], [], checkConstraints: [new CheckConstraint('a', 'qty > 0')]));
        $before = $store->snapshot();
        $store->set('t', [['qty' => 5]]);
        $connection = new FakeConnection(['PROBE t 0' => [['broken' => null]]]);

        (new CheckConstraintEnforcer($store, $registry, new FakeCheckDialect(), $connection))->enforce($before, $registry->snapshot(), 'INSERT');

        self::assertSame(['PROBE t 0'], $connection->queries);
    }

    public function testEnforceAsksOnlyAboutEnforcedConstraints(): void
    {
        $store = new ShadowStore();
        $registry = new TableDefinitionRegistry();
        $registry->register('t', new TableDefinition(['qty'], [], [], [], [], checkConstraints: [new CheckConstraint('a', 'qty > 0', false), new CheckConstraint('b', 'qty < 9')]));
        $before = $store->snapshot();
        $store->set('t', [['qty' => 5]]);
        $connection = new FakeConnection();

        (new CheckConstraintEnforcer($store, $registry, new FakeCheckDialect(), $connection))->enforce($before, $registry->snapshot(), 'INSERT');

        self::assertSame(['PROBE t 1'], $connection->queries);
    }

    public function testEnforceDoesNotAskAboutTablesTheStatementLeftAsTheyWere(): void
    {
        $store = new ShadowStore();
        $store->set('t', [['qty' => 5]]);
        $registry = new TableDefinitionRegistry();
        $registry->register('t', new TableDefinition(['qty'], [], [], [], [], checkConstraints: [new CheckConstraint('a', 'qty > 0')]));
        $registry->register('u', new TableDefinition(['qty'], [], [], [], []));
        $before = $store->snapshot();
        $store->set('u', [['qty' => -1]]);
        $connection = new FakeConnection();

        (new CheckConstraintEnforcer($store, $registry, new FakeCheckDialect(), $connection))->enforce($before, $registry->snapshot(), 'INSERT');

        self::assertSame([], $connection->queries);
    }

    public function testEnforceDoesNotAskAboutATableWithoutRows(): void
    {
        $store = new ShadowStore();
        $store->set('t', [['qty' => 5]]);
        $registry = new TableDefinitionRegistry();
        $registry->register('t', new TableDefinition(['qty'], [], [], [], [], checkConstraints: [new CheckConstraint('a', 'qty > 0')]));
        $before = $store->snapshot();
        $store->set('t', []);
        $connection = new FakeConnection();

        (new CheckConstraintEnforcer($store, $registry, new FakeCheckDialect(), $connection))->enforce($before, $registry->snapshot(), 'DELETE');

        self::assertSame([], $connection->queries);
    }

    public function testEnforceAsksAboutTheRowsOfATableWhoseDeclarationChanged(): void
    {
        $store = new ShadowStore();
        $store->set('t', [['qty' => 5]]);
        $registry = new TableDefinitionRegistry();
        $registry->register('t', new TableDefinition(['qty'], [], [], [], []));
        $before = $store->snapshot();
        $definitions = $registry->snapshot();
        $registry->register('t', new TableDefinition(['qty'], [], [], [], [], checkConstraints: [new CheckConstraint('a', 'qty > 9')]));
        $connection = new FakeConnection(['PROBE t 0' => [['broken' => 0]]]);

        $this->expectException(CheckViolationException::class);
        $this->expectExceptionMessage('altered a');

        (new CheckConstraintEnforcer($store, $registry, new FakeCheckDialect(), $connection))->enforce($before, $definitions, 'ALTER TABLE t ADD CHECK (qty > 9)');
    }

    public function testBrokenKeyReadsTheFirstValueTheProbeReturns(): void
    {
        $connection = new FakeConnection(['P' => [['k' => '2']], 'Q' => [['k' => null]], 'R' => [], 'S' => [['k' => 'x']]]);
        $enforcer = new CheckConstraintEnforcer(new ShadowStore(), new TableDefinitionRegistry(), new FakeCheckDialect(), $connection);

        self::assertSame(2, $enforcer->brokenKey('P'));
        self::assertNull($enforcer->brokenKey('Q'));
        self::assertNull($enforcer->brokenKey('R'));
        self::assertNull($enforcer->brokenKey('S'));
    }

    public function testBrokenKeyFailsWhenTheDatabaseCannotAnswer(): void
    {
        $connection = new FakeConnection();
        $connection->failOnQuery('P');
        $enforcer = new CheckConstraintEnforcer(new ShadowStore(), new TableDefinitionRegistry(), new FakeCheckDialect(), $connection);

        $this->expectException(DatabaseException::class);

        $enforcer->brokenKey('P');
    }

    public function testValuesReadsTheFirstRowAsText(): void
    {
        $connection = new FakeConnection(['P' => [['a' => '2', 'b' => null, 'c' => 3, 'd' => 1.5]], 'R' => []]);
        $enforcer = new CheckConstraintEnforcer(new ShadowStore(), new TableDefinitionRegistry(), new FakeCheckDialect(), $connection);

        self::assertSame(['2', null, '3', '1.5'], $enforcer->values('P'));
        self::assertSame([], $enforcer->values('R'));
    }

    public function testValuesFailsWhenTheDatabaseCannotAnswer(): void
    {
        $connection = new FakeConnection();
        $connection->failOnQuery('P');
        $enforcer = new CheckConstraintEnforcer(new ShadowStore(), new TableDefinitionRegistry(), new FakeCheckDialect(), $connection);

        $this->expectException(DatabaseException::class);

        $enforcer->values('P');
    }

    public function testForStatementReturnsRowChecksThatRefuseWithTheStatement(): void
    {
        $store = new ShadowStore();
        $registry = new TableDefinitionRegistry();
        $registry->register('t', new TableDefinition(['qty'], [], [], [], [], checkConstraints: [new CheckConstraint('a', 'qty > 0')]));
        $connection = new FakeConnection();
        $dialect = new EvaluatingCheckDialect($store, $connection);

        $refusal = (new CheckConstraintEnforcer($store, $registry, $dialect, $connection))->forStatement('INSERT INTO t VALUES (-1)')->refusal('t', ['qty' => -1]);

        self::assertInstanceOf(CheckViolationException::class, $refusal);
        self::assertSame('INSERT INTO t VALUES (-1)', $refusal->getSql());
    }

    public function testEnforceDoesNotAskAgainAboutRowsTheStatementAlreadyAskedAbout(): void
    {
        $store = new ShadowStore();
        $registry = new TableDefinitionRegistry();
        $registry->register('t', new TableDefinition(['qty'], [], [], [], [], checkConstraints: [new CheckConstraint('a', 'qty > 0')]));
        $connection = new FakeConnection();
        $enforcer = new CheckConstraintEnforcer($store, $registry, new EvaluatingCheckDialect($store, $connection), $connection);
        $before = $store->snapshot();
        $checked = $enforcer->forStatement('INSERT');
        $checked->prepare('t', [['qty' => 1], ['qty' => 2]]);
        $store->set('t', [['qty' => 1], ['qty' => 2]]);

        $enforcer->enforce($before, $registry->snapshot(), 'INSERT', $checked);

        self::assertCount(1, $connection->queries);
    }

    public function testEnforceRefusesForTheFirstRowInTheOrderTheTableHoldsThem(): void
    {
        $store = new ShadowStore();
        $store->set('t', [['qty' => 5]]);
        $registry = new TableDefinitionRegistry();
        $registry->register('t', new TableDefinition(['qty'], [], [], [], []));
        $before = $store->snapshot();
        $definitions = $registry->snapshot();
        $store->set('t', [['qty' => 5], ['qty' => 30], ['qty' => -1]]);
        $registry->register('t', new TableDefinition(['qty'], [], [], [], [], checkConstraints: [new CheckConstraint('a', 'qty > 0'), new CheckConstraint('b', 'qty < 9')]));
        $connection = new FakeConnection();

        $this->expectExceptionMessage('altered b');

        (new CheckConstraintEnforcer($store, $registry, new EvaluatingCheckDialect($store, $connection), $connection))->enforce($before, $definitions, 'ALTER TABLE');
    }

    public function testNewRowsAnswersTheRowsNoRowBeforeTheStatementEquals(): void
    {
        $enforcer = new CheckConstraintEnforcer(new ShadowStore(), new TableDefinitionRegistry(), new FakeCheckDialect(), new FakeConnection());

        self::assertSame(
            [1 => ['qty' => 2], 3 => ['qty' => 3]],
            $enforcer->newRows([['qty' => 1], ['qty' => 4]], [['qty' => 1], ['qty' => 2], ['qty' => 4], ['qty' => 3]]),
        );
    }
}
