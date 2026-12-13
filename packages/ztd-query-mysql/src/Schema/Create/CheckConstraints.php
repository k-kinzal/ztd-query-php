<?php

declare(strict_types=1);

namespace ZtdQuery\Platform\MySql\Schema\Create;

use SqlSemantics\Schema\CheckConstraint as DeclaredCheck;
use SqlSemantics\Schema\TableDeclaration;
use ZtdQuery\Platform\MySql\Sql\Analysis\MySqlStatementAnalyzer;
use ZtdQuery\Schema\CheckConstraint;

/**
 * Reads the CHECK constraints of a MySQL table as MySQL reads them.
 *
 * A constraint without a name is named `<table>_chk_<n>`, numbered from 1 in the order the constraints are declared.
 * A check ALTER TABLE adds is numbered on from the highest number the table already holds, whether or not the
 * constraints below it are still there. The constraints the table already held are the ones with no place in the
 * statement (no span). A `NOT ENFORCED` constraint is kept, but no row is checked against it.
 *
 * @visibility ZtdQuery\Platform\MySql
 */
final class CheckConstraints
{
    private MySqlStatementAnalyzer $analyzer;

    /**
     * Binds the analyzer that reads a condition.
     */
    public function __construct(?MySqlStatementAnalyzer $analyzer = null)
    {
        $this->analyzer = $analyzer ?? new MySqlStatementAnalyzer();
    }

    /**
     * Returns the constraints a table declares, in declaration order, each with the name MySQL reports it by.
     *
     * An unnamed constraint is numbered after the table, from 1 in a CREATE TABLE, and after the highest number
     * the table already holds in an ALTER TABLE. A number is never skipped, so a generated name can repeat a
     * declared one; MySQL refuses such a table, which {@see self::duplicateName()} finds.
     *
     * @return list<CheckConstraint>
     */
    public function of(TableDeclaration $declaration): array
    {
        $declared = $declaration->checkConstraints;
        usort($declared, static fn (DeclaredCheck $a, DeclaredCheck $b): int => ($a->span->start ?? $a->expressionSpan->start) <=> ($b->span->start ?? $b->expressionSpan->start));
        $number = 1;
        $pattern = '/^' . preg_quote($declaration->name->name, '/') . '_chk_(\d+)$/i';
        foreach ($declared as $check) {
            if ($check->name !== null && $check->span === null && preg_match($pattern, $check->name, $match) === 1) {
                $number = max($number, (int) $match[1] + 1);
            }
        }
        $checks = [];
        foreach ($declared as $check) {
            $checks[] = new CheckConstraint($check->name ?? sprintf('%s_chk_%d', $declaration->name->name, $number++), $check->expression, $check->enforced);
        }

        return $checks;
    }

    /**
     * Returns the first name a later constraint repeats, ignoring case, as MySQL reports it; null when none does.
     *
     * @param list<CheckConstraint> $checks
     */
    public static function duplicateName(array $checks): ?string
    {
        $seen = [];
        foreach ($checks as $check) {
            $key = strtolower($check->name ?? '');
            if (isset($seen[$key])) {
                return $check->name;
            }
            $seen[$key] = true;
        }

        return null;
    }

    /**
     * Returns the constraints CREATE TABLE ... LIKE gives the new table: each source constraint in the order of its
     * name, ignoring case, renamed after the new table.
     *
     * @param list<CheckConstraint> $checks
     * @return list<CheckConstraint>
     */
    public static function copied(array $checks, string $tableName): array
    {
        usort($checks, static fn (CheckConstraint $a, CheckConstraint $b): int => strcasecmp($a->name ?? '', $b->name ?? ''));
        $copied = [];
        foreach ($checks as $index => $check) {
            $copied[] = new CheckConstraint(sprintf('%s_chk_%d', $tableName, $index + 1), $check->expression, $check->enforced);
        }

        return $copied;
    }

    /**
     * Returns the constraints of a table renamed from one name to another, as MySQL renames them: a name that
     * begins with `<old table>_chk_`, in the same case, begins with `<new table>_chk_` instead.
     *
     * @param list<CheckConstraint> $checks
     * @return list<CheckConstraint>
     */
    public static function renamedWithTable(array $checks, string $from, string $to): array
    {
        $prefix = $from . '_chk_';

        return array_map(
            static fn (CheckConstraint $check): CheckConstraint => $check->name !== null && str_starts_with($check->name, $prefix)
                ? new CheckConstraint($to . '_chk_' . substr($check->name, strlen($prefix)), $check->expression, $check->enforced)
                : $check,
            $checks,
        );
    }

    /**
     * Returns the columns a condition names, each once, as it names them.
     *
     * @return list<string>
     */
    public function columns(string $expression): array
    {
        $prefix = 'SELECT ';
        $statement = $this->analyzer->analyze($prefix . $expression);
        $tokens = $statement === null ? [] : $statement->tree()->tokens();
        $columns = [];
        foreach ($tokens as $index => $token) {
            $next = $tokens[$index + 1] ?? null;
            $word = $token->name === 'IDENT_QUOTED' || preg_match('/^[A-Za-z_$][A-Za-z0-9_$]*$/', $token->text) === 1;
            if ($word && $token->offset >= strlen($prefix) && !in_array($next?->text, ['(', '.'], true) && !self::isKeyword($token->name)) {
                $name = self::unquoted($token->text);
                $columns[strtolower($name)] ??= $name;
            }
        }

        return array_values($columns);
    }

    /**
     * Answers whether a token is a word MySQL reserves for an operator or a literal rather than a name.
     */
    public static function isKeyword(string $token): bool
    {
        return $token !== 'IDENT' && $token !== 'IDENT_QUOTED' && in_array($token, [
            'AND_SYM', 'OR_SYM', 'NOT_SYM', 'NULL_SYM', 'TRUE_SYM', 'FALSE_SYM', 'IS', 'IN_SYM', 'BETWEEN_SYM', 'LIKE',
            'REGEXP', 'CASE_SYM', 'WHEN_SYM', 'THEN_SYM', 'ELSE', 'END', 'XOR', 'DIV_SYM', 'MOD_SYM', 'BINARY_SYM',
            'COLLATE_SYM', 'INTERVAL_SYM', 'ESCAPE_SYM', 'UNKNOWN_SYM', 'SOUNDS_SYM', 'MEMBER_SYM', 'OF_SYM',
        ], true);
    }

    /**
     * Removes the backticks or double quotes around a name.
     */
    public static function unquoted(string $text): string
    {
        $quote = $text[0] ?? '';
        if (($quote === '`' || $quote === '"') && str_ends_with($text, $quote) && strlen($text) >= 2) {
            return str_replace($quote . $quote, $quote, substr($text, 1, -1));
        }

        return $text;
    }
}
