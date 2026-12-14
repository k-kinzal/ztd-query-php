<?php

declare(strict_types=1);

namespace Tests\Unit\Schema;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use ZtdQuery\Schema\TableDefinition;
use ZtdQuery\Schema\TableDefinitionRegistry;

#[UsesClass(TableDefinition::class)]
#[CoversClass(TableDefinitionRegistry::class)]
final class TableDefinitionRegistryTest extends TestCase
{
    public function testSnapshotRestoreReplacesRegistryState(): void
    {
        $registry = new TableDefinitionRegistry();
        $definition = new TableDefinition(['id'], ['id' => 'INT'], ['id'], ['id'], []);
        $registry->register('users', $definition);
        $snapshot = $registry->snapshot();

        $registry->unregister('users');
        $registry->restore($snapshot);

        self::assertSame($definition, $registry->get('users'));
    }

    public function testRegisterAndGet(): void
    {
        $registry = new TableDefinitionRegistry();
        $definition = new TableDefinition(['id'], ['id' => 'INT'], [], [], []);

        $registry->register('users', $definition);

        self::assertSame($definition, $registry->get('users'));
    }

    public function testRemovedDefinitionIsInactiveUntilRegisteredAgain(): void
    {
        $registry = new TableDefinitionRegistry();
        $definition = new TableDefinition(['id'], ['id' => 'INT'], [], [], []);
        $replacement = new TableDefinition(['code'], ['code' => 'TEXT'], [], [], []);
        $registry->register('users', $definition);

        $registry->markRemoved('users');

        self::assertFalse($registry->has('users'));
        self::assertNull($registry->get('users'));
        self::assertTrue($registry->isRemoved('users'));
        self::assertSame(['users' => $definition], $registry->getAllRemoved());

        $registry->register('users', $replacement);

        self::assertSame($replacement, $registry->get('users'));
        self::assertFalse($registry->isRemoved('users'));
        self::assertSame([], $registry->getAllRemoved());
    }

    public function testSnapshotRestoreIncludesRemovedDefinitions(): void
    {
        $registry = new TableDefinitionRegistry();
        $definition = new TableDefinition(['id'], ['id' => 'INT'], [], [], []);
        $registry->register('users', $definition);
        $registry->markRemoved('users');
        $snapshot = $registry->snapshot();

        $registry->unregister('users');
        self::assertFalse($registry->isRemoved('users'));

        $registry->restore($snapshot);

        self::assertTrue($registry->isRemoved('users'));
        self::assertSame(['users' => $definition], $registry->getAllRemoved());
    }

    public function testClearGetAllClearRemovesActiveAndRemovedDefinitions(): void
    {
        $registry = new TableDefinitionRegistry();
        $definition = new TableDefinition(['id'], ['id' => 'INT'], [], [], []);
        $registry->register('active', $definition);
        $registry->register('removed', $definition);
        $registry->markRemoved('removed');

        $registry->clear();

        self::assertSame([], $registry->getAll());
        self::assertSame([], $registry->getAllRemoved());
    }

    public function testGetReturnsNullForUnknownTable(): void
    {
        $registry = new TableDefinitionRegistry();

        self::assertNull($registry->get('nonexistent'));
    }

    public function testHas(): void
    {
        $registry = new TableDefinitionRegistry();
        $definition = new TableDefinition(['id'], ['id' => 'INT'], [], [], []);

        $registry->register('users', $definition);

        self::assertTrue($registry->has('users'));
        self::assertFalse($registry->has('nonexistent'));
    }

    public function testGetAllAnswersEveryTableStillDescribed(): void
    {
        $registry = new TableDefinitionRegistry();
        $order = new TableDefinition(['id'], [], ['id'], [], []);
        $registry->register('order', $order);

        self::assertSame(['order' => $order], $registry->getAll());
    }

    public function testGetAllRemovedAnswersTheTablesThatWereDropped(): void
    {
        $registry = new TableDefinitionRegistry();
        $order = new TableDefinition(['id'], [], ['id'], [], []);
        $registry->register('order', $order);
        $registry->markRemoved('order');

        self::assertSame(['order' => $order], $registry->getAllRemoved());
        self::assertSame([], $registry->getAll());
    }

    public function testMarkRemovedDoesNothingForATableNothingDescribed(): void
    {
        $registry = new TableDefinitionRegistry();

        $registry->markRemoved('order');

        self::assertSame([], $registry->getAllRemoved());
    }

    public function testIsRemovedTellsADroppedTableFromOneThatWasNeverThere(): void
    {
        $registry = new TableDefinitionRegistry();
        $registry->register('order', new TableDefinition(['id'], [], ['id'], [], []));
        $registry->markRemoved('order');

        self::assertTrue($registry->isRemoved('order'));
        self::assertFalse($registry->isRemoved('other'));
    }

    public function testHasAnyTablesIsFalseUntilOneIsRegistered(): void
    {
        $registry = new TableDefinitionRegistry();

        self::assertFalse($registry->hasAnyTables());

        $registry->register('order', new TableDefinition(['id'], [], ['id'], [], []));

        self::assertTrue($registry->hasAnyTables());
    }

    public function testUnregisterLeavesNoTraceOfTheTableAtAll(): void
    {
        $registry = new TableDefinitionRegistry();
        $registry->register('order', new TableDefinition(['id'], [], ['id'], [], []));
        $registry->markRemoved('order');

        $registry->unregister('order');

        self::assertFalse($registry->isRemoved('order'));
        self::assertNull($registry->get('order'));
    }

    public function testRestorePutsBackWhatWasDroppedAsWellAsWhatWasThere(): void
    {
        $registry = new TableDefinitionRegistry();
        $registry->register('order', new TableDefinition(['id'], [], ['id'], [], []));
        $registry->markRemoved('order');
        $snapshot = $registry->snapshot();
        $registry->clear();

        $registry->restore($snapshot);

        self::assertTrue($registry->isRemoved('order'));
    }

    public function testUseNamespaceKeepsTheTablesOfEachNamespaceApart(): void
    {
        $registry = new TableDefinitionRegistry();
        $a = new TableDefinition(['id'], ['id' => 'INT'], [], [], []);
        $b = new TableDefinition(['code'], ['code' => 'TEXT'], [], [], []);
        $registry->register('contacts', $a);

        $registry->useNamespace('b');
        self::assertSame('b', $registry->namespace());
        self::assertFalse($registry->has('contacts'));
        $registry->register('contacts', $b);
        $registry->markRemoved('contacts');
        self::assertSame(['contacts' => $a], $registry->getAllIn(null));
        self::assertSame([], $registry->getAllIn('c'));

        $registry->useNamespace(null);
        self::assertSame($a, $registry->get('contacts'));
        self::assertSame([], $registry->getAllRemoved());
        self::assertSame([], $registry->getAllIn('b'));
        self::assertSame(['contacts' => $a], $registry->getAllIn(null));
        $registry->useNamespace(null);
        self::assertNull($registry->namespace());

        $registry->useNamespace('b');
        self::assertTrue($registry->isRemoved('contacts'));
    }

    public function testRestoreRestoresEveryNamespaceAndKeepsTheCurrentOne(): void
    {
        $registry = new TableDefinitionRegistry();
        $a = new TableDefinition(['id'], ['id' => 'INT'], [], [], []);
        $b = new TableDefinition(['code'], ['code' => 'TEXT'], [], [], []);
        $registry->register('contacts', $a);
        $snapshot = $registry->snapshot();
        $registry->useNamespace('b');
        $registry->register('contacts', $b);
        $registry->useNamespace(null);
        $registry->unregister('contacts');
        $registry->useNamespace('b');

        $registry->restore($snapshot);

        self::assertSame('b', $registry->namespace());
        self::assertFalse($registry->has('contacts'));
        $registry->useNamespace(null);
        self::assertSame($a, $registry->get('contacts'));
        $registry->clear();
        self::assertSame([], $registry->getAllIn('b'));
    }

    public function testNamespaceAnswersTheNamespaceTheRegistryReadsAndWrites(): void
    {
        $registry = new TableDefinitionRegistry();
        self::assertNull($registry->namespace());
        $registry->useNamespace('b');
        self::assertSame('b', $registry->namespace());
    }

    public function testGetAllInAnswersTheTablesOfAnyNamespace(): void
    {
        $registry = new TableDefinitionRegistry();
        $definition = new TableDefinition(['id'], ['id' => 'INT'], [], [], []);
        $registry->register('contacts', $definition);
        $registry->useNamespace('b');

        self::assertSame(['contacts' => $definition], $registry->getAllIn(null));
        self::assertSame([], $registry->getAllIn('b'));
    }

    public function testUseNamespaceKeepsWhichTablesOfEachNamespaceAreTemporary(): void
    {
        $registry = new TableDefinitionRegistry();
        $registry->register('t', new TableDefinition(['id'], ['id' => 'INT'], [], [], []), true);
        $registry->useNamespace('b');
        $registry->register('t', new TableDefinition(['id'], ['id' => 'INT'], [], [], []));
        $inB = $registry->isTemporary('t');

        $registry->useNamespace(null);

        self::assertFalse($inB);
        self::assertTrue($registry->isTemporary('t'));
    }

    public function testIsTemporaryAnswersWhetherTheTableWasRegisteredAsTemporary(): void
    {
        $registry = new TableDefinitionRegistry();
        $definition = new TableDefinition(['id'], ['id' => 'INT'], [], [], []);
        $registry->register('scratch', $definition, true);
        $registry->register('users', $definition);

        self::assertSame(
            [true, false, false],
            [$registry->isTemporary('scratch'), $registry->isTemporary('users'), $registry->isTemporary('nosuch')],
        );
    }

    public function testRegisterReplacesWhetherTheTableIsTemporary(): void
    {
        $registry = new TableDefinitionRegistry();
        $definition = new TableDefinition(['id'], ['id' => 'INT'], [], [], []);
        $registry->register('scratch', $definition, true);

        $registry->register('scratch', $definition);

        self::assertFalse($registry->isTemporary('scratch'));
    }

    public function testMarkRemovedForgetsThatTheTableWasTemporary(): void
    {
        $registry = new TableDefinitionRegistry();
        $registry->register('scratch', new TableDefinition(['id'], ['id' => 'INT'], [], [], []), true);

        $registry->markRemoved('scratch');

        self::assertFalse($registry->isTemporary('scratch'));
    }

    public function testUnregisterForgetsThatTheTableWasTemporary(): void
    {
        $registry = new TableDefinitionRegistry();
        $registry->register('scratch', new TableDefinition(['id'], ['id' => 'INT'], [], [], []), true);

        $registry->unregister('scratch');

        self::assertFalse($registry->isTemporary('scratch'));
    }

    public function testClearForgetsWhichTablesWereTemporary(): void
    {
        $registry = new TableDefinitionRegistry();
        $definition = new TableDefinition(['id'], ['id' => 'INT'], [], [], []);
        $registry->register('scratch', $definition, true);
        $registry->clear();

        $registry->register('scratch', $definition);

        self::assertFalse($registry->isTemporary('scratch'));
    }

    public function testRestorePutsBackWhichTablesWereTemporary(): void
    {
        $registry = new TableDefinitionRegistry();
        $definition = new TableDefinition(['id'], ['id' => 'INT'], [], [], []);
        $registry->register('scratch', $definition, true);
        $registry->register('users', $definition);
        $snapshot = $registry->snapshot();
        $registry->markRemoved('scratch');
        $registry->register('scratch', $definition);
        $registry->register('users', $definition, true);

        $registry->restore($snapshot);

        self::assertSame([true, false], [$registry->isTemporary('scratch'), $registry->isTemporary('users')]);
    }

    public function testSnapshotIsNotChangedByLaterTemporaryTables(): void
    {
        $registry = new TableDefinitionRegistry();
        $definition = new TableDefinition(['id'], ['id' => 'INT'], [], [], []);
        $snapshot = $registry->snapshot();

        $registry->register('scratch', $definition, true);

        self::assertFalse($snapshot->isTemporary('scratch'));
    }

    public function testATemporaryTableHidesTheTableOfItsNameUntilItIsDropped(): void
    {
        $registry = new TableDefinitionRegistry();
        $users = new TableDefinition(['id', 'name'], ['id' => 'INT', 'name' => 'TEXT'], [], [], []);
        $temporary = new TableDefinition(['id'], ['id' => 'INT'], [], [], []);
        $registry->register('users', $users);
        $registry->register('users', $temporary, true);
        $whileHidden = [$registry->get('users'), $registry->isTemporary('users'), $registry->hasBaseTable('users')];

        $registry->markRemoved('users');

        self::assertSame([$temporary, true, true], $whileHidden);
        self::assertSame([$users, false, false], [$registry->get('users'), $registry->isTemporary('users'), $registry->isRemoved('users')]);
    }

    public function testDroppingATemporaryTableThatHidNothingLeavesNothing(): void
    {
        $registry = new TableDefinitionRegistry();
        $registry->register('scratch', new TableDefinition(['id'], ['id' => 'INT'], [], [], []), true);

        $registry->markRemoved('scratch');

        self::assertSame([false, false, []], [$registry->has('scratch'), $registry->isRemoved('scratch'), $registry->getAllRemoved()]);
    }

    public function testDroppingATemporaryTableOfADroppedTableLeavesItDropped(): void
    {
        $registry = new TableDefinitionRegistry();
        $users = new TableDefinition(['id'], ['id' => 'INT'], [], [], []);
        $registry->register('users', $users);
        $registry->markRemoved('users');
        $registry->register('users', new TableDefinition(['v'], ['v' => 'INT'], [], [], []), true);
        $whileHidden = [$registry->isRemoved('users'), $registry->hasBaseTable('users')];

        $registry->markRemoved('users');

        self::assertSame([false, false], $whileHidden);
        self::assertSame([false, true, ['users' => $users]], [$registry->has('users'), $registry->isRemoved('users'), $registry->getAllRemoved()]);
    }

    public function testReplacingATemporaryTableWithAnotherKeepsWhatItHid(): void
    {
        $registry = new TableDefinitionRegistry();
        $users = new TableDefinition(['id'], ['id' => 'INT'], [], [], []);
        $registry->register('users', $users);
        $registry->register('users', new TableDefinition(['a'], ['a' => 'INT'], [], [], []), true);
        $registry->register('users', new TableDefinition(['b'], ['b' => 'INT'], [], [], []), true);

        $registry->markRemoved('users');

        self::assertSame($users, $registry->get('users'));
    }

    public function testRegisterHiddenRegistersATableUnderTheTemporaryTableOfItsName(): void
    {
        $registry = new TableDefinitionRegistry();
        $temporary = new TableDefinition(['id'], ['id' => 'INT'], [], [], []);
        $hidden = new TableDefinition(['id', 'v'], ['id' => 'INT', 'v' => 'INT'], [], [], []);
        $registry->register('t', $temporary, true);
        $before = $registry->hasBaseTable('t');

        $registry->registerHidden('t', $hidden);
        $whileHidden = [$registry->get('t'), $registry->hasBaseTable('t')];
        $registry->markRemoved('t');

        self::assertSame([false, $temporary, true], [$before, ...$whileHidden]);
        self::assertSame([$hidden, false], [$registry->get('t'), $registry->isTemporary('t')]);
    }

    public function testHasBaseTableAnswersForATableThatIsNotTemporary(): void
    {
        $registry = new TableDefinitionRegistry();
        $registry->register('users', new TableDefinition(['id'], ['id' => 'INT'], [], [], []));
        $registry->register('scratch', new TableDefinition(['id'], ['id' => 'INT'], [], [], []), true);

        self::assertSame(
            [true, false, false],
            [$registry->hasBaseTable('users'), $registry->hasBaseTable('scratch'), $registry->hasBaseTable('nosuch')],
        );
    }

    public function testRestorePutsBackWhatATemporaryTableHid(): void
    {
        $registry = new TableDefinitionRegistry();
        $users = new TableDefinition(['id'], ['id' => 'INT'], [], [], []);
        $registry->register('users', $users);
        $registry->register('users', new TableDefinition(['v'], ['v' => 'INT'], [], [], []), true);
        $snapshot = $registry->snapshot();
        $registry->markRemoved('users');
        $registry->markRemoved('users');

        $registry->restore($snapshot);
        $registry->markRemoved('users');

        self::assertSame($users, $registry->get('users'));
    }

    public function testUseNamespaceKeepsWhatTheTemporaryTablesOfEachNamespaceHide(): void
    {
        $registry = new TableDefinitionRegistry();
        $users = new TableDefinition(['id'], ['id' => 'INT'], [], [], []);
        $registry->register('users', $users);
        $registry->register('users', new TableDefinition(['v'], ['v' => 'INT'], [], [], []), true);
        $registry->useNamespace('b');
        $registry->register('users', new TableDefinition(['w'], ['w' => 'INT'], [], [], []), true);
        $registry->markRemoved('users');
        $inB = $registry->has('users');

        $registry->useNamespace(null);
        $registry->markRemoved('users');

        self::assertSame([false, $users], [$inB, $registry->get('users')]);
    }

    public function testUnregisterForgetsWhatATemporaryTableHid(): void
    {
        $registry = new TableDefinitionRegistry();
        $registry->register('users', new TableDefinition(['id'], ['id' => 'INT'], [], [], []));
        $registry->register('users', new TableDefinition(['v'], ['v' => 'INT'], [], [], []), true);

        $registry->unregister('users');

        self::assertSame([false, false, false], [$registry->has('users'), $registry->isTemporary('users'), $registry->hasBaseTable('users')]);
    }

    public function testSwapHiddenExchangesEveryTemporaryTableWithWhatItHidesAndBack(): void
    {
        $registry = new TableDefinitionRegistry();
        $users = new TableDefinition(['id'], ['id' => 'INT'], [], [], []);
        $dropped = new TableDefinition(['d'], ['d' => 'INT'], [], [], []);
        $temporary = new TableDefinition(['v'], ['v' => 'INT'], [], [], []);
        $registry->register('users', $users);
        $registry->register('users', $temporary, true);
        $registry->register('dropped', $dropped);
        $registry->markRemoved('dropped');
        $registry->register('dropped', $temporary, true);
        $registry->register('scratch', $temporary, true);

        $registry->swapHidden();
        $swapped = [$registry->get('users'), $registry->has('scratch'), $registry->isRemoved('dropped'), $registry->isTemporary('users')];
        $registry->swapHidden();

        self::assertSame([$users, false, true, true], $swapped);
        self::assertSame([$temporary, $temporary, false], [$registry->get('users'), $registry->get('scratch'), $registry->isRemoved('dropped')]);
    }
}
