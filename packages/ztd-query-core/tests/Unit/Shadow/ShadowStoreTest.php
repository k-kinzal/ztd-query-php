<?php

declare(strict_types=1);

namespace Tests\Unit\Shadow;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use stdClass;
use ZtdQuery\Exception\MissingPrimaryKeyException;
use ZtdQuery\Shadow\ShadowStore;
use ZtdQuery\Shadow\ShadowTableState;

#[CoversClass(ShadowStore::class)]
#[UsesClass(MissingPrimaryKeyException::class)]
#[UsesClass(ShadowTableState::class)]
#[UsesClass(\ZtdQuery\Shadow\Row\RowMatch::class)]
#[UsesClass(\ZtdQuery\Schema\RowSet::class)]
class ShadowStoreTest extends TestCase
{
    public function testRestoreSnapshotRestoreSnapshotRestoreIncludesRowsAndInitializedPresence(): void
    {
        $store = new ShadowStore();
        $store->set('users', [['id' => 1]]);
        $snapshot = $store->snapshot();

        $store->insert('users', [['id' => 2]]);
        $store->set('temporary_table', []);
        $store->restore($snapshot);

        self::assertSame([['id' => 1]], $store->get('users'));
        self::assertFalse($store->has('temporary_table'));
    }

    public function testInsertAppendsRows(): void
    {
        $store = new ShadowStore();
        $store->insert('users', [['id' => 1, 'name' => 'Alice']]);
        $store->insert('users', [['id' => 2, 'name' => 'Bob']]);

        self::assertSame(
            [['id' => 1, 'name' => 'Alice'], ['id' => 2, 'name' => 'Bob']],
            $store->get('users')
        );
    }

    public function testGetReturnsEmptyArrayForMissingTable(): void
    {
        $store = new ShadowStore();

        self::assertSame([], $store->get('missing'));
    }

    public function testHasDistinguishesMissingFromIntentionallyEmptyTable(): void
    {
        $store = new ShadowStore();

        self::assertFalse($store->has('events'));

        $store->ensure('events');

        self::assertTrue($store->has('events'));
        self::assertSame([], $store->get('events'));
    }

    public function testStateDistinguishesMutationMaterializationFromInitialization(): void
    {
        $store = new ShadowStore();

        self::assertSame(ShadowTableState::Missing, $store->state('events'));

        $store->insert('events', [['id' => 1]]);
        self::assertSame(ShadowTableState::Materialized, $store->state('events'));

        $store->ensure('events');
        self::assertSame(ShadowTableState::Initialized, $store->state('events'));
    }

    public function testRemoveClearsRowsAndInitialization(): void
    {
        $store = new ShadowStore();
        $store->set('events', [['id' => 1]]);

        $store->remove('events');

        self::assertSame(ShadowTableState::Missing, $store->state('events'));
        self::assertSame([], $store->get('events'));
    }

    public function testGetAllReturnsCurrentTables(): void
    {
        $store = new ShadowStore();
        $store->set('users', [['id' => 1]]);
        $store->set('orders', [['id' => 10]]);

        self::assertSame(
            [
                'users' => [['id' => 1]],
                'orders' => [['id' => 10]],
            ],
            $store->getAll()
        );
    }

    public function testDeleteUsesPrimaryKeysWhenProvided(): void
    {
        $store = new ShadowStore();
        $store->set('users', [
            ['id' => 1, 'name' => 'Alice'],
            ['id' => 2, 'name' => 'Bob'],
        ]);

        $store->delete('users', [['id' => 1, 'name' => 'Alice']], ['id']);

        self::assertSame([['id' => 2, 'name' => 'Bob']], $store->get('users'));
    }

    public function testDeleteFallsBackToRowMatchWithoutPrimaryKeys(): void
    {
        $store = new ShadowStore();
        $store->set('logs', [
            ['id' => 1, 'payload' => 'A'],
            ['id' => 2, 'payload' => 'B'],
        ]);

        $store->delete('logs', [['id' => 2, 'payload' => 'B']]);

        self::assertSame([['id' => 1, 'payload' => 'A']], $store->get('logs'));
    }

    public function testDeleteRemovesOneRowForEachRowDeleted(): void
    {
        $store = new ShadowStore();
        $store->set('logs', [['k' => null, 'v' => 'a'], ['k' => null, 'v' => 'a'], ['k' => null, 'v' => 'b']]);

        $store->delete('logs', [['k' => null, 'v' => 'a']], ['k', 'v']);

        self::assertSame([['k' => null, 'v' => 'a'], ['k' => null, 'v' => 'b']], $store->get('logs'));
    }

    public function testDeleteFromATableWithoutAKeyRemovesOneIdenticalRowForEachRowDeleted(): void
    {
        $store = new ShadowStore();
        $store->set('logs', [['v' => 'a'], ['v' => 'a'], ['v' => 'b']]);

        $store->delete('logs', [['v' => 'a']], []);

        self::assertSame([['v' => 'a'], ['v' => 'b']], $store->get('logs'));
    }

    public function testUpdateReplacesMatchingRow(): void
    {
        $store = new ShadowStore();
        $store->set('users', [
            ['id' => 1, 'name' => 'Alice'],
            ['id' => 2, 'name' => 'Bob'],
        ]);

        $store->update('users', [['id' => 2, 'name' => 'Bobby']], ['id']);

        self::assertSame([
            ['id' => 1, 'name' => 'Alice'],
            ['id' => 2, 'name' => 'Bobby'],
        ], $store->get('users'));
    }

    public function testUpdateWithoutPrimaryKeysThrows(): void
    {
        $store = new ShadowStore();
        $store->set('users', [['id' => 1, 'name' => 'Alice']]);

        $this->expectException(MissingPrimaryKeyException::class);
        $store->update('users', [['id' => 1, 'name' => 'Updated']], []);
    }

    public function testEnsureCreatesEmptyTable(): void
    {
        $store = new ShadowStore();
        $store->ensure('events');

        self::assertSame([], $store->get('events'));
    }

    public function testClearRemovesAllData(): void
    {
        $store = new ShadowStore();
        $store->set('users', [['id' => 1]]);
        $store->set('orders', [['id' => 10]]);

        $store->clear();

        self::assertSame([], $store->getAll());
    }

    public function testDeleteNoOpWhenTableMissing(): void
    {
        $store = new ShadowStore();
        $store->delete('missing', [['id' => 1]], ['id']);

        self::assertSame([], $store->get('missing'));
    }

    public function testUpdateNoOpWhenNoMatch(): void
    {
        $store = new ShadowStore();
        $store->set('users', [['id' => 1, 'name' => 'Alice']]);

        $store->update('users', [['id' => 2, 'name' => 'Bob']], ['id']);

        self::assertSame([['id' => 1, 'name' => 'Alice']], $store->get('users'));
    }

    public function testSetPreservesTheCallersSparseRowKeys(): void
    {
        $store = new ShadowStore();

        $store->set('order', [4 => ['id' => 1], 9 => ['id' => 2]]);

        self::assertSame([4 => ['id' => 1], 9 => ['id' => 2]], $store->get('order'));
    }

    public function testSnapshotIsARecordOfTheRowsRatherThanAViewOfThem(): void
    {
        $store = new ShadowStore();
        $store->set('order', [['id' => 1]]);

        $snapshot = $store->snapshot();
        $store->set('order', []);

        self::assertSame([['id' => 1]], $snapshot->get('order'));
    }

    public function testUpdateIdentifiedWritesTheRowTheOldKeyPointsAt(): void
    {
        $store = new ShadowStore();
        $store->set('order', [['id' => 1, 'total' => 100]]);

        $store->updateIdentified(
            'order',
            [['identity' => ['id' => 1], 'row' => ['id' => 2, 'total' => 200]]],
            ['id'],
        );

        self::assertSame([['id' => 2, 'total' => 200]], $store->get('order'));
    }
    public function testUpdateIdentifiedUpdatesRowsTheKeyCannotTellApartOnceEach(): void
    {
        $store = new ShadowStore();
        $store->set('logs', [['k' => null, 'v' => 'a'], ['k' => null, 'v' => 'a'], ['k' => null, 'v' => 'b']]);

        $store->updateIdentified(
            'logs',
            [
                ['identity' => ['k' => null, 'v' => 'a'], 'row' => ['k' => null, 'v' => 'b']],
                ['identity' => ['k' => null, 'v' => 'a'], 'row' => ['k' => null, 'v' => 'b']],
            ],
            ['k', 'v'],
        );

        self::assertSame([['k' => null, 'v' => 'b'], ['k' => null, 'v' => 'b'], ['k' => null, 'v' => 'b']], $store->get('logs'));
    }

    public function testUpdateIdentifiedFindsEachRowByTheKeyItHadBeforeTheStatement(): void
    {
        $store = new ShadowStore();
        $store->set('order', [['id' => 1, 'total' => 100], ['id' => 2, 'total' => 200]]);

        $store->updateIdentified(
            'order',
            [
                ['identity' => ['id' => 1], 'row' => ['id' => 2, 'total' => 100]],
                ['identity' => ['id' => 2], 'row' => ['id' => 1, 'total' => 200]],
            ],
            ['id'],
        );

        self::assertSame([['id' => 2, 'total' => 100], ['id' => 1, 'total' => 200]], $store->get('order'));
    }

    public function testSnapshotPreservesOpaqueValuesAndSparseKeysThroughUpdates(): void
    {
        $payload = new stdClass();
        $rows = [7 => ['id' => 1, 'payload' => ['object' => $payload]]];
        $store = new ShadowStore();
        $store->set('users', $rows);
        $snapshot = $store->snapshot();

        $store->update('users', [['id' => 1, 'payload' => null]], ['id']);

        self::assertSame([7 => ['id' => 1, 'payload' => null]], $store->get('users'));
        $store->restore($snapshot);
        self::assertSame($rows, $store->get('users'));
    }

    public function testUpdateIdentifiedFindsEachRowByTheKeyItHadBeforeAnyUpdate(): void
    {
        $store = new ShadowStore();
        $store->set('t', [['id' => 1, 'name' => 'a'], ['id' => 2, 'name' => 'b'], ['id' => 3, 'name' => 'c']]);

        $store->updateIdentified('t', [
            ['row' => ['id' => 2, 'name' => 'a'], 'identity' => ['id' => 1]],
            ['row' => ['id' => 3, 'name' => 'b'], 'identity' => ['id' => 2]],
            ['row' => ['id' => 4, 'name' => 'c'], 'identity' => ['id' => 3]],
        ], ['id']);

        self::assertSame([['id' => 2, 'name' => 'a'], ['id' => 3, 'name' => 'b'], ['id' => 4, 'name' => 'c']], $store->get('t'));
    }

    public function testUseNamespaceKeepsTheTablesOfEachNamespaceApart(): void
    {
        $store = new ShadowStore();
        $store->set('contacts', [['id' => 1, 'name' => 'tenant-a']]);

        $store->useNamespace('b');
        self::assertSame('b', $store->namespace());
        self::assertFalse($store->has('contacts'));
        $store->set('contacts', [['id' => 2, 'name' => 'tenant-b']]);
        self::assertSame(['contacts' => [['id' => 1, 'name' => 'tenant-a']]], $store->getAllIn(null));
        self::assertSame([], $store->getAllIn('c'));
        $store->useNamespace('b');

        $store->useNamespace(null);
        self::assertNull($store->namespace());
        self::assertSame([['id' => 1, 'name' => 'tenant-a']], $store->get('contacts'));
        self::assertSame(['contacts' => [['id' => 2, 'name' => 'tenant-b']]], $store->getAllIn('b'));
        self::assertSame(['contacts' => [['id' => 1, 'name' => 'tenant-a']]], $store->getAllIn(null));
    }

    public function testRestoreRestoresEveryNamespaceAndKeepsTheCurrentOne(): void
    {
        $store = new ShadowStore();
        $store->set('contacts', [['id' => 1]]);
        $snapshot = $store->snapshot();
        $store->useNamespace('b');
        $store->set('contacts', [['id' => 2]]);
        $store->useNamespace(null);
        $store->set('contacts', [['id' => 3]]);
        $store->useNamespace('b');

        $store->restore($snapshot);

        self::assertSame('b', $store->namespace());
        self::assertFalse($store->has('contacts'));
        $store->useNamespace(null);
        self::assertSame([['id' => 1]], $store->get('contacts'));
        $store->clear();
        self::assertSame([], $store->getAllIn('b'));
    }

    public function testNamespaceAnswersTheNamespaceTheStoreReadsAndWrites(): void
    {
        $store = new ShadowStore();
        self::assertNull($store->namespace());
        $store->useNamespace('b');
        self::assertSame('b', $store->namespace());
    }

    public function testGetAllInAnswersTheTablesOfAnyNamespace(): void
    {
        $store = new ShadowStore();
        $store->set('contacts', [['id' => 1]]);
        $store->useNamespace('b');

        self::assertSame(['contacts' => [['id' => 1]]], $store->getAllIn(null));
        self::assertSame([], $store->getAllIn('b'));
    }

    public function testHideSetsTheRowsOfATableAsideUntilRevealPutsThemBack(): void
    {
        $store = new ShadowStore();
        $store->set('users', [['id' => 1]]);

        $store->hide('users');
        $whileHidden = [$store->get('users'), $store->state('users'), $store->hidden('users')];
        $store->insert('users', [['id' => 9]]);
        $store->reveal('users');

        self::assertSame([[], ShadowTableState::Missing, [['id' => 1]]], $whileHidden);
        self::assertSame([[['id' => 1]], ShadowTableState::Initialized, null], [$store->get('users'), $store->state('users'), $store->hidden('users')]);
    }

    public function testRevealOfANameThatHidNothingLeavesNoRows(): void
    {
        $store = new ShadowStore();
        $store->hide('scratch');
        $store->ensure('scratch');
        $store->insert('scratch', [['id' => 1]]);

        $store->reveal('scratch');

        self::assertSame([false, ShadowTableState::Missing], [$store->has('scratch'), $store->state('scratch')]);
    }

    public function testHideOfANameThatAlreadyHidesRowsKeepsThem(): void
    {
        $store = new ShadowStore();
        $store->set('users', [['id' => 1]]);
        $store->hide('users');
        $store->set('users', [['id' => 9]]);

        $store->hide('users');
        $whileHidden = $store->get('users');
        $store->reveal('users');

        self::assertSame([[], [['id' => 1]]], [$whileHidden, $store->get('users')]);
    }

    public function testHiddenAnswersTheRowsATemporaryTableHides(): void
    {
        $store = new ShadowStore();
        $store->set('users', [['id' => 1]]);
        $before = $store->hidden('users');

        $store->hide('users');

        self::assertSame([null, [['id' => 1]], null], [$before, $store->hidden('users'), $store->hidden('nosuch')]);
    }

    public function testHideKeepsRowsThatWereNotInitialized(): void
    {
        $store = new ShadowStore();
        $store->insert('users', [['id' => 1]]);
        $store->hide('users');

        $store->reveal('users');

        self::assertSame([[['id' => 1]], ShadowTableState::Materialized], [$store->get('users'), $store->state('users')]);
    }

    public function testSetHiddenReplacesTheRowsATemporaryTableHides(): void
    {
        $store = new ShadowStore();
        $store->hide('t');
        $store->set('t', [['id' => 9]]);

        $store->setHidden('t', [['id' => 1, 'v' => 2]]);
        $whileHidden = $store->get('t');
        $store->reveal('t');

        self::assertSame([[['id' => 9]], [['id' => 1, 'v' => 2]]], [$whileHidden, $store->get('t')]);
        self::assertSame(ShadowTableState::Initialized, $store->state('t'));
    }

    public function testRestorePutsBackTheRowsATemporaryTableHid(): void
    {
        $store = new ShadowStore();
        $store->set('users', [['id' => 1]]);
        $store->hide('users');
        $snapshot = $store->snapshot();
        $store->reveal('users');
        $store->set('users', [['id' => 2]]);

        $store->restore($snapshot);
        $store->reveal('users');

        self::assertSame([['id' => 1]], $store->get('users'));
    }

    public function testUseNamespaceKeepsTheRowsTheTemporaryTablesOfEachNamespaceHide(): void
    {
        $store = new ShadowStore();
        $store->set('users', [['id' => 1]]);
        $store->hide('users');
        $store->useNamespace('b');
        $inB = $store->hidden('users');

        $store->useNamespace(null);
        $store->reveal('users');

        self::assertSame([null, [['id' => 1]]], [$inB, $store->get('users')]);
    }

    public function testClearForgetsTheRowsTemporaryTablesHide(): void
    {
        $store = new ShadowStore();
        $store->set('users', [['id' => 1]]);
        $store->hide('users');

        $store->clear();

        self::assertNull($store->hidden('users'));
    }

    public function testSwapHiddenExchangesTheRowsOfEveryTemporaryTableWithTheRowsItHidesAndBack(): void
    {
        $store = new ShadowStore();
        $store->set('users', [['id' => 1]]);
        $store->hide('users');
        $store->set('users', [['v' => 9]]);
        $store->hide('scratch');
        $store->set('scratch', [['v' => 8]]);

        $store->swapHidden();
        $swapped = [$store->get('users'), $store->has('scratch')];
        $store->insert('users', [['id' => 2]]);
        $store->swapHidden();

        self::assertSame([[['id' => 1]], false], $swapped);
        self::assertSame([[['v' => 9]], [['v' => 8]], [['id' => 1], ['id' => 2]]], [$store->get('users'), $store->get('scratch'), $store->hidden('users')]);
    }
}
