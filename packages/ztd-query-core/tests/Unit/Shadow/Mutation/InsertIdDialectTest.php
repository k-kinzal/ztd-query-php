<?php

declare(strict_types=1);

namespace Tests\Unit\Shadow\Mutation;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use Tests\Fake\FakeSqlRewriter;
use Tests\Fake\InsertIdRewriter;
use ZtdQuery\Schema\Key\IdentityGenerationStrategy;
use ZtdQuery\Schema\TableDefinition;
use ZtdQuery\Schema\TableDefinitionRegistry;
use ZtdQuery\Shadow\Mutation\MutationImpact;
use ZtdQuery\Shadow\Mutation\Row\InsertMutation;
use ZtdQuery\Shadow\ShadowStore;

#[CoversNothing]
final class InsertIdDialectTest extends TestCase
{
    public function testInsertIdOfAnswersWhatTheDialectReportsForTheStatement(): void
    {
        $dialect = new InsertIdRewriter(new FakeSqlRewriter(new ShadowStore(), new TableDefinitionRegistry()));
        $table = new TableDefinition(['id'], [], ['id'], [], [], identityStrategies: ['id' => IdentityGenerationStrategy::Sequence]);
        $impact = new MutationImpact(new InsertMutation('t'), [], [], [['id' => 4], ['id' => 5]]);

        self::assertSame('4:2:id', $dialect->insertIdOf(4, $impact, $table));
    }

    public function testInsertIdOfIsAskedEvenWhereTheTableIsNotKnown(): void
    {
        $dialect = new InsertIdRewriter(new FakeSqlRewriter(new ShadowStore(), new TableDefinitionRegistry()));

        self::assertSame('unknown', $dialect->insertIdOf(null, new MutationImpact(new InsertMutation('t'), [], [], []), null));
    }
}
