<?php

declare(strict_types=1);

namespace Tests\Fake\Conformance;

/**
 * Enumerates every write of one or two rows of {@see KeyCase::ROWS}, for each form of a database and each layout of keys.
 *
 * Two rows of one statement may collide with each other as well as with the rows of the table, so every ordered
 * pair is generated, a row written twice included.
 */
final class KeySpace
{
    /**
     * @param list<KeyForm> $forms The forms of the database
     *
     * @return iterable<string, array{KeyCase}>
     */
    public static function cases(array $forms): iterable
    {
        foreach ($forms as $form) {
            foreach (array_filter(KeyLayout::cases(), $form->fits(...)) as $layout) {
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
