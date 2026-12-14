<?php

declare(strict_types=1);

namespace Tests\Unit\Shadow\Mutation\Table;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use ZtdQuery\Exception\DuplicateKeyException;
use ZtdQuery\Exception\ForeignKeyViolationException;
use ZtdQuery\Exception\NotNullViolationException;
use ZtdQuery\Schema\Key\CandidateKeyConflict;
use ZtdQuery\Schema\Key\CandidateKeyMatch;
use ZtdQuery\Schema\Key\CandidateKeySet;
use ZtdQuery\Schema\Key\ForeignKeyDefinition;
use ZtdQuery\Schema\RowSet;
use ZtdQuery\Schema\TableDefinition;
use ZtdQuery\Schema\TableDefinitionRegistry;
use ZtdQuery\Shadow\ForeignKeyEnds;
use ZtdQuery\Shadow\Mutation\Table\AlteredTableRows;
use ZtdQuery\Shadow\ParentKeyLookup;
use ZtdQuery\Shadow\Row\RowMatch;
use ZtdQuery\Shadow\ShadowStore;

#[CoversClass(AlteredTableRows::class)]
#[UsesClass(CandidateKeyConflict::class)]
#[UsesClass(CandidateKeyMatch::class)]
#[UsesClass(CandidateKeySet::class)]
#[UsesClass(DuplicateKeyException::class)]
#[UsesClass(ForeignKeyDefinition::class)]
#[UsesClass(ForeignKeyEnds::class)]
#[UsesClass(ForeignKeyViolationException::class)]
#[UsesClass(NotNullViolationException::class)]
#[UsesClass(ParentKeyLookup::class)]
#[UsesClass(RowMatch::class)]
#[UsesClass(RowSet::class)]
#[UsesClass(ShadowStore::class)]
#[UsesClass(TableDefinition::class)]
#[UsesClass(TableDefinitionRegistry::class)]
final class AlteredTableRowsTest extends TestCase
{
    public function testAssertAcceptedRefusesRowsRepeatingTheNewPrimaryKey(): void
    {
        $after = new TableDefinition(['id', 'name'], [], ['id'], ['id'], []);

        $this->expectException(DuplicateKeyException::class);
        $this->expectExceptionMessage("Duplicate entry '1' for key 'PRIMARY' in table 'c'.");

        (new AlteredTableRows(new TableDefinitionRegistry(), 'c', 'ALTER TABLE c ADD PRIMARY KEY (id)'))
            ->assertAccepted(null, $after, [['id' => 1, 'name' => 'a'], ['id' => 1, 'name' => 'b']], new ShadowStore());
    }

    public function testAssertAcceptedRefusesRowsRepeatingANewUniqueKey(): void
    {
        $after = new TableDefinition(['id', 'name'], [], ['id'], ['id'], ['name' => ['name']]);

        $this->expectException(DuplicateKeyException::class);
        $this->expectExceptionMessage("Duplicate entry ''a'' for key 'name' in table 'c'.");

        (new AlteredTableRows(new TableDefinitionRegistry(), 'c', 'ALTER TABLE c ADD UNIQUE (name)'))
            ->assertAccepted(null, $after, [['id' => 1, 'name' => 'a'], ['id' => 2, 'name' => 'a']], new ShadowStore());
    }

    public function testAssertAcceptedLetsRowsWithANullInAUniqueKeyRepeatEachOther(): void
    {
        $after = new TableDefinition(['id', 'name', 'd'], [], ['id'], ['id'], ['name_d' => ['name', 'd']]);
        $rows = [['id' => 1, 'name' => 'a', 'd' => null], ['id' => 2, 'name' => 'a', 'd' => null]];

        (new AlteredTableRows(new TableDefinitionRegistry(), 'c', 'ALTER TABLE c ADD UNIQUE (name, d)'))
            ->assertAccepted(null, $after, $rows, new ShadowStore());

        $this->addToAssertionCount(1);
    }

    public function testAssertAcceptedRefusesTheFirstOffendingRowForWhatItBreaks(): void
    {
        $after = new TableDefinition(['id', 'name'], [], ['id'], ['id', 'name'], []);
        $rows = [['id' => 1, 'name' => 'a'], ['id' => 1, 'name' => 'b'], ['id' => 2, 'name' => null]];

        $this->expectException(DuplicateKeyException::class);

        (new AlteredTableRows(new TableDefinitionRegistry(), 'c', 'ALTER TABLE c MODIFY name TEXT NOT NULL, ADD PRIMARY KEY (id)'))
            ->assertAccepted(null, $after, $rows, new ShadowStore());
    }

    public function testAssertAcceptedRefusesANullBeforeALaterRepeatedKey(): void
    {
        $after = new TableDefinition(['id', 'name'], [], ['id'], ['id', 'name'], []);
        $rows = [['id' => 1, 'name' => null], ['id' => 1, 'name' => 'b']];

        $this->expectException(NotNullViolationException::class);
        $this->expectExceptionMessage("Column 'name' in table 'c' cannot be NULL.");

        (new AlteredTableRows(new TableDefinitionRegistry(), 'c', 'ALTER TABLE c MODIFY name TEXT NOT NULL, ADD PRIMARY KEY (id)'))
            ->assertAccepted(null, $after, $rows, new ShadowStore());
    }

    public function testAssertAcceptedRefusesAnAddedForeignKeyAnOrphanBreaks(): void
    {
        $store = new ShadowStore();
        $store->set('p', [['id' => 1]]);
        $before = new TableDefinition(['id', 'parent_id'], [], ['id'], ['id'], []);
        $after = new TableDefinition(['id', 'parent_id'], [], ['id'], ['id'], [], foreignKeys: [
            'ch_ibfk_1' => new ForeignKeyDefinition(['parent_id'], 'p', ['id']),
        ]);

        $this->expectException(ForeignKeyViolationException::class);
        $this->expectExceptionMessage("Foreign key constraint 'ch_ibfk_1' violated: referenced row not found in 'p.id'.");

        (new AlteredTableRows(new TableDefinitionRegistry(), 'ch', 'ALTER TABLE ch ADD FOREIGN KEY (parent_id) REFERENCES p(id)'))
            ->assertAccepted($before, $after, [['id' => 1, 'parent_id' => 1], ['id' => 2, 'parent_id' => 99]], $store);
    }

    public function testAssertAcceptedChecksAnAddedForeignKeyAgainstTheTableATemporaryTableHides(): void
    {
        $registry = new TableDefinitionRegistry();
        $registry->register('p', new TableDefinition(['id'], [], ['id'], ['id'], []));
        $registry->register('p', new TableDefinition(['id'], [], ['id'], ['id'], []), true);
        $store = new ShadowStore();
        $store->set('p', [['id' => 1]]);
        $store->hide('p');
        $store->set('p', [['id' => 2]]);
        $before = new TableDefinition(['id', 'parent_id'], [], ['id'], ['id'], []);
        $after = new TableDefinition(['id', 'parent_id'], [], ['id'], ['id'], [], foreignKeys: [
            'ch_ibfk_1' => new ForeignKeyDefinition(['parent_id'], 'p', ['id']),
        ]);

        (new AlteredTableRows($registry, 'ch', 'ALTER TABLE ch ADD FOREIGN KEY (parent_id) REFERENCES p(id)'))
            ->assertAccepted($before, $after, [['id' => 1, 'parent_id' => 1]], $store);

        self::assertSame([[['id' => 2]], true], [$store->get('p'), $registry->isTemporary('p')]);
    }

    public function testAssertAcceptedLeavesAForeignKeyTheStatementKeepsUnchecked(): void
    {
        $foreignKey = new ForeignKeyDefinition(['parent_id'], 'p', ['id']);
        $before = new TableDefinition(['id', 'parent_id'], [], ['id'], ['id'], [], foreignKeys: ['fk' => $foreignKey]);
        $after = new TableDefinition(['id', 'parent_id', 'note'], [], ['id'], ['id'], [], foreignKeys: ['fk' => $foreignKey]);

        (new AlteredTableRows(new TableDefinitionRegistry(), 'ch', 'ALTER TABLE ch ADD COLUMN note TEXT'))
            ->assertAccepted($before, $after, [['id' => 1, 'parent_id' => 99, 'note' => null]], new ShadowStore());

        $this->addToAssertionCount(1);
    }

    public function testAssertNoNullAcceptsARowWithValuesInEveryNotNullColumn(): void
    {
        $after = new TableDefinition(['id', 'name'], [], ['id'], ['id', 'name'], []);

        (new AlteredTableRows(new TableDefinitionRegistry(), 'c', 'ALTER TABLE c MODIFY name TEXT NOT NULL'))
            ->assertNoNull($after, ['id' => 1, 'name' => 'a']);

        $this->addToAssertionCount(1);
    }

    public function testAssertNoNullRefusesANullInANotNullColumn(): void
    {
        $after = new TableDefinition(['id', 'email'], [], ['id'], ['id', 'email'], []);

        $this->expectException(NotNullViolationException::class);
        $this->expectExceptionMessage("Column 'email' in table 'c' cannot be NULL.");

        (new AlteredTableRows(new TableDefinitionRegistry(), 'c', 'ALTER TABLE c MODIFY email TEXT NOT NULL'))
            ->assertNoNull($after, ['id' => 1, 'email' => null]);
    }

    public function testAssertReferencedChecksAKeyPointingBackAtTheTableAgainstItsOwnRows(): void
    {
        $foreignKey = new ForeignKeyDefinition(['up'], 'ch', ['id']);
        $rows = [['id' => 1, 'up' => null], ['id' => 2, 'up' => 1], ['id' => 3, 'up' => 2]];

        (new AlteredTableRows(new TableDefinitionRegistry(), 'ch', 'ALTER TABLE ch ADD FOREIGN KEY (up) REFERENCES ch(id)'))
            ->assertReferenced('fk_up', $foreignKey, $rows, new ShadowStore());

        $this->addToAssertionCount(1);
    }

    public function testAssertReferencedRefusesARowPointingAtNoRowOfTheTableItself(): void
    {
        $foreignKey = new ForeignKeyDefinition(['up'], 'ch', ['id']);

        $this->expectException(ForeignKeyViolationException::class);

        (new AlteredTableRows(new TableDefinitionRegistry(), 'ch', 'ALTER TABLE ch ADD FOREIGN KEY (up) REFERENCES ch(id)'))
            ->assertReferenced('fk_up', $foreignKey, [['id' => 1, 'up' => 7]], new ShadowStore());
    }

    public function testAssertReferencedReadsTheReferencedColumnsFromThePrimaryKeyOfTheReferencedTable(): void
    {
        $registry = new TableDefinitionRegistry();
        $registry->register('p', new TableDefinition(['id'], [], ['id'], ['id'], []));
        $store = new ShadowStore();
        $store->set('p', [['id' => 1]]);

        (new AlteredTableRows($registry, 'ch', 'ALTER TABLE ch ADD FOREIGN KEY (parent_id) REFERENCES p'))
            ->assertReferenced('fk', new ForeignKeyDefinition(['parent_id'], 'p', []), [['id' => 1, 'parent_id' => 1]], $store);

        $this->addToAssertionCount(1);
    }

    public function testAssertReferencedSkipsAKeyWhoseEndsDoNotPair(): void
    {
        (new AlteredTableRows(new TableDefinitionRegistry(), 'ch', 'ALTER TABLE ch ADD FOREIGN KEY (parent_id) REFERENCES missing'))
            ->assertReferenced('fk', new ForeignKeyDefinition(['parent_id'], 'missing', []), [['id' => 1, 'parent_id' => 1]], new ShadowStore());

        $this->addToAssertionCount(1);
    }

    public function testSameReferenceComparesColumnsAndTheReferencedEnd(): void
    {
        $rows = new AlteredTableRows(new TableDefinitionRegistry(), 'ch', 'ALTER TABLE ch');
        $key = new ForeignKeyDefinition(['parent_id'], 'p', ['id']);

        self::assertTrue($rows->sameReference($key, new ForeignKeyDefinition(['parent_id'], 'P', ['id'])));
        self::assertFalse($rows->sameReference($key, new ForeignKeyDefinition(['other_id'], 'p', ['id'])));
        self::assertFalse($rows->sameReference($key, new ForeignKeyDefinition(['parent_id'], 'q', ['id'])));
        self::assertFalse($rows->sameReference($key, new ForeignKeyDefinition(['parent_id'], 'p', ['code'])));
    }
}
