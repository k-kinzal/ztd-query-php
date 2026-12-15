<?php

declare(strict_types=1);

namespace Tests\Unit\Shadow\Write;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use ZtdQuery\Exception\NotNullViolationException;
use ZtdQuery\Platform\MySql\Shadow\Write\MySqlNotNullRequirement;
use ZtdQuery\Platform\MySql\Shadow\Write\MySqlRowCounting;
use ZtdQuery\Platform\MySql\Shadow\Write\MySqlWritePolicy;
use ZtdQuery\Schema\Key\CandidateKeySet;
use ZtdQuery\Schema\Key\ForeignKeyDefinition;
use ZtdQuery\Schema\TableDefinition;
use ZtdQuery\Schema\TableDefinitionRegistry;
use ZtdQuery\Shadow\Row\RowMatch;
use ZtdQuery\Shadow\Write\ProposedRow;

#[CoversClass(MySqlWritePolicy::class)]
#[UsesClass(MySqlNotNullRequirement::class)]
#[UsesClass(MySqlRowCounting::class)]
#[UsesClass(CandidateKeySet::class)]
#[UsesClass(ForeignKeyDefinition::class)]
#[UsesClass(TableDefinition::class)]
#[UsesClass(TableDefinitionRegistry::class)]
#[UsesClass(RowMatch::class)]
#[UsesClass(ProposedRow::class)]
#[UsesClass(NotNullViolationException::class)]
final class MySqlWritePolicyTest extends TestCase
{
    public function testOfRefusesANullInANotNullColumnAndCountsAsMySqlDoes(): void
    {
        $definition = new TableDefinition(['id', 'name'], [], ['id'], ['id', 'name'], []);
        $policy = MySqlWritePolicy::of(new TableDefinitionRegistry(), 't', $definition, 'SQL', false);
        self::assertNotNull($policy);

        self::assertInstanceOf(NotNullViolationException::class, $policy->refusal(new ProposedRow(['id' => 1, 'name' => null])));
        self::assertInstanceOf(MySqlRowCounting::class, $policy->counting());
    }

    public function testOfRequiresNothingWithIgnore(): void
    {
        $definition = new TableDefinition(['id', 'name'], [], ['id'], ['id', 'name'], []);
        $policy = MySqlWritePolicy::of(new TableDefinitionRegistry(), 't', $definition, 'SQL', true);

        self::assertNull($policy?->refusal(new ProposedRow(['id' => 1, 'name' => null])));
    }

    public function testOfIsNullForATableTheSessionDoesNotKnow(): void
    {
        self::assertNull(MySqlWritePolicy::of(new TableDefinitionRegistry(), 't', null, 'SQL', false));
    }

    public function testReferencedFindsAForeignKeyOfAnyTableThatReferencesTheTable(): void
    {
        $registry = new TableDefinitionRegistry();
        $registry->register('parent', new TableDefinition(['id'], [], ['id'], ['id'], []));
        $registry->register('child', new TableDefinition(['pid'], [], [], [], [], foreignKeys: ['fk' => new ForeignKeyDefinition(['pid'], 'Parent', ['id'])]));

        self::assertSame([true, false], [MySqlWritePolicy::referenced($registry, 'parent'), MySqlWritePolicy::referenced($registry, 'child')]);
    }

    public function testRefusalIsTheFirstRefusalOfItsRequirements(): void
    {
        $definition = new TableDefinition(['id', 'a', 'b'], [], ['id'], ['a', 'b'], []);
        $counting = new MySqlRowCounting($definition);
        $policy = new MySqlWritePolicy([new MySqlNotNullRequirement($definition, 't', 'SQL')], $counting);

        $refusal = $policy->refusal(new ProposedRow(['id' => 1, 'a' => null, 'b' => null]));

        self::assertInstanceOf(NotNullViolationException::class, $refusal);
        self::assertSame('a', $refusal->getColumnName());
        self::assertNull((new MySqlWritePolicy([], $counting))->refusal(new ProposedRow(['id' => 1, 'a' => null])));
    }

    public function testCountingIsTheCountingItComposes(): void
    {
        $counting = new MySqlRowCounting(new TableDefinition(['id'], [], ['id'], ['id'], []));

        self::assertSame($counting, (new MySqlWritePolicy([], $counting))->counting());
    }
}
