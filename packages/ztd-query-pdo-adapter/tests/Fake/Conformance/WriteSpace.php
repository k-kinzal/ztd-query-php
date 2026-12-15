<?php

declare(strict_types=1);

namespace Tests\Fake\Conformance;

/**
 * Enumerates every write of the space the NOT NULL and default rules of a database depend on.
 *
 * The dimensions are the statement form, the column under test (NOT NULL with or without a default), what each of
 * one or two rows gives it (a value, NULL or `DEFAULT`, or the statement leaves it out), the session mode (MySQL's
 * `sql_mode`, strict or not) and, for forms a key collision changes, whether the table already holds the row with
 * id 1. Every combination is generated, so a rule that differs by row, by form or by mode is met by some case.
 */
final class WriteSpace
{
    /**
     * @param list<WriteForm> $forms The forms of the database
     * @param list<string|null> $modes The session modes of the database, or `[null]` where it has none
     *
     * @return iterable<string, array{WriteCase}>
     */
    public static function cases(array $forms, array $modes = [null]): iterable
    {
        foreach ($forms as $form) {
            foreach (['n', 'd'] as $column) {
                foreach ($modes as $mode) {
                    foreach ($form->collides() ? [false, true] : [false] as $existing) {
                        foreach ($form->writesOneRow() ? [1] : [1, 2] as $rows) {
                            foreach (self::cellLists($form, $rows) as $cells) {
                                $case = new WriteCase($form, $column, $cells, $rows, $mode, $existing);
                                yield $case->name() => [$case];
                            }
                        }
                    }
                }
            }
        }
    }

    /**
     * Returns every list of what the rows give the column under test, and null for leaving it out.
     *
     * @return list<list<CellChoice>|null>
     */
    public static function cellLists(WriteForm $form, int $rows): array
    {
        $choices = $form->takesDefault() ? CellChoice::cases() : [CellChoice::Value, CellChoice::Null];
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
