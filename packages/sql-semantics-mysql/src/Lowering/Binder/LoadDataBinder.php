<?php

declare(strict_types=1);

namespace SqlSemantics\Platform\MySql\Lowering\Binder;

use SqlParser\Parser\Node;
use SqlSemantics\Platform\MySql\Lowering\NameCodec;

/**
 * Binds `LOAD DATA` and `LOAD XML` statements (`load_stmt` in MySQL 8.0 and later, `load` in 5.6 and 5.7).
 *
 * The table named by `INTO TABLE` is the table the statement writes. The column list names its columns, or user
 * variables (`@v`) that are not columns, and `SET col = expr` assigns its columns from expressions that see them.
 *
 * @visibility SqlSemantics\Platform\MySql\Lowering
 */
final class LoadDataBinder
{
    /**
     * Creates a `LOAD DATA` binder backed by the query and DML binders of the statement.
     *
     * @param SelectBinder $selectBinder Query binder supplying the table and expression binders.
     * @param DmlBinder    $dmlBinder    DML binder supplying the binding of `SET` assignments.
     */
    public function __construct(
        private readonly SelectBinder $selectBinder,
        private readonly DmlBinder $dmlBinder,
    ) {
    }

    /**
     * Binds the target table, the column list, and the `SET` assignments of a `LOAD DATA` or `LOAD XML` statement.
     */
    public function bind(Node $node, Scope $scope): void
    {
        $tableIdent = NameCodec::firstChild($node, ['table_ident']);
        if ($tableIdent === null) {
            return;
        }
        $targetScope = $this->selectBinder->fromBinder()->bindBareTableIdent($tableIdent, $scope, null, true);
        $fieldSpec = NameCodec::firstChild($node, ['opt_field_or_var_spec']);
        $fields = $fieldSpec !== null ? NameCodec::firstChild($fieldSpec, ['fields_or_vars']) : null;
        foreach ($fields !== null ? NameCodec::flattenList($fields, ['field_or_var']) : [] as $field) {
            $column = NameCodec::firstChild($field, ['simple_ident_nospvar']);
            if ($column !== null) {
                $this->selectBinder->exprBinder()->bindColumnRef($column, $targetScope);
            }
        }
        $setSpec = NameCodec::firstChild($node, ['opt_load_data_set_spec']);
        $setList = $setSpec !== null ? NameCodec::firstChild($setSpec, ['load_data_set_list']) : null;
        if ($setList !== null) {
            $this->dmlBinder->bindUpdateList($setList, $targetScope);
        }
    }
}
