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
}
