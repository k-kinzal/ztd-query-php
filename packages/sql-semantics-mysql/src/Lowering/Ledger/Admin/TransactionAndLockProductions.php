<?php

declare(strict_types=1);

namespace SqlSemantics\Platform\MySql\Lowering\Ledger\Admin;

/**
 * MySQL grammar productions for transactions, savepoints, XA transactions, and table locks.
 *
 * @visibility SqlSemantics\Platform\MySql\Lowering
 */
final class TransactionAndLockProductions
{
    /**
     * @var list<string>
     */
    public const RULES = [
        'begin: BEGIN_SYM opt_work',
        'begin_or_start: BEGIN_SYM',
        'begin_or_start: START_SYM',
        'commit: COMMIT_SYM opt_work opt_chain opt_release',
        'isolation_level: ISOLATION LEVEL_SYM isolation_types',
        'isolation_types: READ_SYM COMMITTED_SYM',
        'isolation_types: READ_SYM UNCOMMITTED_SYM',
        'isolation_types: REPEATABLE_SYM READ_SYM',
        'isolation_types: SERIALIZABLE_SYM',
        'lock: LOCK_SYM INSTANCE_SYM FOR_SYM BACKUP_SYM',
        'lock: LOCK_SYM table_or_tables table_lock_list',
        'lock_option: LOW_PRIORITY WRITE_SYM',
        'lock_option: READ_SYM',
        'lock_option: READ_SYM LOCAL_SYM',
        'lock_option: WRITE_SYM',
        'lock_strength: SHARE_SYM',
        'lock_strength: UPDATE_SYM',
        'locked_row_action: NOWAIT_SYM',
        'locked_row_action: SKIP_SYM LOCKED_SYM',
        'opt_chain:',
        'opt_chain: AND_SYM CHAIN_SYM',
        'opt_chain: AND_SYM NO_SYM CHAIN_SYM',
        'opt_convert_xid:',
        'opt_convert_xid: CONVERT_SYM XID_SYM',
        'opt_flush_lock:',
        'opt_flush_lock: FOR_SYM EXPORT_SYM',
        'opt_flush_lock: WITH READ_SYM LOCK_SYM',
        'opt_isolation_level:',
        'opt_isolation_level: , isolation_level',
        'opt_locked_row_action:',
        'opt_locked_row_action: locked_row_action',
        'opt_release:',
        'opt_release: NO_SYM RELEASE_SYM',
        'opt_release: RELEASE_SYM',
        'opt_savepoint:',
        'opt_savepoint: SAVEPOINT_SYM',
        'opt_start_transaction_option_list:',
        'opt_start_transaction_option_list: start_transaction_option_list',
        'opt_suspend:',
        'opt_suspend: SUSPEND_SYM',
        'opt_suspend: SUSPEND_SYM FOR_SYM MIGRATE_SYM',
        'opt_suspend: SUSPEND_SYM opt_migrate',
        'opt_transaction_access_mode:',
        'opt_transaction_access_mode: , transaction_access_mode',
        'rollback: ROLLBACK_SYM opt_work TO_SYM opt_savepoint ident',
        'rollback: ROLLBACK_SYM opt_work opt_chain opt_release',
        'savepoint: SAVEPOINT_SYM ident',
        'simple_statement_or_begin: begin_stmt',
        'simple_statement_or_begin: simple_statement',
        'start_transaction_option: READ_SYM ONLY_SYM',
        'start_transaction_option: READ_SYM WRITE_SYM',
        'start_transaction_option: WITH CONSISTENT_SYM SNAPSHOT_SYM',
        'start_transaction_option_list: start_transaction_option',
        'start_transaction_option_list: start_transaction_option_list , start_transaction_option',
        'table_lock: table_ident opt_table_alias lock_option',
        'table_lock_list: table_lock',
        'table_lock_list: table_lock_list , table_lock',
        'table_locking_list: OF_SYM table_alias_ref_list',
        'transaction_access_mode: transaction_access_mode_types',
        'transaction_access_mode_types: READ_SYM ONLY_SYM',
        'transaction_access_mode_types: READ_SYM WRITE_SYM',
        'unlock: UNLOCK_SYM INSTANCE_SYM',
        'unlock: UNLOCK_SYM table_or_tables',
        'xa: XA_SYM COMMIT_SYM xid opt_one_phase',
        'xa: XA_SYM END xid opt_suspend',
        'xa: XA_SYM PREPARE_SYM xid',
        'xa: XA_SYM RECOVER_SYM',
        'xa: XA_SYM RECOVER_SYM opt_convert_xid',
        'xa: XA_SYM ROLLBACK_SYM xid',
        'xa: XA_SYM begin_or_start xid opt_join_or_resume',
        'xid: text_string',
        'xid: text_string , text_string',
        'xid: text_string , text_string , ulong_num',
    ];
}
