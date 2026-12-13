<?php

declare(strict_types=1);

namespace Tests\Unit\Shadow;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use ZtdQuery\Exception\ForeignKeyViolationException;
use ZtdQuery\Schema\Key\ForeignKeyDefinition;
use ZtdQuery\Schema\TableDefinition;
use ZtdQuery\Schema\TableDefinitionRegistry;
use ZtdQuery\Shadow\ForeignKeyEnds;
use ZtdQuery\Shadow\ForeignKeyIntegrity;
use ZtdQuery\Shadow\ParentKeyLookup;
use ZtdQuery\Shadow\Row\RowMatch;
use ZtdQuery\Shadow\ShadowStore;

#[CoversClass(ForeignKeyIntegrity::class)]
#[UsesClass(ForeignKeyEnds::class)]
#[UsesClass(ParentKeyLookup::class)]
#[UsesClass(RowMatch::class)]
#[UsesClass(ShadowStore::class)]
#[UsesClass(ForeignKeyDefinition::class)]
#[UsesClass(TableDefinition::class)]
#[UsesClass(TableDefinitionRegistry::class)]
#[UsesClass(ForeignKeyViolationException::class)]
#[UsesClass(\ZtdQuery\Schema\RowSet::class)]
final class ForeignKeyIntegrityTest extends TestCase
{
    public function testAssertHoldsPassesAShadowInWhichEveryChildFindsItsParent(): void
    {
        $registry = new TableDefinitionRegistry();
        $registry->register('children', new TableDefinition(['id', 'parent_id'], [], ['id'], [], [], foreignKeys: [
            'fk' => new ForeignKeyDefinition(['parent_id'], 'parents', ['id']),
        ]));
        $store = new ShadowStore();
        $store->set('parents', [['id' => 1]]);
        $store->set('children', [['id' => 10, 'parent_id' => 1]]);

        (new ForeignKeyIntegrity($registry, new ForeignKeyEnds($registry)))->assertHolds($store, 'INSERT');

        $this->expectNotToPerformAssertions();
    }

    public function testAssertHoldsRefusesAShadowInWhichAChildReferencesNothing(): void
    {
        $registry = new TableDefinitionRegistry();
        $registry->register('children', new TableDefinition(['id', 'parent_id'], [], ['id'], [], [], foreignKeys: [
            'fk' => new ForeignKeyDefinition(['parent_id'], 'parents', ['id']),
        ]));
        $store = new ShadowStore();
        $store->set('parents', []);
        $store->set('children', [['id' => 10, 'parent_id' => 1]]);

        $this->expectException(ForeignKeyViolationException::class);

        (new ForeignKeyIntegrity($registry, new ForeignKeyEnds($registry)))->assertHolds($store, 'INSERT');
    }

    public function testAssertHoldsLeavesAKeyWithANullInItAlone(): void
    {
        $registry = new TableDefinitionRegistry();
        $registry->register('children', new TableDefinition(['id', 'parent_id'], [], ['id'], [], [], foreignKeys: [
            'fk' => new ForeignKeyDefinition(['parent_id'], 'parents', ['id']),
        ]));
        $store = new ShadowStore();
        $store->set('parents', []);
        $store->set('children', [['id' => 10, 'parent_id' => null]]);

        (new ForeignKeyIntegrity($registry, new ForeignKeyEnds($registry)))->assertHolds($store, 'INSERT');

        $this->expectNotToPerformAssertions();
    }

    public function testAssertHoldsChecksNothingThroughAKeyWhoseEndsDisagree(): void
    {
        $registry = new TableDefinitionRegistry();
        $registry->register('children', new TableDefinition(['id', 'parent_id'], [], ['id'], [], [], foreignKeys: [
            'fk' => new ForeignKeyDefinition(['parent_id'], 'parents', ['a', 'b']),
        ]));
        $store = new ShadowStore();
        $store->set('parents', []);
        $store->set('children', [['id' => 10, 'parent_id' => 1]]);

        (new ForeignKeyIntegrity($registry, new ForeignKeyEnds($registry)))->assertHolds($store, 'INSERT');

        $this->expectNotToPerformAssertions();
    }

    public function testAssertHoldsLeavesARowThatDoesNotCarryTheKeyColumnsAlone(): void
    {
        $registry = new TableDefinitionRegistry();
        $registry->register('children', new TableDefinition(['id', 'parent_id'], [], ['id'], [], [], foreignKeys: [
            'fk' => new ForeignKeyDefinition(['parent_id'], 'parents', ['id']),
        ]));
        $store = new ShadowStore();
        $store->set('parents', []);
        $store->set('children', [['id' => 10]]);

        (new ForeignKeyIntegrity($registry, new ForeignKeyEnds($registry)))->assertHolds($store, 'INSERT');

        $this->expectNotToPerformAssertions();
    }

    public function testAssertHoldsPassesAStatementThatLeavesAnEarlierDanglingReferenceAsItWas(): void
    {
        $registry = new TableDefinitionRegistry();
        $registry->register('children', new TableDefinition(['id', 'parent_id'], [], ['id'], [], [], foreignKeys: [
            'fk' => new ForeignKeyDefinition(['parent_id'], 'parents', ['id']),
        ]));
        $store = new ShadowStore();
        $store->set('parents', [['id' => 1]]);
        $store->set('children', [['id' => 10, 'parent_id' => 99]]);
        $before = $store->snapshot();
        $store->insert('children', [['id' => 11, 'parent_id' => 1]]);

        (new ForeignKeyIntegrity($registry, new ForeignKeyEnds($registry)))->assertHolds($store, 'INSERT', $before);

        $this->expectNotToPerformAssertions();
    }

    public function testAssertHoldsRefusesAStatementThatAddsAChildToAParentAlreadyMissing(): void
    {
        $registry = new TableDefinitionRegistry();
        $registry->register('children', new TableDefinition(['id', 'parent_id'], [], ['id'], [], [], foreignKeys: [
            'fk' => new ForeignKeyDefinition(['parent_id'], 'parents', ['id']),
        ]));
        $store = new ShadowStore();
        $store->set('parents', []);
        $store->set('children', [['id' => 10, 'parent_id' => 99]]);
        $before = $store->snapshot();
        $store->insert('children', [['id' => 11, 'parent_id' => 99]]);

        $this->expectException(ForeignKeyViolationException::class);

        (new ForeignKeyIntegrity($registry, new ForeignKeyEnds($registry)))->assertHolds($store, 'INSERT', $before);
    }

    public function testDanglingCountsTheChildrenOfEachConstraintByTheValuesTheyReference(): void
    {
        $registry = new TableDefinitionRegistry();
        $registry->register('children', new TableDefinition(['id', 'parent_id'], [], ['id'], [], [], foreignKeys: [
            'fk' => new ForeignKeyDefinition(['parent_id'], 'parents', ['id']),
        ]));
        $store = new ShadowStore();
        $store->set('parents', [['id' => 1]]);
        $store->set('children', [
            ['id' => 10, 'parent_id' => 99],
            ['id' => 11, 'parent_id' => 99],
            ['id' => 12, 'parent_id' => 1],
            ['id' => 13, 'parent_id' => null],
        ]);

        $dangling = (new ForeignKeyIntegrity($registry, new ForeignKeyEnds($registry)))->dangling($store);

        self::assertSame([[2, 'children', 'fk', 'parents', ['id'], [99]]], array_values($dangling));
    }

    public function testAssertHoldsChecksOnlyTheKeysWhoseTimingItIsAskedAbout(): void
    {
        $registry = new TableDefinitionRegistry();
        $registry->register('children', new TableDefinition(['id', 'parent_id'], [], ['id'], [], [], foreignKeys: [
            'fk' => new ForeignKeyDefinition(['parent_id'], 'parents', ['id'], deferred: true),
        ]));
        $store = new ShadowStore();
        $store->set('parents', []);
        $store->set('children', []);
        $before = $store->snapshot();
        $store->insert('children', [['id' => 10, 'parent_id' => 99]]);
        $integrity = new ForeignKeyIntegrity($registry, new ForeignKeyEnds($registry));

        $integrity->assertHolds($store, 'INSERT', $before, false);
        $this->expectException(ForeignKeyViolationException::class);

        $integrity->assertHolds($store, 'COMMIT', $before, true);
    }
}
