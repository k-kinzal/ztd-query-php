<?php

declare(strict_types=1);

namespace Tests\Fake\Conformance;

/**
 * Enumerates every write of the space the NOT NULL and default rules of MySQL depend on.
 *
 * The dimensions are the statement form, the column under test (NOT NULL with or without a default), what each of
 * one or two rows gives it (a value, NULL or `DEFAULT`, or the statement leaves it out), the `sql_mode` (strict or
 * not) and, for forms a key collision changes, whether the table already holds the row with id 1. Every combination
 * is generated, so a rule that differs by row, by form or by mode is met by some case.
 */
final class WriteSpace
{
    /**
     * @return iterable<string, array{WriteCase}>
     */
    public static function cases(): iterable
    {
        foreach (WriteForm::cases() as $form) {
            foreach (['n', 'd'] as $column) {
                foreach (['STRICT_TRANS_TABLES', ''] as $sqlMode) {
                    foreach ($form->collides() ? [false, true] : [false] as $existing) {
                        foreach (self::rowCounts($form) as $rows) {
                            foreach (self::cellLists($form, $rows) as $cells) {
                                $case = new WriteCase($form, $column, $cells, $rows, $sqlMode, $existing);
                                yield $case->name() => [$case];
                            }
                        }
                    }
                }
            }
        }
    }

    /**
     * @return list<int>
     */
    public static function rowCounts(WriteForm $form): array
    {
        return $form->writesOneRow() ? [1] : [1, 2];
    }

    /**
     * Returns every list of what the rows give the column under test, and null for leaving it out.
     *
     * @return list<list<CellChoice>|null>
     */
    public static function cellLists(WriteForm $form, int $rows): array
    {
        $choices = $form->selects() ? [CellChoice::Value, CellChoice::Null] : CellChoice::cases();
        $lists = [[]];
        for ($row = 0; $row < $rows; $row++) {
            $next = [];
            foreach ($lists as $list) {
                foreach ($choices as $choice) {
                    $next[] = [...$list, $choice];
                }
            }
            $lists = $next;
        }

        return [...$lists, null];
    }
}
