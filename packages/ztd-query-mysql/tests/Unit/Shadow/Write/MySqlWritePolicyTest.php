<?php

declare(strict_types=1);

namespace Tests\Unit\Shadow\Write;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use ZtdQuery\Exception\NotNullViolationException;
use ZtdQuery\Platform\MySql\Shadow\Write\MySqlRowCounting;
use ZtdQuery\Platform\MySql\Shadow\Write\MySqlWritePolicy;
use ZtdQuery\Schema\Key\CandidateKeySet;
use ZtdQuery\Schema\Key\ForeignKeyDefinition;
use ZtdQuery\Schema\TableDefinition;
use ZtdQuery\Schema\TableDefinitionRegistry;
use ZtdQuery\Shadow\Mutation\RowConstraints;
use ZtdQuery\Shadow\Row\RowMatch;
use ZtdQuery\Shadow\Write\NotNullRequirement;
use ZtdQuery\Shadow\Write\ProposedRow;
use ZtdQuery\Shadow\Write\WritePolicy;

#[CoversClass(MySqlWritePolicy::class)]
#[UsesClass(MySqlRowCounting::class)]
#[UsesClass(CandidateKeySet::class)]
#[UsesClass(ForeignKeyDefinition::class)]
#[UsesClass(TableDefinition::class)]
#[UsesClass(TableDefinitionRegistry::class)]
#[UsesClass(RowConstraints::class)]
#[UsesClass(RowMatch::class)]
#[UsesClass(NotNullRequirement::class)]
#[UsesClass(ProposedRow::class)]
#[UsesClass(WritePolicy::class)]
#[UsesClass(NotNullViolationException::class)]
final class MySqlWritePolicyTest extends TestCase
{
    public function testOfRefusesANullInANotNullColumnAndCountsAsMySqlDoes(): void
    {
        $definition = new TableDefinition(['id', 'name'], [], ['id'], ['id', 'name'], []);
        $policy = (new MySqlWritePolicy(new TableDefinitionRegistry()))->of('t', $definition, 'SQL', false);
        self::assertNotNull($policy);

        self::assertInstanceOf(NotNullViolationException::class, $policy->refusal(new ProposedRow(['id' => 1, 'name' => null])));
        self::assertInstanceOf(MySqlRowCounting::class, $policy->counting());
    }

    public function testOfRequiresNothingWithIgnore(): void
    {
        $definition = new TableDefinition(['id', 'name'], [], ['id'], ['id', 'name'], []);
        $policy = (new MySqlWritePolicy(new TableDefinitionRegistry()))->of('t', $definition, 'SQL', true);

        self::assertNull($policy?->refusal(new ProposedRow(['id' => 1, 'name' => null])));
    }

    public function testOfIsNullForATableTheSessionDoesNotKnow(): void
    {
        self::assertNull((new MySqlWritePolicy(new TableDefinitionRegistry()))->of('t', null, 'SQL', false));
    }

    public function testReferencedFindsAForeignKeyOfAnyTableThatReferencesTheTable(): void
    {
        $registry = new TableDefinitionRegistry();
        $registry->register('parent', new TableDefinition(['id'], [], ['id'], ['id'], []));
        $registry->register('child', new TableDefinition(['pid'], [], [], [], [], foreignKeys: ['fk' => new ForeignKeyDefinition(['pid'], 'Parent', ['id'])]));
        $policy = new MySqlWritePolicy($registry);

        self::assertSame([true, false], [$policy->referenced('parent'), $policy->referenced('child')]);
    }
}
