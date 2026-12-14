<?php

declare(strict_types=1);

namespace Tests\Unit\Rewrite\Projection;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use ZtdQuery\Platform\MySql\Rewrite\Context\TableContextBuilder;
use ZtdQuery\Platform\MySql\Rewrite\Projection\AutoIncrementKeys;
use ZtdQuery\Platform\MySql\Rewrite\Projection\WriteSelect;
use ZtdQuery\Platform\MySql\Rewrite\Shadow\ShadowRelations;
use ZtdQuery\Platform\MySql\Schema\MySqlSchemaParser;
use ZtdQuery\Platform\MySql\Sql\MySqlIdentifierQuoter;
use ZtdQuery\Rewrite\ShadowIdentityAllocator;
use ZtdQuery\Schema\Key\IdentityGenerationStrategy;

#[CoversClass(AutoIncrementKeys::class)]
#[UsesClass(ShadowIdentityAllocator::class)]
#[UsesClass(WriteSelect::class)]
#[UsesClass(MySqlIdentifierQuoter::class)]
final class AutoIncrementKeysTest extends TestCase
{
    public function testComputedAnswersTheKeyColumnsSomeRowGivesAValueOnlyKnownWhenTheStatementRuns(): void
    {
        $keys = new AutoIncrementKeys(new ShadowIdentityAllocator());
        $strategies = ['id' => IdentityGenerationStrategy::MaxValue];

        self::assertSame([], $keys->computed($strategies, [['id' => 'NULL'], ['id' => '7'], ['name' => "'a'"]]));
        self::assertSame(['id'], $keys->computed($strategies, [['id' => 'NULL'], ['id' => ':__ztd_p1']]));
    }

    public function testSettleLeavesOutAKeyThatGeneratesAndMovesTheCounterPastALiteralKey(): void
    {
        $identities = new ShadowIdentityAllocator();
        $identities->beginProjection();
        $keys = new AutoIncrementKeys($identities);
        $strategies = ['id' => IdentityGenerationStrategy::MaxValue];

        $generated = $keys->settle('t', $strategies, ['id' => 'NULL', 'name' => "'a'"], []);
        $given = $keys->settle('t', $strategies, ['id' => '10'], []);
        $computed = $keys->settle('t', $strategies, ['name' => "'b'"], ['id']);

        self::assertSame([['name' => "'a'"], ['id' => '10'], ['name' => "'b'", 'id' => 'NULL']], [$generated, $given, $computed]);
        self::assertSame(11, $identities->nextValue('t', 'id', IdentityGenerationStrategy::MaxValue, []));
    }

    public function testBeforeAnswersTheLargestKeyBeforeTheStatement(): void
    {
        $keys = new AutoIncrementKeys(new ShadowIdentityAllocator());

        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE t (id INT AUTO_INCREMENT PRIMARY KEY, v INT)');
        self::assertNotNull($definition);
        $relations = new ShadowRelations(['t' => TableContextBuilder::contextFromDefinition($definition, [['id' => 5, 'v' => 1], ['id' => 2, 'v' => 1]])]);

        self::assertSame(['id' => 5], $keys->before($relations, 't', ['id', 'v']));
    }

    public function testSequenceComputesEachGeneratedKeyFromTheRowsBeforeIt(): void
    {
        $keys = new AutoIncrementKeys(new ShadowIdentityAllocator());
        $select = new WriteSelect('SELECT 1 AS `id`, 0 AS `__ztd_row`', ['`c` AS (SELECT 1)']);

        $sequence = $keys->sequence($select, ['id', 'name'], ['id' => 3], ['id' => 'CAST(%s AS SIGNED)']);

        self::assertSame(
            'SELECT CAST(COALESCE(`__ztd_keys_given_id`, `__ztd_keys_none_id` + GREATEST(3, COALESCE(MAX(`__ztd_keys_given_id` - `__ztd_keys_none_id`) OVER (ORDER BY `__ztd_row` ROWS BETWEEN UNBOUNDED PRECEDING AND 1 PRECEDING), 3))) AS SIGNED) AS `id`, `name` AS `name`'
            . ' FROM (SELECT `__ztd_keys_rows`.*, NULLIF(`id`, 0) AS `__ztd_keys_given_id`, SUM(NULLIF(`id`, 0) IS NULL) OVER (ORDER BY `__ztd_row`) AS `__ztd_keys_none_id`'
            . ' FROM (SELECT 1 AS `id`, 0 AS `__ztd_row`) AS `__ztd_keys_rows`) AS `__ztd_keys` ORDER BY `__ztd_row`',
            $sequence->select,
        );
        self::assertSame(['`c` AS (SELECT 1)'], $sequence->ctes);
        self::assertSame($select, $keys->sequence($select, ['id'], [], []));
    }

    public function testSequenceMarksTheRowsWhoseKeyOfTheMarkedColumnIsGenerated(): void
    {
        $keys = new AutoIncrementKeys(new ShadowIdentityAllocator());
        $select = new WriteSelect('SELECT 1 AS `id`, 0 AS `__ztd_generated`, 0 AS `__ztd_row`');

        $computed = $keys->sequence($select, ['id'], ['id' => 0], [], 'id')->select;
        $passed = $keys->sequence($select, ['id', 'v'], ['v' => 0], [], 'id')->select;

        self::assertStringStartsWith('SELECT COALESCE(`__ztd_keys_given_id`, ', $computed);
        self::assertStringContainsString(' AS `id`, (`__ztd_keys_given_id` IS NULL) AS `__ztd_generated` FROM (', $computed);
        self::assertStringStartsWith('SELECT `id` AS `id`, COALESCE(`__ztd_keys_given_v`, ', $passed);
        self::assertStringContainsString(' AS `v`, `__ztd_generated` AS `__ztd_generated` FROM (', $passed);
    }

    public function testMarkedAnswersTheAutoIncrementColumnOfATable(): void
    {
        $keys = new AutoIncrementKeys(new ShadowIdentityAllocator());
        $parser = new MySqlSchemaParser();
        $numbered = $parser->parse('CREATE TABLE t (id INT AUTO_INCREMENT PRIMARY KEY, v INT)');
        $keyed = $parser->parse('CREATE TABLE k (id INT PRIMARY KEY)');
        self::assertNotNull($numbered);
        self::assertNotNull($keyed);
        $relations = new ShadowRelations(['t' => TableContextBuilder::contextFromDefinition($numbered, []), 'k' => TableContextBuilder::contextFromDefinition($keyed, [])]);

        self::assertSame(['id', null, null], [$keys->marked($relations, 't'), $keys->marked($relations, 'k'), $keys->marked($relations, 'missing')]);
    }

    public function testMarkerSelectsWhetherARowsKeyWasGenerated(): void
    {
        self::assertSame('1 AS `__ztd_generated`', (new AutoIncrementKeys(new ShadowIdentityAllocator()))->marker('1'));
    }

    public function testMarkingTellsWhetherTheRowsKeyWasGeneratedWhereTheTableHasAnAutoIncrementColumn(): void
    {
        $keys = new AutoIncrementKeys(new ShadowIdentityAllocator());

        self::assertSame(
            [['1 AS `__ztd_generated`'], ['0 AS `__ztd_generated`'], []],
            [$keys->marking('id', ['id' => 4]), $keys->marking('id', []), $keys->marking(null, ['id' => 4])],
        );
    }

    public function testSequenceKeepsAGivenZeroUnderNoAutoValueOnZero(): void
    {
        $keys = new AutoIncrementKeys(new ShadowIdentityAllocator(), false);

        self::assertStringContainsString('SUM(`id` IS NULL)', $keys->sequence(new WriteSelect('SELECT 0 AS `id`'), ['id'], ['id' => 0], [])->select);
    }

    public function testDefaultedGivesAnAutoIncrementColumnZeroOnlyUnderNoAutoValueOnZero(): void
    {
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE t (id INT AUTO_INCREMENT PRIMARY KEY, v INT)');
        self::assertNotNull($definition);
        $relations = new ShadowRelations(['t' => TableContextBuilder::contextFromDefinition($definition, [])]);
        $kept = new AutoIncrementKeys(new ShadowIdentityAllocator(), false);

        self::assertSame(['0', null, null], [$kept->defaulted($relations, 't', 'id'), $kept->defaulted($relations, 't', 'v'), (new AutoIncrementKeys(new ShadowIdentityAllocator()))->defaulted($relations, 't', 'id')]);
    }

    #[TestWith(['NULL', true, true])]
    #[TestWith([' null ', true, true])]
    #[TestWith(['0', true, true])]
    #[TestWith(['0', false, false])]
    #[TestWith(['7', true, false])]
    #[TestWith([':__ztd_p1', true, false])]
    public function testGeneratesAnswersWhetherAValueGeneratesAKey(string $expression, bool $zeroGenerates, bool $expected): void
    {
        self::assertSame($expected, (new AutoIncrementKeys(new ShadowIdentityAllocator(), $zeroGenerates))->generates($expression));
    }

    #[TestWith(['7', 7])]
    #[TestWith(['-3', -3])]
    #[TestWith(['+0', 0])]
    #[TestWith(['1.5', null])]
    #[TestWith(['99999999999999999999', null])]
    #[TestWith(['NULL', null])]
    public function testLiteralAnswersTheIntegerALiteralStandsFor(string $expression, ?int $expected): void
    {
        self::assertSame($expected, (new AutoIncrementKeys(new ShadowIdentityAllocator()))->literal($expression));
    }
}
