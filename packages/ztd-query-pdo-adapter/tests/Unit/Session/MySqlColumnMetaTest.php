<?php

declare(strict_types=1);

namespace Tests\Unit\Session;

use PDO;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Tests\Fake\ColumnMetas;
use ZtdQuery\Adapter\Pdo\Driver\PdoConnection;
use ZtdQuery\Adapter\Pdo\Session\ErrorReporting;
use ZtdQuery\Adapter\Pdo\Session\MySqlColumnMeta;
use ZtdQuery\Config\ZtdConfig;
use ZtdQuery\Platform\Sqlite\SqlitePlatform;
use ZtdQuery\QueryExecutor;
use ZtdQuery\Rewrite\QueryKind;
use ZtdQuery\Rewrite\RewritePlan;
use ZtdQuery\Schema\ResultColumnOrigin;

#[CoversClass(MySqlColumnMeta::class)]
#[UsesClass(PdoConnection::class)]
#[UsesClass(ErrorReporting::class)]
#[Small]
final class MySqlColumnMetaTest extends TestCase
{
    public function testDescribeReportsWhatTheDriverReportsForTheTableColumnARowIsReadFrom(): void
    {
        $plan = new RewritePlan('SELECT id, name FROM meta', QueryKind::READ, resultColumns: [new ResultColumnOrigin('test', 'meta', 'id'), new ResultColumnOrigin('test', 'meta', 'name')]);
        $meta = new MySqlColumnMeta(ColumnMetas::session(), 4);

        self::assertSame(
            ['native_type' => 'LONG', 'pdo_type' => PDO::PARAM_INT, 'flags' => ['not_null', 'primary_key'], 'table' => 'meta', 'name' => 'id', 'len' => 11, 'precision' => 0],
            $meta->describe(['native_type' => 'LONGLONG', 'pdo_type' => PDO::PARAM_INT, 'flags' => ['not_null'], 'table' => 'meta', 'name' => 'id', 'len' => 21, 'precision' => 0], $plan, 0, 2),
        );
        self::assertSame(
            ['native_type' => 'VAR_STRING', 'pdo_type' => PDO::PARAM_STR, 'flags' => ['not_null'], 'table' => 'meta', 'name' => 'name', 'len' => 200, 'precision' => 0],
            $meta->describe(['native_type' => 'VAR_STRING', 'pdo_type' => PDO::PARAM_STR, 'flags' => [], 'table' => 'meta', 'name' => 'name', 'len' => 4, 'precision' => 0], $plan, 1, 2),
        );
    }

    public function testDescribeNamesTheTypeFirstWhenTheDriverReportedNone(): void
    {
        $plan = new RewritePlan('SELECT active FROM meta', QueryKind::READ, resultColumns: [new ResultColumnOrigin('test', 'meta', 'active')]);

        self::assertSame(
            ['native_type' => 'TINY', 'pdo_type' => PDO::PARAM_INT, 'flags' => [], 'name' => 'active', 'len' => 1, 'precision' => 0],
            (new MySqlColumnMeta(ColumnMetas::session(), 4))->describe(['pdo_type' => PDO::PARAM_STR, 'flags' => [], 'name' => 'active', 'len' => 21, 'precision' => 0], $plan, 0, 1),
        );
    }

    /**
     * @return iterable<string, array{RewritePlan|null, int}>
     */
    public static function providerUndescribedColumns(): iterable
    {
        yield 'a computed column' => [new RewritePlan('SELECT COUNT(*) FROM meta', QueryKind::READ, resultColumns: [null]), 1];
        yield 'a column of a table the session does not know' => [new RewritePlan('SELECT id FROM other', QueryKind::READ, resultColumns: [new ResultColumnOrigin('test', 'other', 'id')]), 1];
        yield 'a result of another number of columns' => [new RewritePlan('SELECT id FROM meta', QueryKind::READ, resultColumns: [new ResultColumnOrigin('test', 'meta', 'id')]), 2];
        yield 'a read ZTD did not rewrite' => [null, 1];
    }

    #[DataProvider('providerUndescribedColumns')]
    public function testDescribeLeavesWhatTheDriverReportsForAColumnZtdDoesNotDescribe(?RewritePlan $plan, int $columnCount): void
    {
        $driver = ['native_type' => 'LONGLONG', 'pdo_type' => PDO::PARAM_INT, 'flags' => ['not_null'], 'table' => 'meta', 'name' => 'id', 'len' => 21, 'precision' => 0];

        self::assertSame($driver, (new MySqlColumnMeta(ColumnMetas::session(), 4))->describe($driver, $plan, 0, $columnCount));
    }

    public function testDescribeLeavesACharacterColumnWhenTheResultCharacterSetIsNotKnown(): void
    {
        $plan = new RewritePlan('SELECT id, name FROM meta', QueryKind::READ, resultColumns: [new ResultColumnOrigin('test', 'meta', 'id'), new ResultColumnOrigin('test', 'meta', 'name')]);
        $meta = new MySqlColumnMeta(ColumnMetas::session(), null);
        $name = ['native_type' => 'VAR_STRING', 'pdo_type' => PDO::PARAM_STR, 'flags' => [], 'table' => 'meta', 'name' => 'name', 'len' => 4, 'precision' => 0];

        self::assertSame($name, $meta->describe($name, $plan, 1, 2));
        self::assertSame('LONG', $meta->describe(['native_type' => 'LONGLONG', 'pdo_type' => PDO::PARAM_INT, 'flags' => ['not_null'], 'table' => 'meta', 'name' => 'id', 'len' => 21, 'precision' => 0], $plan, 0, 2)['native_type'] ?? null);
    }

    public function testForConnectionAnswersNullForAConnectionNotToMySql(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $executor = new QueryExecutor(new PdoConnection($pdo), new SqlitePlatform(), ZtdConfig::default());

        self::assertNull(MySqlColumnMeta::forConnection($pdo, $executor, new ErrorReporting($pdo, $executor)));
    }
}
