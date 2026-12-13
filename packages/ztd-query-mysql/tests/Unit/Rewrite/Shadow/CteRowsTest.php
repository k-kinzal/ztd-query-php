<?php

declare(strict_types=1);

namespace Tests\Unit\Rewrite\Shadow;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use ZtdQuery\Platform\MySql\Rewrite\Shadow\CteRows;

#[\PHPUnit\Framework\Attributes\UsesClass(\ZtdQuery\Platform\MySql\Sql\Value\MySqlCastRenderer::class)]
#[\PHPUnit\Framework\Attributes\UsesClass(\ZtdQuery\Platform\MySql\Rewrite\GeneratedColumn\MySqlGeneratedColumnProjector::class)]
#[\PHPUnit\Framework\Attributes\UsesClass(\ZtdQuery\Platform\MySql\Sql\MySqlIdentifierQuoter::class)]
#[\PHPUnit\Framework\Attributes\UsesClass(\ZtdQuery\Platform\MySql\Sql\Value\MySqlValueRenderer::class)]
#[\PHPUnit\Framework\Attributes\UsesClass(\ZtdQuery\Platform\MySql\Sql\Value\CastTypeResolver::class)]
#[\PHPUnit\Framework\Attributes\UsesClass(\ZtdQuery\Platform\MySql\Sql\Value\ScalarExpression::class)]
#[\PHPUnit\Framework\Attributes\UsesClass(\ZtdQuery\Platform\MySql\Sql\Value\StringCoercion::class)]
#[\PHPUnit\Framework\Attributes\UsesClass(\ZtdQuery\Platform\MySql\Sql\Value\YearColumn::class)]
#[CoversClass(CteRows::class)]
final class CteRowsTest extends TestCase
{
    public function testGenerateCte(): void
    {
        $rows = new CteRows(new \ZtdQuery\Platform\MySql\Sql\Value\MySqlCastRenderer(), new \ZtdQuery\Platform\MySql\Rewrite\GeneratedColumn\MySqlGeneratedColumnProjector(), new \ZtdQuery\Platform\MySql\Sql\MySqlIdentifierQuoter(), new \ZtdQuery\Platform\MySql\Sql\Value\MySqlValueRenderer());
        self::assertSame('`t` AS (SELECT CAST(1 AS SIGNED) AS `id` UNION ALL SELECT NULL AS `id`)', $rows->generateCte('t', [['id' => 1], ['id' => null]], ['id'], [], []));
        self::assertSame('`t` AS (SELECT CAST(1 AS SIGNED) AS `id`)', $rows->generateCte('t', [['id' => 1]], [], [], []));
    }

    public function testGenerateCteJoinsTheRowsOfATableHoldingAYearToAnEmptySelect(): void
    {
        $rows = new CteRows(new \ZtdQuery\Platform\MySql\Sql\Value\MySqlCastRenderer(), new \ZtdQuery\Platform\MySql\Rewrite\GeneratedColumn\MySqlGeneratedColumnProjector(), new \ZtdQuery\Platform\MySql\Sql\MySqlIdentifierQuoter(), new \ZtdQuery\Platform\MySql\Sql\Value\MySqlValueRenderer());
        $types = ['id' => new \ZtdQuery\Schema\ColumnDeclaration(\ZtdQuery\Schema\ColumnTypeFamily::INTEGER, 'INT'), 'y' => new \ZtdQuery\Schema\ColumnDeclaration(\ZtdQuery\Schema\ColumnTypeFamily::INTEGER, 'YEAR')];
        $empty = 'SELECT CAST(NULL AS SIGNED) AS `id`, CAST(NULL AS YEAR) AS `y` FROM DUAL WHERE 0';
        $typed = 'SELECT CAST(NULL AS SIGNED) AS `id`, CAST((SELECT NULL) AS YEAR) AS `y` FROM DUAL WHERE 0';

        self::assertSame('`t` AS (SELECT CAST(\'1\' AS SIGNED) AS `id`, CAST(0 AS YEAR) AS `y` UNION ALL ' . $typed . ')', $rows->generateCte('t', [['id' => 1, 'y' => '0000']], ['id', 'y'], $types, []));
        self::assertSame('`t` AS (' . $empty . ' UNION ALL ' . $typed . ')', $rows->generateCte('t', [], ['id', 'y'], $types, []));
    }

    public function testTyped(): void
    {
        $rows = new CteRows(new \ZtdQuery\Platform\MySql\Sql\Value\MySqlCastRenderer(), new \ZtdQuery\Platform\MySql\Rewrite\GeneratedColumn\MySqlGeneratedColumnProjector(), new \ZtdQuery\Platform\MySql\Sql\MySqlIdentifierQuoter(), new \ZtdQuery\Platform\MySql\Sql\Value\MySqlValueRenderer());
        $year = ['y' => new \ZtdQuery\Schema\ColumnDeclaration(\ZtdQuery\Schema\ColumnTypeFamily::INTEGER, 'year(4)')];

        self::assertSame('SELECT 1 UNION ALL SELECT CAST((SELECT NULL) AS YEAR) AS `y` FROM DUAL WHERE 0', $rows->typed('SELECT 1', ['y'], $year));
        self::assertSame('SELECT 1', $rows->typed('SELECT 1', ['y'], ['y' => new \ZtdQuery\Schema\ColumnDeclaration(\ZtdQuery\Schema\ColumnTypeFamily::INTEGER, 'INT')]));
        self::assertSame('SELECT 1', $rows->typed('SELECT 1', ['y'], []));
    }

    public function testGenerateCteRejectsUnknownEmptyColumns(): void
    {
        $rows = new CteRows(new \ZtdQuery\Platform\MySql\Sql\Value\MySqlCastRenderer(), new \ZtdQuery\Platform\MySql\Rewrite\GeneratedColumn\MySqlGeneratedColumnProjector(), new \ZtdQuery\Platform\MySql\Sql\MySqlIdentifierQuoter(), new \ZtdQuery\Platform\MySql\Sql\Value\MySqlValueRenderer());
        $this->expectException(RuntimeException::class);
        $rows->generateCte('t', [], [], [], []);
    }

    public function testWrapCte(): void
    {
        $rows = new CteRows(new \ZtdQuery\Platform\MySql\Sql\Value\MySqlCastRenderer(), new \ZtdQuery\Platform\MySql\Rewrite\GeneratedColumn\MySqlGeneratedColumnProjector(), new \ZtdQuery\Platform\MySql\Sql\MySqlIdentifierQuoter(), new \ZtdQuery\Platform\MySql\Sql\Value\MySqlValueRenderer());
        self::assertSame('`t` AS (SELECT 1 AS id)', $rows->wrapCte('`t`', 'SELECT 1 AS id', ['id'], []));
    }

    public function testFormatValue(): void
    {
        $rows = new CteRows(new \ZtdQuery\Platform\MySql\Sql\Value\MySqlCastRenderer(), new \ZtdQuery\Platform\MySql\Rewrite\GeneratedColumn\MySqlGeneratedColumnProjector(), new \ZtdQuery\Platform\MySql\Sql\MySqlIdentifierQuoter(), new \ZtdQuery\Platform\MySql\Sql\Value\MySqlValueRenderer());
        $type = new \ZtdQuery\Schema\ColumnDeclaration(\ZtdQuery\Schema\ColumnTypeFamily::STRING, "SET('red','blue')");
        self::assertSame("CAST('red,blue' AS CHAR)", $rows->formatValue('blue,red,blue', $type));
        self::assertSame('NULL', $rows->formatValue(null));
    }

    public function testEmptySelect(): void
    {
        $rows = new CteRows(new \ZtdQuery\Platform\MySql\Sql\Value\MySqlCastRenderer(), new \ZtdQuery\Platform\MySql\Rewrite\GeneratedColumn\MySqlGeneratedColumnProjector(), new \ZtdQuery\Platform\MySql\Sql\MySqlIdentifierQuoter(), new \ZtdQuery\Platform\MySql\Sql\Value\MySqlValueRenderer());
        self::assertSame('SELECT CAST(NULL AS CHAR) AS `name` FROM DUAL WHERE 0', $rows->emptySelect(['name'], []));
    }

    public function testSetValue(): void
    {
        self::assertSame('Red,blue', CteRows::setValue('BLUE,red,blue', " set('Red','green','blue')"));
        self::assertSame('green', CteRows::setValue('green', "SET('Red','green','blue')"));
    }

    public function testSetValueLeavesValuesThatAreNotSetMembers(): void
    {
        self::assertNull(CteRows::setValue('red,purple', "SET('red','blue')"));
        self::assertNull(CteRows::setValue('', "SET('red','blue')"));
        self::assertNull(CteRows::setValue('red', "ENUM('red','blue')"));
        self::assertNull(CteRows::setValue('red', 'VARCHAR(10)'));
    }

}
