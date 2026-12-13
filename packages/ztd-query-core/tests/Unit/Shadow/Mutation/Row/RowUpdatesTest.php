<?php

declare(strict_types=1);

namespace Tests\Unit\Shadow\Mutation\Row;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Tests\Fake\FakeRowChecks;
use ZtdQuery\Exception\DuplicateKeyException;
use ZtdQuery\Exception\MissingPrimaryKeyException;
use ZtdQuery\Exception\NotNullViolationException;
use ZtdQuery\Exception\UnsupportedSqlException;
use ZtdQuery\Schema\Key\CandidateKeyConflict;
use ZtdQuery\Schema\Key\CandidateKeyMatch;
use ZtdQuery\Schema\Key\CandidateKeySet;
use ZtdQuery\Schema\RowSet;
use ZtdQuery\Schema\TableDefinition;
use ZtdQuery\Shadow\Mutation\Row\RowUpdates;
use ZtdQuery\Shadow\Mutation\Row\UpdateConflictAction;
use ZtdQuery\Shadow\Mutation\RowConstraints;
use ZtdQuery\Shadow\Row\RowMatch;
use ZtdQuery\Shadow\ShadowStore;

#[CoversClass(RowUpdates::class)]
#[UsesClass(UpdateConflictAction::class)]
#[UsesClass(DuplicateKeyException::class)]
#[UsesClass(MissingPrimaryKeyException::class)]
#[UsesClass(NotNullViolationException::class)]
#[UsesClass(UnsupportedSqlException::class)]
#[UsesClass(CandidateKeyConflict::class)]
#[UsesClass(CandidateKeyMatch::class)]
#[UsesClass(CandidateKeySet::class)]
#[UsesClass(RowSet::class)]
#[UsesClass(TableDefinition::class)]
#[UsesClass(RowConstraints::class)]
#[UsesClass(RowMatch::class)]
#[UsesClass(ShadowStore::class)]
#[UsesClass(\ZtdQuery\Exception\Constraint\CheckViolationException::class)]
final class RowUpdatesTest extends TestCase
{
    public function testApplyRefusesARowMovedOntoAKeyARowLaterInTheStatementStillHolds(): void
    {
        $store = new ShadowStore();
        $store->set('t', [['id' => 1, 'name' => 'a'], ['id' => 2, 'name' => 'b']]);
        $updates = new RowUpdates('t', ['id'], new TableDefinition(['id', 'name'], [], ['id'], ['id'], []), 'UPDATE t SET id = id + 1');

        try {
            $updates->apply($store, [
                ['row' => ['id' => 2, 'name' => 'a'], 'identity' => ['id' => 1]],
                ['row' => ['id' => 3, 'name' => 'b'], 'identity' => ['id' => 2]],
            ]);
            self::fail('The first row takes the key the second row still holds.');
        } catch (DuplicateKeyException $refusal) {
            self::assertSame('PRIMARY', $refusal->getKeyName());
            self::assertSame(['id' => 2], $refusal->getKeyValues());
        }
        self::assertSame([['id' => 1, 'name' => 'a'], ['id' => 2, 'name' => 'b']], $store->get('t'));
    }

    public function testApplyAcceptsARowMovedOntoAKeyARowEarlierInTheStatementLeft(): void
    {
        $store = new ShadowStore();
        $store->set('t', [['id' => 1, 'name' => 'a'], ['id' => 2, 'name' => 'b']]);
        $updates = new RowUpdates('t', ['id'], new TableDefinition(['id', 'name'], [], ['id'], ['id'], []), 'UPDATE t SET id = id - 1');

        $written = $updates->apply($store, [
            ['row' => ['id' => 0, 'name' => 'a'], 'identity' => ['id' => 1]],
            ['row' => ['id' => 1, 'name' => 'b'], 'identity' => ['id' => 2]],
        ]);

        self::assertSame([0, 1], $written);
        self::assertSame([['id' => 0, 'name' => 'a'], ['id' => 1, 'name' => 'b']], $store->get('t'));
    }

    public function testApplyRefusesARowThatRepeatsAUniqueKey(): void
    {
        $store = new ShadowStore();
        $store->set('t', [['id' => 1, 'email' => 'a'], ['id' => 2, 'email' => 'b']]);
        $updates = new RowUpdates('t', ['id'], new TableDefinition(['id', 'email'], [], ['id'], ['id'], ['email_UNIQUE' => ['email']]), 'UPDATE t');

        $this->expectException(DuplicateKeyException::class);
        $this->expectExceptionMessage("Duplicate entry ''a'' for key 'email_UNIQUE' in table 't'.");

        $updates->apply($store, [['row' => ['id' => 2, 'email' => 'a'], 'identity' => ['id' => 2]]]);
    }

    public function testApplyRefusesARowThatLeavesNullInAColumnThatTakesNone(): void
    {
        $store = new ShadowStore();
        $store->set('t', [['id' => 1, 'name' => 'a']]);
        $updates = new RowUpdates('t', ['id'], new TableDefinition(['id', 'name'], [], ['id'], ['id', 'name'], []), 'UPDATE t SET name = NULL');

        $this->expectException(NotNullViolationException::class);
        $this->expectExceptionMessage("Column 'name' in table 't' cannot be NULL.");

        $updates->apply($store, [['row' => ['id' => 1, 'name' => null], 'identity' => ['id' => 1]]]);
    }

    public function testApplyWithIgnoreLeavesEveryRowTheTableWouldRefuseAsItWas(): void
    {
        $store = new ShadowStore();
        $store->set('t', [['id' => 1, 'name' => 'a'], ['id' => 2, 'name' => 'b'], ['id' => 3, 'name' => 'c']]);
        $updates = new RowUpdates('t', ['id'], new TableDefinition(['id', 'name'], [], ['id'], ['id', 'name'], []), 'UPDATE OR IGNORE t', UpdateConflictAction::Ignore);

        $written = $updates->apply($store, [
            ['row' => ['id' => 2, 'name' => 'a'], 'identity' => ['id' => 1]],
            ['row' => ['id' => 2, 'name' => null], 'identity' => ['id' => 2]],
            ['row' => ['id' => 4, 'name' => 'c'], 'identity' => ['id' => 3]],
        ]);

        self::assertSame([2], $written);
        self::assertSame([['id' => 1, 'name' => 'a'], ['id' => 2, 'name' => 'b'], ['id' => 4, 'name' => 'c']], $store->get('t'));
    }

    public function testApplyWithIgnoreDuplicatesLeavesOnlyARowThatRepeatsAKeyAsItWas(): void
    {
        $store = new ShadowStore();
        $store->set('t', [['id' => 1, 'name' => 'a'], ['id' => 2, 'name' => 'b']]);
        $updates = new RowUpdates('t', ['id'], new TableDefinition(['id', 'name'], [], ['id'], ['id', 'name'], []), 'UPDATE IGNORE t', UpdateConflictAction::IgnoreDuplicates);

        $written = $updates->apply($store, [
            ['row' => ['id' => 2, 'name' => 'a'], 'identity' => ['id' => 1]],
            ['row' => ['id' => 2, 'name' => null], 'identity' => ['id' => 2]],
        ]);

        self::assertSame([1], $written);
        self::assertSame([['id' => 1, 'name' => 'a'], ['id' => 2, 'name' => null]], $store->get('t'));
    }

    public function testApplyWithReplaceDeletesTheRowsARowCollidesWith(): void
    {
        $store = new ShadowStore();
        $store->set('t', [['id' => 1, 'email' => 'a'], ['id' => 2, 'email' => 'b'], ['id' => 3, 'email' => 'c']]);
        $updates = new RowUpdates('t', ['id'], new TableDefinition(['id', 'email'], [], ['id'], ['id'], ['email_UNIQUE' => ['email']]), 'UPDATE OR REPLACE t', UpdateConflictAction::Replace);

        $written = $updates->apply($store, [
            ['row' => ['id' => 3, 'email' => 'a'], 'identity' => ['id' => 2]],
            ['row' => ['id' => 9, 'email' => 'c'], 'identity' => ['id' => 3]],
        ]);

        self::assertSame([0], $written);
        self::assertSame([['id' => 3, 'email' => 'a']], $store->get('t'));
    }

    public function testApplyWithReplaceRefusesANullInAColumnWithoutADefault(): void
    {
        $store = new ShadowStore();
        $store->set('t', [['id' => 1, 'name' => 'a']]);
        $updates = new RowUpdates('t', ['id'], new TableDefinition(['id', 'name'], [], ['id'], ['id', 'name'], []), 'UPDATE OR REPLACE t', UpdateConflictAction::Replace);

        $this->expectException(NotNullViolationException::class);

        $updates->apply($store, [['row' => ['id' => 1, 'name' => null], 'identity' => ['id' => 1]]]);
    }

    public function testApplyWithReplaceRefusesToWorkOutTheDefaultOfAColumnThatTakesNoNull(): void
    {
        $store = new ShadowStore();
        $store->set('t', [['id' => 1, 'name' => 'a']]);
        $definition = new TableDefinition(['id', 'name'], [], ['id'], ['id', 'name'], [], columnDefaults: ['name' => "'x'"]);
        $updates = new RowUpdates('t', ['id'], $definition, 'UPDATE OR REPLACE t', UpdateConflictAction::Replace);

        $this->expectException(UnsupportedSqlException::class);

        $updates->apply($store, [['row' => ['id' => 1, 'name' => null], 'identity' => ['id' => 1]]]);
    }

    public function testApplyWritesEachRowOnceAndSkipsAKeyNoRowHolds(): void
    {
        $store = new ShadowStore();
        $store->set('t', [['id' => 1, 'name' => 'a']]);
        $updates = new RowUpdates('t', ['id'], new TableDefinition(['id', 'name'], [], ['id'], ['id'], []), 'UPDATE t');

        $written = $updates->apply($store, [
            ['row' => ['id' => 1, 'name' => 'b'], 'identity' => ['id' => 1]],
            ['row' => ['id' => 1, 'name' => 'c'], 'identity' => ['id' => 1]],
            ['row' => ['id' => 5, 'name' => 'd'], 'identity' => ['id' => 5]],
        ]);

        self::assertSame([0], $written);
        self::assertSame([['id' => 1, 'name' => 'b']], $store->get('t'));
    }

    public function testApplyWithoutADefinitionWritesEveryRowUnchecked(): void
    {
        $store = new ShadowStore();
        $store->set('t', [['id' => 1, 'name' => 'a'], ['id' => 2, 'name' => 'b']]);

        $written = (new RowUpdates('t', ['id'], null, 'UPDATE t'))->apply($store, [
            ['row' => ['id' => 2, 'name' => null], 'identity' => ['id' => 1]],
        ]);

        self::assertSame([0], $written);
        self::assertSame([['id' => 2, 'name' => null], ['id' => 2, 'name' => 'b']], $store->get('t'));
    }

    public function testApplyToATableWithoutAKeyIsRefused(): void
    {
        $store = new ShadowStore();
        $store->set('t', [['name' => 'a']]);

        $this->expectException(MissingPrimaryKeyException::class);

        (new RowUpdates('t', [], new TableDefinition(['name'], [], [], [], []), 'UPDATE t'))->apply($store, [
            ['row' => ['name' => 'b'], 'identity' => []],
        ]);
    }

    public function testAdmitAnswersNothingDisplacedForARowTheTableAccepts(): void
    {
        $updates = new RowUpdates('t', ['id'], new TableDefinition(['id'], [], ['id'], ['id'], []), 'UPDATE t');

        self::assertSame([], $updates->admit(['id' => 3], [['id' => 1], ['id' => 2]]));
        self::assertNull((new RowUpdates('t', ['id'], new TableDefinition(['id'], [], ['id'], ['id'], []), 'UPDATE t', UpdateConflictAction::Ignore))->admit(['id' => 2], [5 => ['id' => 2]]));
    }

    public function testDisplacedAnswersEveryRowARowCollidesWithOnAnyKey(): void
    {
        $updates = new RowUpdates('t', ['id'], new TableDefinition(['id', 'email'], [], ['id'], ['id'], ['email_UNIQUE' => ['email']]), 'UPDATE t', UpdateConflictAction::Replace);

        self::assertSame([4, 7], $updates->displaced(['id' => 1, 'email' => 'b'], [4 => ['id' => 1, 'email' => 'a'], 6 => ['id' => 2, 'email' => 'c'], 7 => ['id' => 3, 'email' => 'b']]));
    }

    public function testKeepsChecksRefusesARowTheChecksRefuse(): void
    {
        $updates = new RowUpdates('t', ['id'], null, 'SQL', checks: new FakeRowChecks([['id' => 1]]));

        $this->expectExceptionMessage('broken c');

        $updates->keepsChecks(['id' => 1]);
    }

    public function testKeepsChecksKeepsARowWhenNothingAsks(): void
    {
        self::assertTrue((new RowUpdates('t', ['id'], null, 'SQL'))->keepsChecks(['id' => 1]));
    }

    public function testKeepsChecksLeavesARowAsItWasWhenTheStatementIgnoresIt(): void
    {
        $checks = new FakeRowChecks([['id' => 1]]);

        self::assertFalse((new RowUpdates('t', ['id'], null, 'SQL', UpdateConflictAction::Ignore, checks: $checks))->keepsChecks(['id' => 1]));
        self::assertFalse((new RowUpdates('t', ['id'], null, 'SQL', UpdateConflictAction::IgnoreDuplicates, checks: $checks))->keepsChecks(['id' => 1]));
        self::assertTrue((new RowUpdates('t', ['id'], null, 'SQL', UpdateConflictAction::Ignore, checks: $checks))->keepsChecks(['id' => 2]));
    }

    public function testKeepsChecksRefusesARowUnderOrReplace(): void
    {
        $updates = new RowUpdates('t', ['id'], null, 'SQL', UpdateConflictAction::Replace, checks: new FakeRowChecks([['id' => 1]]));

        $this->expectExceptionMessage('broken c');

        $updates->keepsChecks(['id' => 1]);
    }

    public function testApplyLeavesTheRowsThatBreakACheckAsTheyWereWhenTheStatementIgnoresThem(): void
    {
        $store = new ShadowStore();
        $store->set('t', [['id' => 1, 'a' => 1], ['id' => 2, 'a' => 5]]);
        $updates = new RowUpdates('t', ['id'], new TableDefinition(['id', 'a'], [], ['id'], [], []), 'SQL', UpdateConflictAction::IgnoreDuplicates, checks: new FakeRowChecks([['id' => 1, 'a' => 0]]));

        $written = $updates->apply($store, [['row' => ['id' => 1, 'a' => 0], 'identity' => ['id' => 1]], ['row' => ['id' => 2, 'a' => 4], 'identity' => ['id' => 2]]]);

        self::assertSame([1], $written);
        self::assertSame([['id' => 1, 'a' => 1], ['id' => 2, 'a' => 4]], $store->get('t'));
    }

    public function testApplyLeavesTheRowsOfAnUndescribedTableThatBreakACheckAsTheyWere(): void
    {
        $store = new ShadowStore();
        $store->set('t', [['id' => 1, 'a' => 1], ['id' => 2, 'a' => 5]]);
        $updates = new RowUpdates('t', ['id'], null, 'SQL', UpdateConflictAction::Ignore, checks: new FakeRowChecks([['id' => 1, 'a' => 0]]));

        $written = $updates->apply($store, [['row' => ['id' => 1, 'a' => 0], 'identity' => ['id' => 1]], ['row' => ['id' => 2, 'a' => 4], 'identity' => ['id' => 2]]]);

        self::assertSame([1], $written);
        self::assertSame([['id' => 1, 'a' => 1], ['id' => 2, 'a' => 4]], $store->get('t'));
    }

    public function testAdmitRefusesANullBeforeACheckAndACheckBeforeAKey(): void
    {
        $definition = new TableDefinition(['id', 'a'], [], ['id'], ['a'], []);
        $updates = new RowUpdates('t', ['id'], $definition, 'SQL', checks: new FakeRowChecks([['id' => 2, 'a' => null], ['id' => 2, 'a' => -1]]));

        try {
            $updates->admit(['id' => 2, 'a' => null], [['id' => 2, 'a' => 1]]);
            self::fail('The null was written.');
        } catch (NotNullViolationException $refusal) {
            self::assertSame('a', $refusal->getColumnName());
        }

        $this->expectExceptionMessage('broken c');

        $updates->admit(['id' => 2, 'a' => -1], [['id' => 2, 'a' => 1]]);
    }
}
