<?php

declare(strict_types=1);

namespace Tests\Unit\Session;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use ZtdQuery\Adapter\Mysqli\Session\ResultColumns;
use ZtdQuery\Platform\MySql\Schema\MySqlResultField;
use ZtdQuery\Platform\MySql\Schema\MySqlSchemaParser;
use ZtdQuery\Rewrite\QueryKind;
use ZtdQuery\Rewrite\RewritePlan;
use ZtdQuery\Schema\ResultColumnOrigin;
use ZtdQuery\Schema\TableDefinitionRegistry;

#[CoversClass(ResultColumns::class)]
#[UsesClass(MySqlResultField::class)]
#[UsesClass(MySqlSchemaParser::class)]
final class ResultColumnsTest extends TestCase
{
    public function testOfDescribesTheColumnsReadFromSessionTablesAndNotTheOthers(): void
    {
        $tables = new TableDefinitionRegistry();
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE users (id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(10) NOT NULL, shape GEOMETRY)');
        self::assertNotNull($definition);
        $tables->register('users', $definition);
        $plan = new RewritePlan('SELECT 1', QueryKind::READ, resultColumns: [
            new ResultColumnOrigin('shop', 'users', 'id'),
            new ResultColumnOrigin(null, 'users', 'name'),
            null,
            new ResultColumnOrigin('shop', 'users', 'shape'),
            new ResultColumnOrigin('shop', 'orders', 'id'),
        ]);

        $columns = (new ResultColumns())->of($plan, $tables, 3);

        self::assertSame([
            ['type' => 3, 'length' => 11, 'flags' => 49667, 'decimals' => 0, 'charsetnr' => 63, 'orgtable' => 'users', 'db' => 'shop'],
            ['type' => 253, 'length' => 30, 'flags' => 4097, 'decimals' => 0, 'orgtable' => 'users', 'db' => ''],
            null,
            null,
            null,
        ], $columns);
    }
}
