<?php

declare(strict_types=1);

namespace Tests\Unit\Shadow\Mutation\Table;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use ZtdQuery\Exception\DuplicateKeyException;
use ZtdQuery\Exception\UnknownSchemaException;
use ZtdQuery\Schema\Key\CandidateKeyConflict;
use ZtdQuery\Schema\Key\CandidateKeyMatch;
use ZtdQuery\Schema\Key\CandidateKeySet;
use ZtdQuery\Schema\Key\TableIndex;
use ZtdQuery\Schema\RowSet;
use ZtdQuery\Schema\TableDefinition;
use ZtdQuery\Schema\TableDefinitionRegistry;
use ZtdQuery\Shadow\Mutation\Table\CreateIndexMutation;
use ZtdQuery\Shadow\ShadowStore;

#[CoversClass(CreateIndexMutation::class)]
#[UsesClass(DuplicateKeyException::class)]
#[UsesClass(UnknownSchemaException::class)]
#[UsesClass(CandidateKeyConflict::class)]
#[UsesClass(CandidateKeyMatch::class)]
#[UsesClass(CandidateKeySet::class)]
#[UsesClass(TableIndex::class)]
#[UsesClass(RowSet::class)]
#[UsesClass(TableDefinition::class)]
#[UsesClass(TableDefinitionRegistry::class)]
#[UsesClass(ShadowStore::class)]
final class CreateIndexMutationTest extends TestCase
{
    public function testApplyAddsTheIndexToTheTable(): void
    {
        $registry = new TableDefinitionRegistry();
        $registry->register('t', new TableDefinition(['id', 'u'], [], ['id'], [], []));
        $index = new TableIndex('t_u', ['u'], true);

        (new CreateIndexMutation('t', $index, $registry, 'CREATE UNIQUE INDEX t_u ON t (u)'))->apply(new ShadowStore(), []);

        $table = $registry->get('t');
        self::assertNotNull($table);
        self::assertSame(['t_u' => $index], $table->indexes);
        self::assertSame(['t_u' => ['u']], $table->uniqueKeys());
    }

    public function testApplyRefusesAUniqueIndexTheRowsAlreadyBreak(): void
    {
        $registry = new TableDefinitionRegistry();
        $registry->register('t', new TableDefinition(['id', 'u'], [], ['id'], [], []));
        $store = new ShadowStore();
        $store->set('t', [['id' => 1, 'u' => 10], ['id' => 2, 'u' => 10]]);

        try {
            (new CreateIndexMutation('t', new TableIndex('t_u', ['u'], true), $registry, 'sql'))->apply($store, []);
            self::fail('The index was created.');
        } catch (DuplicateKeyException $refusal) {
            self::assertSame('t_u', $refusal->getKeyName());
        }
        self::assertSame([], $registry->get('t')?->indexes);
    }

    public function testApplyAcceptsRowsThatRepeatOnlyWhereTheyHoldNull(): void
    {
        $registry = new TableDefinitionRegistry();
        $registry->register('t', new TableDefinition(['id', 'u'], [], ['id'], [], []));
        $store = new ShadowStore();
        $store->set('t', [['id' => 1, 'u' => null], ['id' => 2, 'u' => null]]);

        (new CreateIndexMutation('t', new TableIndex('t_u', ['u'], true), $registry, 'sql'))->apply($store, []);

        self::assertArrayHasKey('t_u', $registry->get('t')->indexes ?? []);
    }

    public function testApplyAcceptsAnIndexThatIsNotUniqueWhateverTheRows(): void
    {
        $registry = new TableDefinitionRegistry();
        $registry->register('t', new TableDefinition(['id', 'u'], [], ['id'], [], []));
        $store = new ShadowStore();
        $store->set('t', [['id' => 1, 'u' => 10], ['id' => 2, 'u' => 10]]);

        (new CreateIndexMutation('t', new TableIndex('t_u', ['u'], false), $registry, 'sql'))->apply($store, []);

        $table = $registry->get('t');
        self::assertNotNull($table);
        self::assertArrayHasKey('t_u', $table->indexes);
        self::assertSame([], $table->uniqueKeys());
    }

    public function testApplyKeepsATemporaryTableTemporary(): void
    {
        $registry = new TableDefinitionRegistry();
        $registry->register('t', new TableDefinition(['id', 'u'], [], ['id'], [], []), true);

        (new CreateIndexMutation('t', new TableIndex('t_u', ['u'], false), $registry, 'sql'))->apply(new ShadowStore(), []);

        self::assertTrue($registry->isTemporary('t'));
    }

    public function testApplyRefusesATableThatIsGone(): void
    {
        $this->expectException(UnknownSchemaException::class);

        (new CreateIndexMutation('t', new TableIndex('t_u', ['u'], false), new TableDefinitionRegistry(), 'sql'))->apply(new ShadowStore(), []);
    }

    public function testTableNameIsTheIndexedTable(): void
    {
        self::assertSame('t', (new CreateIndexMutation('t', new TableIndex('i', ['u'], false), new TableDefinitionRegistry(), 'sql'))->tableName());
    }
}
