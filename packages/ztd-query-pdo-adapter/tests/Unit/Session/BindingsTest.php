<?php

declare(strict_types=1);

namespace Tests\Unit\Session;

use PDO;
use PDOStatement;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use ZtdQuery\Adapter\Pdo\Session\Bindings;
use ZtdQuery\Platform\Postgres\Connection\Parameter\PgSqlPdoParameterBindingCompiler;

#[CoversClass(Bindings::class)]
#[UsesClass(PgSqlPdoParameterBindingCompiler::class)]
final class BindingsTest extends TestCase
{
    public function testApplyReplaysLatestValuesAndNativeFetchOptions(): void
    {
        $native = new PDO('sqlite::memory:');
        $bindings = new Bindings();
        $bindings->parameter(1, static fn (PDOStatement $statement): bool => $statement->bindValue(1, 7, PDO::PARAM_INT));
        $bindings->parameter(1, static fn (PDOStatement $statement): bool => $statement->bindValue(1, 9, PDO::PARAM_INT));
        $bindings->fetch(static fn (PDOStatement $statement): bool => $statement->setFetchMode(PDO::FETCH_COLUMN, 1));
        $statement = $native->prepare('SELECT 1, ?');
        $bindings->apply($statement);
        self::assertTrue($statement->execute());
        self::assertSame(9, $statement->fetch());
    }

    public function testParameterReferencesKeepTheirCurrentValueAcrossStatements(): void
    {
        $native = new PDO('sqlite::memory:');
        $bindings = new Bindings();
        $value = 4;
        $bindings->parameter(':value', static function (PDOStatement $statement) use (&$value): bool {
            return $statement->bindParam(':value', $value, PDO::PARAM_INT);
        });
        $first = $native->prepare('SELECT :value');
        $bindings->apply($first);
        self::assertTrue($first->execute());
        self::assertSame(4, $first->fetchColumn());
        $value = 8;
        $second = $native->prepare('SELECT :value');
        $bindings->apply($second);
        self::assertTrue($second->execute());
        self::assertSame(8, $second->fetchColumn());
    }

    public function testFetchDefaultsLeaveNativeDefaultsIntact(): void
    {
        $statement = (new PDO('sqlite::memory:'))->prepare('SELECT 3 AS value');
        (new Bindings())->apply($statement);
        self::assertTrue($statement->execute());
        self::assertSame(['value' => 3, 0 => 3], $statement->fetch());
    }

    public function testApplyBindsAValueBoundByPositionUnderEachNameWrittenForItsPosition(): void
    {
        $native = new PDO('sqlite::memory:', null, null, [PDO::ATTR_EMULATE_PREPARES => true]);
        $bindings = new Bindings();
        $bindings->parameter(1, static fn (PDOStatement $statement, int|string $placeholder): bool => $statement->bindValue($placeholder, 7, PDO::PARAM_INT));
        $bindings->parameter(':other', static fn (PDOStatement $statement, int|string $placeholder): bool => $statement->bindValue($placeholder, 'x'));
        $statement = $native->prepare('SELECT :__ztd_pdo_1, :__ztd_pdo_1 + 1, :other');
        $bindings->apply($statement, [1 => [':__ztd_pdo_1']]);
        self::assertTrue($statement->execute());
        self::assertSame([7, 8, 'x'], $statement->fetch(PDO::FETCH_NUM));
    }

    public function testPlaceholdersReadsTheNamesACompilerWritesForEachPosition(): void
    {
        $bindings = new Bindings();
        $bindings->parameter(1, static fn (PDOStatement $statement): bool => true);
        $bindings->parameter(2, static fn (PDOStatement $statement): bool => true);
        $bindings->parameter(':name', static fn (PDOStatement $statement): bool => true);

        self::assertSame(
            [2 => [':__ztd_pdo_2'], 1 => [':__ztd_pdo_1']],
            $bindings->placeholders(new PgSqlPdoParameterBindingCompiler(), 'SELECT $2, $1, $2'),
        );
        self::assertSame([], $bindings->placeholders(null, 'SELECT $1'));
        self::assertSame([], (new Bindings())->placeholders(new PgSqlPdoParameterBindingCompiler(), 'SELECT $1'));
    }
}
