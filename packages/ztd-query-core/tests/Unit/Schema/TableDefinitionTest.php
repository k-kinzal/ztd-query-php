<?php

declare(strict_types=1);

namespace Tests\Unit\Schema;

use Closure;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use ZtdQuery\Schema\CheckConstraint;
use ZtdQuery\Schema\ColumnDeclaration;
use ZtdQuery\Schema\ColumnTypeFamily;
use ZtdQuery\Schema\Key\CandidateKeySet;
use ZtdQuery\Schema\Key\ForeignKeyDefinition;
use ZtdQuery\Schema\Key\IdentityGeneration;
use ZtdQuery\Schema\Key\IdentityGenerationStrategy;
use ZtdQuery\Schema\Key\PartialUniqueIndex;
use ZtdQuery\Schema\Key\TableIndex;
use ZtdQuery\Schema\Partition\TablePartitioning;
use ZtdQuery\Schema\Partition\TablePartitionKey;
use ZtdQuery\Schema\Partition\TablePartitionRelation;
use ZtdQuery\Schema\Partition\TablePartitionStrategy;
use ZtdQuery\Schema\TableDefinition;

#[UsesClass(ColumnDeclaration::class)]
#[UsesClass(CheckConstraint::class)]
#[UsesClass(CandidateKeySet::class)]
#[UsesClass(ForeignKeyDefinition::class)]
#[UsesClass(PartialUniqueIndex::class)]
#[UsesClass(TableIndex::class)]
#[UsesClass(TablePartitioning::class)]
#[UsesClass(TablePartitionKey::class)]
#[UsesClass(TablePartitionRelation::class)]
#[CoversClass(TableDefinition::class)]
final class TableDefinitionTest extends TestCase
{
    public function testKeepsEverythingATableDeclaresAboutItself(): void
    {
        $typedColumns = ['id' => new ColumnDeclaration(ColumnTypeFamily::INTEGER, 'INT')];

        $definition = new TableDefinition(
            ['id', 'name'],
            ['id' => 'INT', 'name' => 'VARCHAR(255)'],
            ['id'],
            ['id'],
            ['unique_name' => ['name']],
            $typedColumns,
            ['name' => "'anonymous'"],
            ['id' => IdentityGenerationStrategy::MaxValue],
            ['name' => "CONCAT('user-', id)"],
            ['fk_parent' => new ForeignKeyDefinition(['id'], 'parents', ['id'])],
            new TablePartitioning(['p0' => 'id < 10']),
        );

        self::assertSame(['id', 'name'], $definition->columns);
        self::assertSame(['id' => 'INT', 'name' => 'VARCHAR(255)'], $definition->columnTypes);
        self::assertSame(['id'], $definition->primaryKeys);
        self::assertSame(['id'], $definition->notNullColumns);
        self::assertSame(['unique_name' => ['name']], $definition->uniqueConstraints);
        self::assertSame($typedColumns, $definition->typedColumns);
        self::assertSame(['name' => "'anonymous'"], $definition->columnDefaults);
        self::assertSame(['id' => IdentityGenerationStrategy::MaxValue], $definition->identityStrategies);
        self::assertSame(['name' => "CONCAT('user-', id)"], $definition->generatedExpressions);
        self::assertSame(['fk_parent'], array_keys($definition->foreignKeys));
        self::assertSame(['id < 10'], $definition->partitioning?->predicatesFor(['p0']));
    }

    public function testTypedColumnsDefaultsToEmpty(): void
    {
        $definition = new TableDefinition(
            ['id'],
            ['id' => 'INT'],
            [],
            [],
            [],
        );

        self::assertSame([], $definition->typedColumns);
        self::assertSame([], $definition->columnDefaults);
        self::assertSame([], $definition->identityStrategies);
        self::assertSame([], $definition->generatedExpressions);
        self::assertSame([], $definition->foreignKeys);
        self::assertNull($definition->partitioning);
        self::assertNull($definition->partitionKey);
        self::assertNull($definition->partitionRelation);
        self::assertSame([], $definition->partialUniqueIndexes);
    }

    public function testWithPartitioningPreservesSchemaAndReturnsNewDefinition(): void
    {
        $definition = new TableDefinition(['id'], ['id' => 'INT'], ['id'], ['id'], []);
        $partitioning = new TablePartitioning(['p0' => 'id < 10']);

        $partitioned = $definition->withPartitioning($partitioning);

        self::assertNotSame($definition, $partitioned);
        self::assertSame($definition->columns, $partitioned->columns);
        self::assertSame($definition->primaryKeys, $partitioned->primaryKeys);
        self::assertSame($partitioning, $partitioned->partitioning);
    }

    public function testCandidateKeysWithPartitionKeyCandidateKeysPartitionMetadataCopiesPreserveOtherSchemaState(): void
    {
        $definition = new TableDefinition(['id'], ['id' => 'INT'], ['id'], ['id'], []);
        $key = new TablePartitionKey(TablePartitionStrategy::Range, ['id']);
        $relation = new TablePartitionRelation('events', 'id >= 10');

        $partition = $definition->withPartitionKey($key)->withPartitionRelation($relation);

        self::assertSame($key, $partition->partitionKey);
        self::assertSame($relation, $partition->partitionRelation);
        self::assertSame($definition->columns, $partition->columns);
        self::assertSame($definition->candidateKeys()->keys(), $partition->candidateKeys()->keys());
    }

    public function testWithPartialUniqueIndexPreservesSchemaAndIndexesByName(): void
    {
        $definition = new TableDefinition(['email', 'status'], ['email' => 'TEXT', 'status' => 'TEXT'], [], [], []);
        $index = new PartialUniqueIndex('users_active_email', ['email'], "status = 'active'");

        $indexed = $definition->withPartialUniqueIndex($index);

        self::assertNotSame($definition, $indexed);
        self::assertSame([], $definition->partialUniqueIndexes);
        self::assertSame($index, $indexed->partialUniqueIndexes['users_active_email']);
        self::assertSame($definition->columns, $indexed->columns);
    }

    public function testWithPartitionKeyAnswersATableDividedByThatKey(): void
    {
        $definition = new TableDefinition(['id'], [], ['id'], [], []);
        $key = new TablePartitionKey(TablePartitionStrategy::Range, ['id']);

        $divided = $definition->withPartitionKey($key);

        self::assertSame($key, $divided->partitionKey);
        self::assertNull($definition->partitionKey);
    }

    public function testWithPartitionRelationAnswersATableThatIsPartOfAnother(): void
    {
        $definition = new TableDefinition(['id'], [], ['id'], [], []);
        $relation = new TablePartitionRelation('parent', 'id < 10');

        $part = $definition->withPartitionRelation($relation);

        self::assertSame($relation, $part->partitionRelation);
        self::assertNull($definition->partitionRelation);
    }
    public function testCheckConstraintsDefaultToNone(): void
    {
        $definition = new TableDefinition(['id'], [], ['id'], ['id'], []);

        self::assertSame([], $definition->checkConstraints);
    }

    public function testWithCheckConstraintsReplacesTheChecksAndKeepsTheRest(): void
    {
        $check = new CheckConstraint('t_chk_1', 'qty >= 0');
        $definition = new TableDefinition(['id', 'qty'], ['qty' => 'INT'], ['id'], ['id'], [], checkConstraints: [new CheckConstraint('old', 'qty > 9')]);

        $replaced = $definition->withCheckConstraints([$check]);

        self::assertSame([$check], $replaced->checkConstraints);
        self::assertSame(['id', 'qty'], $replaced->columns);
        self::assertSame(['qty' => 'INT'], $replaced->columnTypes);
        self::assertSame('old', $definition->checkConstraints[0]->name);
    }

    public function testCopiesKeepTheCheckConstraints(): void
    {
        $check = new CheckConstraint('t_chk_1', 'qty >= 0');
        $definition = new TableDefinition(['id', 'qty'], [], ['id'], ['id'], [], checkConstraints: [$check]);

        self::assertSame([$check], $definition->withPartitioning(null)->checkConstraints);
        self::assertSame([$check], $definition->withPartitionKey(null)->checkConstraints);
        self::assertSame([$check], $definition->withPartitionRelation(null)->checkConstraints);
        self::assertSame([$check], $definition->withPartialUniqueIndex(new PartialUniqueIndex('p', ['qty'], 'qty > 0'))->checkConstraints);
    }

    public function testIdentityGenerationsDefaultToNone(): void
    {
        self::assertSame([], (new TableDefinition(['id'], [], ['id'], ['id'], []))->identityGenerations);
    }

    public function testWithIdentityGenerationsReplacesThemAndKeepsTheRest(): void
    {
        $definition = new TableDefinition(['id', 'n'], [], ['id'], ['id'], [], identityStrategies: ['id' => IdentityGenerationStrategy::Sequence], identityGenerations: ['id' => IdentityGeneration::Always]);

        $replaced = $definition->withIdentityGenerations(['id' => IdentityGeneration::ByDefault]);

        self::assertSame(['id' => IdentityGeneration::ByDefault], $replaced->identityGenerations);
        self::assertSame(['id' => IdentityGenerationStrategy::Sequence], $replaced->identityStrategies);
        self::assertSame(['id' => IdentityGeneration::Always], $definition->identityGenerations);
    }

    public function testCopiesKeepTheIdentityGenerations(): void
    {
        $generations = ['id' => IdentityGeneration::Always];
        $definition = new TableDefinition(['id', 'qty'], [], ['id'], ['id'], [], identityGenerations: $generations);

        self::assertSame($generations, $definition->withPartitioning(null)->identityGenerations);
        self::assertSame($generations, $definition->withPartitionKey(null)->identityGenerations);
        self::assertSame($generations, $definition->withPartitionRelation(null)->identityGenerations);
        self::assertSame($generations, $definition->withPartialUniqueIndex(new PartialUniqueIndex('p', ['qty'], 'qty > 0'))->identityGenerations);
        self::assertSame($generations, $definition->withCheckConstraints([])->identityGenerations);
    }

    public function testIndexesDefaultToNoneAndTheTableToStored(): void
    {
        $definition = new TableDefinition(['id'], [], ['id'], [], []);

        self::assertSame([], $definition->indexes);
        self::assertFalse($definition->virtual);
    }

    public function testUniqueKeysAddTheUniqueIndexesZtdModelsAfterTheConstraints(): void
    {
        $definition = (new TableDefinition(['id', 'a', 'b', 'c'], [], ['id'], [], ['a_key' => ['a']]))->withIndexes([
            'b_index' => new TableIndex('b_index', ['b'], true),
            'c_index' => new TableIndex('c_index', ['c'], false),
            'opaque' => TableIndex::opaque('opaque', true),
        ]);

        self::assertSame(['a_key' => ['a'], 'b_index' => ['b']], $definition->uniqueKeys());
        self::assertSame(['PRIMARY' => ['id'], 'a_key' => ['a'], 'b_index' => ['b']], $definition->candidateKeys()->keys());
    }

    public function testUniqueKeysKeepAConstraintAndAnIndexOfTheSameName(): void
    {
        $definition = (new TableDefinition(['a', 'b'], [], [], [], ['k' => ['a'], 'k_index' => ['b']]))->withIndexes(['k' => new TableIndex('k', ['a', 'b'], true)]);

        self::assertSame(['k' => ['a'], 'k_index' => ['b'], 'k_index_index' => ['a', 'b']], $definition->uniqueKeys());
    }

    public function testHasOpaqueUniqueIndexOnlyForAUniqueIndexZtdCannotModel(): void
    {
        $definition = new TableDefinition(['a'], [], [], [], []);

        self::assertFalse($definition->hasOpaqueUniqueIndex());
        self::assertFalse($definition->withIndexes(['i' => TableIndex::opaque('i', false)])->hasOpaqueUniqueIndex());
        self::assertFalse($definition->withIndexes(['i' => new TableIndex('i', ['a'], true)])->hasOpaqueUniqueIndex());
        self::assertTrue($definition->withIndexes(['i' => TableIndex::opaque('i', true)])->hasOpaqueUniqueIndex());
    }

    public function testIndexFindsAnIndexByItsNameInAnyCase(): void
    {
        $index = new TableIndex('Users_Email', ['email'], true);
        $definition = (new TableDefinition(['email'], [], [], [], []))->withIndexes(['Users_Email' => $index]);

        self::assertSame($index, $definition->index('users_email'));
        self::assertNull($definition->index('users_name'));
    }

    public function testWithIndexesReplacesTheIndexesAndKeepsTheRest(): void
    {
        $definition = new TableDefinition(['id', 'u'], ['id' => 'INT'], ['id'], ['id'], ['u_key' => ['u']]);
        $indexes = ['i' => new TableIndex('i', ['u'], false)];

        $indexed = $definition->withIndexes($indexes);

        self::assertSame($indexes, $indexed->indexes);
        self::assertSame(['u_key' => ['u']], $indexed->uniqueConstraints);
        self::assertSame(['id' => 'INT'], $indexed->columnTypes);
        self::assertSame([], $definition->indexes);
    }

    /**
     * @return iterable<string, array{Closure(TableDefinition): TableDefinition}>
     */
    public static function providerCopies(): iterable
    {
        yield 'partitioning' => [static fn (TableDefinition $definition): TableDefinition => $definition->withPartitioning(null)];
        yield 'partition key' => [static fn (TableDefinition $definition): TableDefinition => $definition->withPartitionKey(null)];
        yield 'partition relation' => [static fn (TableDefinition $definition): TableDefinition => $definition->withPartitionRelation(null)];
        yield 'partial unique index' => [static fn (TableDefinition $definition): TableDefinition => $definition->withPartialUniqueIndex(new PartialUniqueIndex('p', ['qty'], 'qty > 0'))];
        yield 'check constraints' => [static fn (TableDefinition $definition): TableDefinition => $definition->withCheckConstraints([])];
        yield 'identity generations' => [static fn (TableDefinition $definition): TableDefinition => $definition->withIdentityGenerations([])];
    }

    /**
     * @param Closure(TableDefinition): TableDefinition $copy
     */
    #[DataProvider('providerCopies')]
    public function testCopiesKeepTheIndexesAndWhetherTheTableIsVirtual(Closure $copy): void
    {
        $indexes = ['i' => new TableIndex('i', ['qty'], true)];

        $copied = $copy((new TableDefinition(['id', 'qty'], [], ['id'], ['id'], [], virtual: true))->withIndexes($indexes));

        self::assertSame($indexes, $copied->indexes);
        self::assertTrue($copied->virtual);
    }
}
