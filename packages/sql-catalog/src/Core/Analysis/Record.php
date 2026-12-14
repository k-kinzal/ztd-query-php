<?php

declare(strict_types=1);

namespace SqlCatalog\Core\Analysis;

use Deriver\Deriver\Evaluator\Call\Plan\Expression;
use Deriver\Deriver\Evaluator\Call\Plan\ExpressionKind;
use Deriver\Deriver\Evaluator\Term;
use Deriver\Deriver\Evaluator\TermKind;

/**
 * The value a modelled database call returns to the analysis: what it sends, with the statement text and the values in separate fields.
 *
 * A record is a PHP array marked with the `@sql-catalog` key, so it travels
 * through the program like any other value: returned from helpers, stored in
 * properties and chosen by branches. The kinds are:
 *
 * - `statement`: text sent as it is, with `sql`, and `values` when the call
 *   also sends values.
 * - `execute`: a prepared statement run, with `prepared`, the statement
 *   object the prepare call returned, `values` passed to the run and
 *   `bound`, the values bound before it.
 * - `compose`: text a library formats values into, with `sql` and `values`.
 *   It is read where it ends up as part of a statement.
 * - `model`: a call an extension compiles, with `model`, the compiler key, and
 *   `payload`.
 *
 * Every record but `compose` carries `sink`, the sink that made it, and `at`,
 * where the call is: its file, byte offset and line. A prepare call returns a
 * statement object instead, which holds the `statement` record of the text it
 * was prepared from.
 *
 * @visibility public
 *
 * @example Reading the fields of a record
 *     $record = \SqlCatalog\Core\Analysis\Record::term('statement', ['sql' => \Deriver\Deriver\Evaluator\Term::constant('SELECT 1')]);
 *     \SqlCatalog\Core\Analysis\Record::kindOf($record) // => 'statement'
 *     \SqlCatalog\Core\Analysis\Record::field($record, 'sql')?->literal // => 'SELECT 1'
 */
final class Record
{
    /**
     * The array key that marks a record.
     */
    public const KEY = '@sql-catalog';

    /**
     * Statement text sent as it is.
     */
    public const STATEMENT = 'statement';

    /**
     * A prepared statement run.
     */
    public const EXECUTE = 'execute';

    /**
     * Text with values a library formats into it.
     */
    public const COMPOSE = 'compose';

    /**
     * A call an extension compiles.
     */
    public const MODEL = 'model';

    /**
     * The identity prefix of a statement object a prepare call returns.
     */
    public const HANDLE = 'sql-catalog:handle:';

    /**
     * The state slot of a prepared statement holding the values bound to it.
     */
    public const BOUND = 'sql-catalog.bound';

    /**
     * A record value with the given fields.
     *
     * @param array<string, Term> $fields
     */
    public static function term(string $kind, array $fields): Term
    {
        return Term::array([self::KEY => Term::constant($kind)] + $fields);
    }

    /**
     * A plan expression building a record with the given fields.
     *
     * @param array<string, Expression> $fields
     */
    public static function expression(string $kind, array $fields): Expression
    {
        $record = Expression::literal(Term::array([self::KEY => Term::constant($kind)]));
        foreach ($fields as $name => $value) {
            $record = self::set($record, Expression::literal(Term::constant($name)), $value);
        }

        return $record;
    }

    /**
     * A plan expression for a list with one more element at its end.
     */
    public static function append(Expression $list, Expression $value): Expression
    {
        return self::set($list, Expression::literal(new Term(TermKind::Append)), $value);
    }

    /**
     * A plan expression for an array with an element written under a key.
     */
    public static function set(Expression $array, Expression $key, Expression $value): Expression
    {
        return new Expression(ExpressionKind::ArraySet, '', [$array, $key, $value]);
    }

    /**
     * The value naming where a call is: its file, byte offset and line.
     */
    public static function at(string $path, int $start, int $line): Term
    {
        return Term::fromNative([$path, $start, $line]);
    }

    /**
     * The statement object a prepare call returns, holding the statement it was prepared from.
     */
    public static function handle(string $class, Term $statement, string $path, int $start): Term
    {
        return new Term(TermKind::Object, self::HANDLE . $start . ':' . $path, ['prepared' => $statement], ['type' => $class, 'class' => $class]);
    }

    /**
     * The `statement` record a statement object holds, or null when the value is not one.
     */
    public static function prepared(Term $handle): ?Term
    {
        if ($handle->kind !== TermKind::Object || !is_string($handle->literal) || !str_starts_with($handle->literal, self::HANDLE)) {
            return null;
        }

        return $handle->operands['prepared'] ?? null;
    }

    /**
     * The kind of a record, or null when the value is not one.
     */
    public static function kindOf(Term $term): ?string
    {
        if ($term->kind !== TermKind::Array) {
            return null;
        }
        $kind = $term->operands[self::KEY] ?? null;

        return $kind !== null && $kind->kind === TermKind::Constant && is_string($kind->literal) ? $kind->literal : null;
    }

    /**
     * One field of a record, or null when it is absent.
     */
    public static function field(Term $record, string $name): ?Term
    {
        return $record->operands[$name] ?? null;
    }

    /**
     * Where the call that made a record is, or null when the record does not say.
     *
     * @return array{string, int, int}|null The file, byte offset and line
     */
    public static function site(Term $record): ?array
    {
        $at = self::field($record, 'at');
        $native = $at !== null && $at->isConcrete() ? $at->native() : null;
        if (!is_array($native) || !is_string($native[0] ?? null) || !is_int($native[1] ?? null) || !is_int($native[2] ?? null)) {
            return null;
        }

        return [$native[0], $native[1], $native[2]];
    }
}
