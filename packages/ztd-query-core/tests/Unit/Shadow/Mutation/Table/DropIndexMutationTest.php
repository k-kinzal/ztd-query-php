<?php

declare(strict_types=1);

namespace Tests\Unit\Shadow\Mutation\Table;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use ZtdQuery\Exception\UnknownSchemaException;
use ZtdQuery\Schema\Key\CandidateKeySet;
use ZtdQuery\Schema\Key\TableIndex;
use ZtdQuery\Schema\RowSet;
use ZtdQuery\Schema\TableDefinition;
use ZtdQuery\Schema\TableDefinitionRegistry;
use ZtdQuery\Shadow\Mutation\Table\DropIndexMutation;
use ZtdQuery\Shadow\ShadowStore;

#[CoversClass(DropIndexMutation::class)]
#[UsesClass(UnknownSchemaException::class)]
#[UsesClass(CandidateKeySet::class)]
#[UsesClass(TableIndex::class)]
#[UsesClass(RowSet::class)]
#[UsesClass(TableDefinition::class)]
#[UsesClass(TableDefinitionRegistry::class)]
#[UsesClass(ShadowStore::class)]
final class DropIndexMutationTest extends TestCase
{
    public function testApplyRemovesTheIndexNamedInAnyCaseAndKeepsTheRows(): void
    {
        $registry = new TableDefinitionRegistry();
        $kept = new TableIndex('t_v', ['v'], false);
        $registry->register('t', (new TableDefinition(['id', 'u', 'v'], [], ['id'], [], []))->withIndexes([
            'T_U' => new TableIndex('T_U', ['u'], true),
            't_v' => $kept,
        ]));
        $store = new ShadowStore();
        $store->set('t', [['id' => 1, 'u' => 10, 'v' => 'a']]);

        (new DropIndexMutation('t', 't_u', $registry, 'DROP INDEX t_u'))->apply($store, []);

        $table = $registry->get('t');
        self::assertNotNull($table);
        self::assertSame(['t_v' => $kept], $table->indexes);
        self::assertSame([], $table->uniqueKeys());
        self::assertSame([['id' => 1, 'u' => 10, 'v' => 'a']], $store->get('t'));
    }

    public function testApplyRefusesAnIndexThatIsGone(): void
    {
        $registry = new TableDefinitionRegistry();
        $registry->register('t', new TableDefinition(['id'], [], ['id'], [], []));

        $this->expectException(UnknownSchemaException::class);

        (new DropIndexMutation('t', 't_u', $registry, 'DROP INDEX t_u'))->apply(new ShadowStore(), []);
    }

    public function testTableNameIsTheTableTheIndexIsOn(): void
    {
        self::assertSame('t', (new DropIndexMutation('t', 'i', new TableDefinitionRegistry(), 'sql'))->tableName());
    }
}
