<?php

declare(strict_types=1);

namespace SqlSemantics\Platform\MySql\Lowering\Ledger\Ddl;

/**
 * MySQL grammar productions for CREATE/ALTER/DROP VIEW and TRIGGER definitions.
 *
 * @visibility SqlSemantics\Platform\MySql\Lowering
 */
final class ViewAndTriggerProductions
{
    /**
     * @var list<string>
     */
    public const RULES = [
        'alter_view_stmt: ALTER definer_opt view_tail',
        'alter_view_stmt: ALTER view_algorithm definer_opt view_tail',
        'definer: DEFINER_SYM EQ user',
        'definer_opt: definer',
        'definer_opt: no_definer',
        'definer_tail: event_tail',
        'definer_tail: sf_tail',
        'definer_tail: sp_tail',
        'definer_tail: trigger_tail',
        'definer_tail: view_tail',
        'drop_trigger_stmt: DROP TRIGGER_SYM if_exists sp_name',
        'drop_view_stmt: DROP VIEW_SYM if_exists table_list opt_restrict',
        'no_definer:',
        'no_definer_tail: event_tail',
        'no_definer_tail: sf_tail',
        'no_definer_tail: sp_tail',
        'no_definer_tail: trigger_tail',
        'no_definer_tail: udf_tail',
        'no_definer_tail: view_tail',
        'show_create_trigger_stmt: SHOW CREATE TRIGGER_SYM sp_name',
        'show_create_view_stmt: SHOW CREATE VIEW_SYM table_ident',
        'show_triggers_stmt: SHOW opt_full TRIGGERS_SYM opt_db opt_wild_or_where',
        'sp_suid: SQL_SYM SECURITY_SYM DEFINER_SYM',
        'sp_suid: SQL_SYM SECURITY_SYM INVOKER_SYM',
        'trg_action_time: AFTER_SYM',
        'trg_action_time: BEFORE_SYM',
        'trg_event: DELETE_SYM',
        'trg_event: INSERT',
        'trg_event: INSERT_SYM',
        'trg_event: UPDATE_SYM',
        'trigger_action_order: FOLLOWS_SYM',
        'trigger_action_order: PRECEDES_SYM',
        'trigger_follows_precedes_clause:',
        'trigger_follows_precedes_clause: trigger_action_order ident_or_text',
        'trigger_tail: TRIGGER_SYM opt_if_not_exists sp_name trg_action_time trg_event ON_SYM table_ident FOR_SYM EACH_SYM ROW_SYM trigger_follows_precedes_clause sp_proc_stmt',
        'trigger_tail: TRIGGER_SYM remember_name sp_name trg_action_time trg_event ON remember_name table_ident FOR_SYM remember_name EACH_SYM ROW_SYM sp_proc_stmt',
        'trigger_tail: TRIGGER_SYM sp_name trg_action_time trg_event ON table_ident FOR_SYM EACH_SYM ROW_SYM trigger_follows_precedes_clause sp_proc_stmt',
        'view_algorithm: ALGORITHM_SYM EQ MERGE_SYM',
        'view_algorithm: ALGORITHM_SYM EQ TEMPTABLE_SYM',
        'view_algorithm: ALGORITHM_SYM EQ UNDEFINED_SYM',
        'view_check_option:',
        'view_check_option: WITH CASCADED CHECK_SYM OPTION',
        'view_check_option: WITH CHECK_SYM OPTION',
        'view_check_option: WITH LOCAL_SYM CHECK_SYM OPTION',
        'view_list: ident',
        'view_list: view_list , ident',
        'view_list_opt:',
        'view_list_opt: ( view_list )',
        'view_or_trigger_or_sp_or_event: definer definer_tail',
        'view_or_trigger_or_sp_or_event: definer init_lex_create_info definer_tail',
        'view_or_trigger_or_sp_or_event: no_definer init_lex_create_info no_definer_tail',
        'view_or_trigger_or_sp_or_event: no_definer no_definer_tail',
        'view_or_trigger_or_sp_or_event: view_replace_or_algorithm definer_opt init_lex_create_info view_tail',
        'view_or_trigger_or_sp_or_event: view_replace_or_algorithm definer_opt view_tail',
        'view_query_block: query_expression_with_opt_locking_clauses view_check_option',
        'view_suid:',
        'view_suid: SQL_SYM SECURITY_SYM DEFINER_SYM',
        'view_suid: SQL_SYM SECURITY_SYM INVOKER_SYM',
        'view_tail: view_suid VIEW_SYM opt_if_not_exists table_ident opt_derived_column_list AS view_query_block',
        'view_tail: view_suid VIEW_SYM table_ident opt_derived_column_list AS view_query_block',
        'view_tail: view_suid VIEW_SYM table_ident view_list_opt AS view_select',
    ];
}
