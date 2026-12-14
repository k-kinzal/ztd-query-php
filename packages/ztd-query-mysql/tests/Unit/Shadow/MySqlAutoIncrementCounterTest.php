<?php

declare(strict_types=1);

namespace Tests\Unit\Shadow;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use ZtdQuery\Platform\MySql\Shadow\MySqlAutoIncrementCounter;
use ZtdQuery\Shadow\Row\GeneratedKeys;

#[CoversClass(MySqlAutoIncrementCounter::class)]
#[UsesClass(GeneratedKeys::class)]
final class MySqlAutoIncrementCounterTest extends TestCase
{
    /**
     * @param list<array{int, bool}> $keys
     */
    #[TestWith([0, [], null])]
    #[TestWith([1, [[7, false]], 8])]
    #[TestWith([2, [[1, true], [2, true]], 3])]
    #[TestWith([2, [[7, false], [8, true]], 10])]
    #[TestWith([2, [[1, false], [2, true]], 4])]
    #[TestWith([2, [[1, true], [7, false]], 8])]
    #[TestWith([3, [[1, true], [5, false], [6, true]], 7])]
    #[TestWith([4, [[1, true], [5, false], [6, true], [7, true]], 8])]
    #[TestWith([0, [[1, true], [2, true], [3, true]], 4])]
    #[TestWith([0, [[3, true], [4, true]], 6])]
    #[TestWith([0, [[1, true], [2, true], [3, true], [4, true], [5, true]], 8])]
    #[TestWith([0, [[7, false], [8, true], [9, true]], 11])]
    #[TestWith([0, [[2, true], [3, true], [30, false]], 31])]
    public function testAfterAnswersTheKeyTheCounterHandsOutNext(int $listed, array $keys, ?int $expected): void
    {
        self::assertSame($expected, (new MySqlAutoIncrementCounter())->after(new GeneratedKeys('t', 'id', $listed, $keys)));
    }

    #[TestWith([0, 0, 1])]
    #[TestWith([0, 3, 3])]
    #[TestWith([1, 3, 2])]
    #[TestWith([3, 0, 8])]
    #[TestWith([16, 0, 65535])]
    #[TestWith([40, 0, 65535])]
    public function testIntervalAnswersHowManyKeysMySqlAsksFor(int $reserved, int $listed, int $expected): void
    {
        self::assertSame($expected, (new MySqlAutoIncrementCounter())->interval($reserved, $listed));
    }

    public function testAfterReservesNoMoreThan65535KeysAtOnce(): void
    {
        $keys = array_map(static fn (int $key): array => [$key, true], range(1, 200000));

        self::assertSame(1 + (1 + 2 + 4 + 8 + 16 + 32 + 64 + 128 + 256 + 512 + 1024 + 2048 + 4096 + 8192 + 16384 + 32768) + 3 * 65535, (new MySqlAutoIncrementCounter())->after(new GeneratedKeys('t', 'id', 0, $keys)));
    }
}
