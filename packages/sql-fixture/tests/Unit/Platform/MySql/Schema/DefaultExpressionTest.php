<?php

declare(strict_types=1);

namespace Tests\Unit\Platform\MySql\Schema;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SqlFixture\Platform\MySql\Schema\DefaultExpression as Subject;

#[CoversClass(Subject::class)]
final class DefaultExpressionTest extends TestCase
{
    public function testExtractDefaultReadsTheDefaultTheAnalysisRecorded(): void
    {
        $statement = (new \SqlSemantics\Platform\MySql\Semantics())->analyze('CREATE TABLE users (id INT NOT NULL PRIMARY KEY, amount DECIMAL(8, 2) UNSIGNED DEFAULT 12.5)');
        $column = $statement->declarations()[0]->columns[1];
        self::assertSame(12.5, (new Subject())->extractDefault($column->defaultExpression));
        self::assertNull((new Subject())->extractDefault(null));
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('providerDefaultValues')]
    public function testExtractDefaultDistinguishesLiteralsFromSqlExpressions(string $input, int|float|bool|string|null $expected): void
    {
        self::assertSame($expected, (new Subject())->extractDefault($input));
    }

    /**
     * @return list<array{string, int|float|bool|string|null}>
     */
    public static function providerDefaultValues(): array
    {
        return [
            ["'line\nbreak'", "line\nbreak"],
            ["concat('a','b')", "concat('a','b')"],
            ['-1', -1],
            ['CURRENT_TIMESTAMP', 'CURRENT_TIMESTAMP'],
            ['false', false],
            ['NULL', null],
        ];
    }
}
