<?php

declare(strict_types=1);

namespace Tests\Unit\Platform\Sqlite\Schema;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SqlFixture\Platform\Sqlite\Schema\TypeDeclaration as Subject;
use SqlSemantics\Platform\Sqlite\Semantics;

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
            'length before a constraint' => ['varchar(10) NOT NULL', 'VARCHAR', 10, null, null],
            'precision and scale' => ['NUMERIC(8, 2)', 'NUMERIC', null, 8, 2],
            'constraint is not a type parameter' => ['INTEGER CHECK (c IN (1, 2))', 'INTEGER', null, null, null],
            'several words' => ['unsigned big int', 'UNSIGNED BIG INT', null, null, null],
            'several words with a length' => ['native character(70)', 'NATIVE CHARACTER', 70, null, null],
            'generated column type' => ['INT GENERATED ALWAYS AS (1)', 'INT', null, null, null],
            'quoted' => ['"my type"', 'MY TYPE', null, null, null],
            'quoted with a length SQLite does not record' => ["'text' (5)", 'TEXT', null, null, null],
            'quoted string before other words' => ['"x" "real"', 'X', null, null, null],
            'quoted word after a name' => ["x 'y' (1)", "X 'Y'", 1, null, null],
            'no type' => ['', 'BLOB', null, null, null],
        ];
    }

    #[DataProvider('providerTypes')]
    public function testParseReadsTheTypeSqliteRecords(string $type, string $name, ?int $length, ?int $precision, ?int $scale): void
    {
        $statement = (new Semantics())->analyze("CREATE TABLE t (c {$type})");
        $shape = (new Subject())->parse($statement->tree()->find('columnname')[0], $statement->declarations()[0]->columns[0]->type);

        self::assertSame([$name, $length, $precision, $scale], [$shape->type, $shape->length, $shape->precision, $shape->scale]);
    }

    public function testNameUsesTheRecordedTypeUnlessWordsPrecedeParentheses(): void
    {
        $statement = (new Semantics())->analyze('CREATE TABLE t (a INT GENERATED ALWAYS AS (1), b "my type"(5), c)');
        $definitions = $statement->tree()->find('columnname');
        $columns = $statement->declarations()[0]->columns;

        self::assertSame(['INT', 'MY TYPE', 'BLOB'], [
            (new Subject())->name($definitions[0], $columns[0]->type),
            (new Subject())->name($definitions[1], $columns[1]->type),
            (new Subject())->name($definitions[2], $columns[2]->type),
        ]);
    }
}
