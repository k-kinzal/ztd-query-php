<?php

declare(strict_types=1);

namespace SqlSemantics\Platform\PostgreSql\Lowering\Binder;

use function count;

use SqlParser\Parser\Node;
use SqlSemantics\Binding\RowShape;
use SqlSemantics\Platform\PostgreSql\Lowering\NameCodec;
use SqlSemantics\Platform\PostgreSql\Lowering\StatementAnalysisBuilder;
use SqlSemantics\TypeHint;

/**
 * Binds the arguments of a PostgreSQL function call (`func_application`) and names the `pg_catalog` function it calls.
 *
 * @visibility SqlSemantics\Platform\PostgreSql\Lowering
 */
final class FunctionCallBinder
{
    /**
     * Binds the parts of a `func_application` other than the function name, and returns the types of its arguments.
     *
     * @return list<TypeHint>
     */
    public static function bindApplication(Node $app, Scope $scope, StatementAnalysisBuilder $builder, string $sql, ?RowShape $outputShape): array
    {
        $argTypes = [];
        foreach ($app->children as $part) {
            if (!$part instanceof Node || $part->name === 'func_name') {
                continue;
            }
            if ($part->name !== 'func_arg_list') {
                ExprBinder::bind($part, $scope, $builder, $sql, $outputShape);
                continue;
            }
            foreach (self::arguments($part) as $arg) {
                $argTypes[] = ExprBinder::bind($arg, $scope, $builder, $sql, $outputShape)[0];
            }
        }

        return $argTypes;
    }

    /**
     * Returns the name of the function a `func_application` calls when it can be a `pg_catalog` function: written
     * without a schema or with `pg_catalog`. Returns null for a function qualified with any other schema.
     */
    public static function catalogName(Node $app): ?string
    {
        $fn = NameCodec::childNode($app, 'func_name');
        $parts = $fn !== null ? NameCodec::dottedParts($fn) : [];
        if (count($parts) === 1 || (count($parts) === 2 && $parts[0] === 'pg_catalog')) {
            return $parts[count($parts) - 1];
        }

        return null;
    }

    /**
     * Returns the argument expressions of a `func_arg_list` in source order, without the names of named arguments.
     *
     * @return list<Node>
     */
    public static function arguments(Node $list): array
    {
        $args = [];
        foreach ($list->children as $child) {
            if (!$child instanceof Node) {
                continue;
            }
            if ($child->name === 'func_arg_list') {
                $args = [...$args, ...self::arguments($child)];
            } elseif ($child->name === 'func_arg_expr') {
                $value = NameCodec::childNode($child, 'a_expr');
                if ($value !== null) {
                    $args[] = $value;
                }
            }
        }

        return $args;
    }
}
