<?php

declare(strict_types=1);

namespace Tests\Unit\Behavior;

use Fuzz\Target\BehaviorTarget;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Medium;
use PHPUnit\Framework\TestCase;

/**
 * Replays fuzz findings through the fuzz oracle: native SQLite and the ZTD session
 * must agree on rows, affected counts, rejections and the tables left behind.
 *
 * @requires extension pdo_sqlite
 */
#[CoversNothing]
#[Medium]
final class NativeParityTest extends TestCase
{
    /**
     * @return iterable<string, array{string}>
     */
    public static function provideFuzzFindings(): iterable
    {
        // #460: a standalone VALUES statement is a query.
        yield 'standalone VALUES with an unbound parameter' => ['VALUES ( ?1 )'];
        yield 'standalone VALUES with literals' => ["VALUES ( 1 , 'a' ) , ( 2 , NULL )"];
        yield 'standalone VALUES reading an unknown column' => ['VALUES ( id )'];
        yield 'compound VALUES' => ['VALUES ( label ) UNION VALUES ( label )'];
        yield 'VALUES after a common table expression' => ['WITH name AS ( VALUES ( id ) ) VALUES ( label )'];
        yield 'VALUES after a duplicate common table expression' => ['WITH name AS ( VALUES ( 1 ) ) , name AS ( VALUES ( 2 ) ) VALUES ( 3 )'];

        // UPDATE assigning a column the table does not have.
        yield 'UPDATE of an unknown column' => ['UPDATE items SET name = label'];
        yield 'UPDATE OR IGNORE of an unknown column' => ['UPDATE OR IGNORE items SET name = id'];
        yield 'UPDATE of an unknown quoted column' => ['UPDATE items SET "a" = value'];
        yield 'UPDATE of an unknown column after a common table expression' => ['WITH RECURSIVE name AS ( VALUES ( id ) ) UPDATE items SET name = id'];

        // INSERT and REPLACE whose values read a column: SQLite reports the column first.
        yield 'REPLACE reading an unknown column' => ['REPLACE INTO items VALUES ( id )'];
        yield 'INSERT reading an unknown column' => ['INSERT INTO items VALUES ( label )'];
        yield 'INSERT OR REPLACE reading an unknown column' => ['INSERT OR REPLACE INTO items VALUES ( value )'];
        yield 'REPLACE after a common table expression' => ['WITH name AS ( VALUES ( value ) ) REPLACE INTO items VALUES ( id )'];
        yield 'REPLACE after a duplicate common table expression' => ['WITH name AS ( VALUES ( id ) ) , name AS ( VALUES ( value ) ) REPLACE INTO items VALUES ( id )'];

        // A trigger body holds statements of its own; it is one statement.
        yield 'CREATE TRIGGER with a body' => ["CREATE TRIGGER 'text' DELETE ON 'text' WHEN ?1 BEGIN DELETE FROM 'text' ; END"];
    }

    #[DataProvider('provideFuzzFindings')]
    public function testZtdAgreesWithNativeSqlite(string $sql): void
    {
        $scratch = sys_get_temp_dir() . '/ztd-sqlite-parity-' . getmypid();
        if (!is_dir($scratch)) {
            self::assertTrue(mkdir($scratch, 0777, true));
        }

        (new BehaviorTarget($scratch))->verify($sql, '');

        $this->addToAssertionCount(1);
    }
}
