<?php

declare(strict_types=1);

namespace Tests\Fake\Conformance;

/**
 * The keys of the table a {@see KeyCase} writes to.
 *
 * Which row a collision is found with, and so which rows a write replaces, updates or leaves out, depends on the
 * keys the row collides on and on their order.
 *
 * MySQL looks for a row's collisions in the order it keeps a table's keys, the primary key first, then the UNIQUE
 * keys whose columns are all NOT NULL, then the other UNIQUE keys, and counts a REPLACE by whether the collision is
 * on the last of them and whether a foreign key references the table. Each layout puts a different key last.
 */
enum KeyLayout: string
{
    case Primary = 'primary';
    case PrimaryUnique = 'primary-unique';
    case PrimaryNullableUnique = 'primary-nullable-unique';
    case UniqueOnly = 'unique-only';
    case Referenced = 'referenced';

    /**
     * Answers whether a key of the table covers `u` alone.
     */
    public function keysU(): bool
    {
        return match ($this) {
            self::PrimaryUnique, self::PrimaryNullableUnique, self::UniqueOnly => true,
            self::Primary, self::Referenced => false,
        };
    }

    /**
     * Returns the statements that create the table, and any table that references it.
     *
     * @return list<string>
     */
    public function create(): array
    {
        return match ($this) {
            self::Primary => ['CREATE TABLE keyed (id INT PRIMARY KEY, u INT, v VARCHAR(10))'],
            self::PrimaryUnique => ['CREATE TABLE keyed (id INT PRIMARY KEY, u INT NOT NULL UNIQUE, v VARCHAR(10))'],
            self::PrimaryNullableUnique => ['CREATE TABLE keyed (id INT PRIMARY KEY, u INT UNIQUE, v VARCHAR(10))'],
            self::UniqueOnly => ['CREATE TABLE keyed (id INT UNIQUE, u INT NOT NULL UNIQUE, v VARCHAR(10))'],
            self::Referenced => [
                'CREATE TABLE keyed (id INT PRIMARY KEY, u INT, v VARCHAR(10))',
                'CREATE TABLE keyed_child (pid INT, FOREIGN KEY (pid) REFERENCES keyed (id))',
            ],
        };
    }
}
