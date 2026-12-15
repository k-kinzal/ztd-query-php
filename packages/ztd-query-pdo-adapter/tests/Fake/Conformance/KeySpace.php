<?php

declare(strict_types=1);

namespace Tests\Fake\Conformance;

/**
 * Enumerates every write of one or two rows of {@see KeyCase::ROWS}, for each form and each layout of keys.
 *
 * Two rows of one statement may collide with each other as well as with the rows of the table, so every ordered
 * pair is generated, a row written twice included.
 */
final class KeySpace
{
    /**
     * @return iterable<string, array{KeyCase}>
     */
    public static function cases(): iterable
    {
        foreach (KeyForm::cases() as $form) {
            foreach (KeyLayout::cases() as $layout) {
                foreach (self::rowLists() as $rows) {
                    $case = new KeyCase($form, $layout, $rows);
                    yield $case->name() => [$case];
                }
            }
        }
    }

    /**
     * @return list<list<string>>
     */
    public static function rowLists(): array
    {
        $lists = array_map(static fn (string $row): array => [$row], KeyCase::ROWS);
        foreach (KeyCase::ROWS as $first) {
            foreach (KeyCase::ROWS as $second) {
                $lists[] = [$first, $second];
            }
        }

        return $lists;
    }
}
