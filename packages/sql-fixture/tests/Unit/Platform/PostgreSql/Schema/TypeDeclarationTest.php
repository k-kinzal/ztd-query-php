<?php

declare(strict_types=1);

namespace Tests\Unit\Platform\PostgreSql\Schema;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SqlFixture\Platform\PostgreSql\Schema\TypeDeclaration as Subject;
use SqlSemantics\Platform\PostgreSql\Semantics;

#[CoversClass(Subject::class)]
#[\PHPUnit\Framework\Attributes\UsesClass(\SqlFixture\Schema\TypeShape::class)]
final class TypeDeclarationTest extends TestCase
{
    /**
     * @return array<string, array{string, string, ?int, ?int, ?int}>
     */
    public static function providerTypes(): array
    {
        return [
            'varchar' => ['varchar(10)', 'VARCHAR', 10, null, null],
            'numeric with scale' => ['NUMERIC(8, 2)', 'NUMERIC', null, 8, 2],
            'numeric without scale' => ['numeric(5)', 'NUMERIC', null, 5, 0],
            'decimal synonym' => ['dec(5)', 'DEC', null, 5, 0],
            'double precision' => ['double precision', 'DOUBLE PRECISION', null, null, null],
            'time zone' => ['time(3) without time zone', 'TIME WITHOUT TIME ZONE', 3, null, null],
            'interval fields' => ['interval year to month', 'INTERVAL', null, null, null],
            'array bounds' => ['text[][]', 'TEXT_ARRAY', null, null, null],
            'array keyword' => ['integer ARRAY', 'INTEGER_ARRAY', null, null, null],
            'qualified name' => ['public.my_domain', 'PUBLIC.MY_DOMAIN', null, null, null],
            'bigserial' => ['bigserial', 'BIGINT', null, null, null],
        ];
    }

    #[DataProvider('providerTypes')]
    public function testParseReadsTheTypeWithoutItsModifiers(string $type, string $name, ?int $length, ?int $precision, ?int $scale): void
    {
        $statement = (new Semantics())->analyze("CREATE TABLE t (c {$type})");
        $shape = (new Subject())->parse($statement->tree()->find('Typename')[0], $statement->declarations()[0]->columns[0]->type);

        self::assertSame([$name, $length, $precision, $scale], [$shape->type, $shape->length, $shape->precision, $shape->scale]);
    }

    public function testParseMarksASerialTypeAsAutoIncremented(): void
    {
        $statement = (new Semantics())->analyze('CREATE TABLE t (a smallserial, b smallint)');
        $columns = $statement->declarations()[0]->columns;
        $types = $statement->tree()->find('Typename');

        self::assertTrue((new Subject())->parse($types[0], $columns[0]->type)->autoIncrement);
        self::assertFalse((new Subject())->parse($types[1], $columns[1]->type)->autoIncrement);
    }

    public function testNameLeavesOutModifiersAndIntervalFields(): void
    {
        $types = (new Semantics())->analyze('CREATE TABLE t (a numeric(10, 2), b interval hour to minute, c pg_catalog.int4)')->tree()->find('Typename');

        self::assertSame(['NUMERIC', 'INTERVAL', 'PG_CATALOG.INT4'], [(new Subject())->name($types[0]), (new Subject())->name($types[1]), (new Subject())->name($types[2])]);
    }

    public function testIsArrayRecognizesBoundsAndTheArrayKeyword(): void
    {
        $types = (new Semantics())->analyze('CREATE TABLE t (a int[], b int ARRAY, c int)')->tree()->find('Typename');

        self::assertSame([true, true, false], [(new Subject())->isArray($types[0]), (new Subject())->isArray($types[1]), (new Subject())->isArray($types[2])]);
    }

    public function testTokensLeaveOutIntervalFields(): void
    {
        $type = (new Semantics())->analyze('CREATE TABLE t (a interval day to second)')->tree()->find('Typename')[0];

        self::assertSame(['INTERVAL'], array_map(static fn ($token): string => $token->name, (new Subject())->tokens($type)));
    }
}
