<?php

declare(strict_types=1);

namespace Tests\Unit\Shadow;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use ZtdQuery\Platform\MySql\Shadow\MySqlInsertId;
use ZtdQuery\Schema\Key\IdentityGenerationStrategy;
use ZtdQuery\Schema\TableDefinition;
use ZtdQuery\Shadow\Mutation\MutationImpact;
use ZtdQuery\Shadow\Mutation\Row\InsertMutation;
use ZtdQuery\Shadow\Mutation\Row\UpdateMutation;
use ZtdQuery\Shadow\Mutation\ShadowMutation;

#[CoversClass(MySqlInsertId::class)]
#[UsesClass(MutationImpact::class)]
#[UsesClass(TableDefinition::class)]
#[UsesClass(InsertMutation::class)]
#[UsesClass(UpdateMutation::class)]
#[UsesClass(\ZtdQuery\Schema\RowSet::class)]
#[UsesClass(\ZtdQuery\Shadow\Row\RowMultiset::class)]
#[UsesClass(\ZtdQuery\Shadow\Mutation\MutationRowIdentity::class)]
#[UsesClass(\ZtdQuery\Shadow\Row\RowMatch::class)]
final class MySqlInsertIdTest extends TestCase
{
    /**
     * @return iterable<string, array{string, int|null, ShadowMutation, list<array<string, mixed>>, list<array<string, mixed>>, bool}>
     */
    public static function providerStatements(): iterable
    {
        $insert = new InsertMutation('t');
        yield 'the first of several generated keys' => ['2', 2, $insert, [['id' => 1]], [['id' => 1], ['id' => 2], ['id' => 3]], true];
        yield 'the last explicit key' => ['11', null, $insert, [['id' => 1]], [['id' => 1], ['id' => 10], ['id' => 11]], true];
        yield 'an insert that skipped every row' => ['0', 2, $insert, [['id' => 1]], [['id' => 1]], true];
        yield 'an UPDATE' => ['0', null, new UpdateMutation('t', ['id']), [['id' => 1]], [['id' => 1]], true];
        yield 'a table without AUTO_INCREMENT' => ['0', null, $insert, [], [['id' => 5]], false];
    }

    /**
     * @param list<array<string, mixed>> $before
     * @param list<array<string, mixed>> $after
     */
    #[DataProvider('providerStatements')]
    public function testOfAnswersWhatMySqlReports(string $expected, ?int $generatedKey, ShadowMutation $mutation, array $before, array $after, bool $numbered): void
    {
        $strategies = $numbered ? ['id' => IdentityGenerationStrategy::Sequence] : [];
        $table = new TableDefinition(['id'], [], ['id'], [], [], identityStrategies: $strategies);

        self::assertSame($expected, (new MySqlInsertId())->of($generatedKey, new MutationImpact($mutation, $before, [], $after), $table));
    }

    public function testOfAnswersZeroForATableItDoesNotKnow(): void
    {
        self::assertSame('0', (new MySqlInsertId())->of(1, new MutationImpact(new InsertMutation('t'), [], [], [['id' => 1]]), null));
    }
}
