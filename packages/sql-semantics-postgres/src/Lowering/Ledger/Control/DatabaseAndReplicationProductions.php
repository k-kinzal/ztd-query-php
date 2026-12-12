<?php

declare(strict_types=1);

namespace SqlSemantics\Platform\PostgreSql\Lowering\Ledger\Control;

use SqlSemantics\Contract\ProductionRole;

/**
 * PostgreSQL grammar production roles for databases, tablespaces, FDWs, publications, and subscriptions.
 *
 * @visibility SqlSemantics\Platform\PostgreSql\Lowering
 */
final class DatabaseAndReplicationProductions
{
    /**
     * @var array<string, ProductionRole>
     */
    public const ROLES = [
        'OptTableSpace: TABLESPACE name' => ProductionRole::PassThrough,
        'OptTableSpace:' => ProductionRole::PassThrough,
        'OptConsTableSpace: USING INDEX TABLESPACE name' => ProductionRole::PassThrough,
        'OptConsTableSpace:' => ProductionRole::PassThrough,
        'CreateTableSpaceStmt: CREATE TABLESPACE name OptTableSpaceOwner LOCATION Sconst opt_reloptions' => ProductionRole::ObjectRef,
        'OptTableSpaceOwner: OWNER RoleSpec' => ProductionRole::PassThrough,
        'OptTableSpaceOwner:' => ProductionRole::PassThrough,
        'DropTableSpaceStmt: DROP TABLESPACE name' => ProductionRole::ObjectRef,
        'DropTableSpaceStmt: DROP TABLESPACE IF_P EXISTS name' => ProductionRole::ObjectRef,
        'CreateFdwStmt: CREATE FOREIGN DATA_P WRAPPER name opt_fdw_options create_generic_options' => ProductionRole::ObjectRef,
        'fdw_option: HANDLER handler_name' => ProductionRole::PassThrough,
        'fdw_option: NO HANDLER' => ProductionRole::PassThrough,
        'fdw_option: VALIDATOR handler_name' => ProductionRole::PassThrough,
        'fdw_option: NO VALIDATOR' => ProductionRole::PassThrough,
        'fdw_options: fdw_option' => ProductionRole::PassThrough,
        'fdw_options: fdw_options fdw_option' => ProductionRole::PassThrough,
        'opt_fdw_options: fdw_options' => ProductionRole::PassThrough,
        'opt_fdw_options:' => ProductionRole::PassThrough,
        'AlterFdwStmt: ALTER FOREIGN DATA_P WRAPPER name opt_fdw_options alter_generic_options' => ProductionRole::ObjectRef,
        'AlterFdwStmt: ALTER FOREIGN DATA_P WRAPPER name fdw_options' => ProductionRole::ObjectRef,
        'CreateForeignServerStmt: CREATE SERVER name opt_type opt_foreign_server_version FOREIGN DATA_P WRAPPER name create_generic_options' => ProductionRole::ObjectRef,
        'CreateForeignServerStmt: CREATE SERVER IF_P NOT EXISTS name opt_type opt_foreign_server_version FOREIGN DATA_P WRAPPER name create_generic_options' => ProductionRole::ObjectRef,
        'foreign_server_version: VERSION_P Sconst' => ProductionRole::PassThrough,
        'foreign_server_version: VERSION_P NULL_P' => ProductionRole::PassThrough,
        'opt_foreign_server_version: foreign_server_version' => ProductionRole::PassThrough,
        'opt_foreign_server_version:' => ProductionRole::PassThrough,
        'AlterForeignServerStmt: ALTER SERVER name foreign_server_version alter_generic_options' => ProductionRole::ObjectRef,
        'AlterForeignServerStmt: ALTER SERVER name foreign_server_version' => ProductionRole::ObjectRef,
        'AlterForeignServerStmt: ALTER SERVER name alter_generic_options' => ProductionRole::ObjectRef,
        'CreatePublicationStmt: CREATE PUBLICATION name opt_definition' => ProductionRole::ObjectRef,
        'CreatePublicationStmt: CREATE PUBLICATION name FOR ALL TABLES opt_definition' => ProductionRole::ObjectRef,
        'CreatePublicationStmt: CREATE PUBLICATION name FOR pub_obj_list opt_definition' => ProductionRole::ObjectRef,
        'PublicationObjSpec: TABLE relation_expr opt_column_list OptWhereClause' => ProductionRole::PassThrough,
        'PublicationObjSpec: TABLES IN_P SCHEMA ColId' => ProductionRole::PassThrough,
        'PublicationObjSpec: TABLES IN_P SCHEMA CURRENT_SCHEMA' => ProductionRole::PassThrough,
        'PublicationObjSpec: ColId opt_column_list OptWhereClause' => ProductionRole::PassThrough,
        'PublicationObjSpec: ColId indirection opt_column_list OptWhereClause' => ProductionRole::PassThrough,
        'PublicationObjSpec: extended_relation_expr opt_column_list OptWhereClause' => ProductionRole::PassThrough,
        'PublicationObjSpec: CURRENT_SCHEMA' => ProductionRole::PassThrough,
        'AlterPublicationStmt: ALTER PUBLICATION name SET definition' => ProductionRole::ObjectRef,
        'AlterPublicationStmt: ALTER PUBLICATION name ADD_P pub_obj_list' => ProductionRole::ObjectRef,
        'AlterPublicationStmt: ALTER PUBLICATION name SET pub_obj_list' => ProductionRole::ObjectRef,
        'AlterPublicationStmt: ALTER PUBLICATION name DROP pub_obj_list' => ProductionRole::ObjectRef,
        'CreateSubscriptionStmt: CREATE SUBSCRIPTION name CONNECTION Sconst PUBLICATION name_list opt_definition' => ProductionRole::ObjectRef,
        'AlterSubscriptionStmt: ALTER SUBSCRIPTION name SET definition' => ProductionRole::ObjectRef,
        'AlterSubscriptionStmt: ALTER SUBSCRIPTION name CONNECTION Sconst' => ProductionRole::ObjectRef,
        'AlterSubscriptionStmt: ALTER SUBSCRIPTION name REFRESH PUBLICATION opt_definition' => ProductionRole::ObjectRef,
        'AlterSubscriptionStmt: ALTER SUBSCRIPTION name ADD_P PUBLICATION name_list opt_definition' => ProductionRole::ObjectRef,
        'AlterSubscriptionStmt: ALTER SUBSCRIPTION name DROP PUBLICATION name_list opt_definition' => ProductionRole::ObjectRef,
        'AlterSubscriptionStmt: ALTER SUBSCRIPTION name SET PUBLICATION name_list opt_definition' => ProductionRole::ObjectRef,
        'AlterSubscriptionStmt: ALTER SUBSCRIPTION name ENABLE_P' => ProductionRole::ObjectRef,
        'AlterSubscriptionStmt: ALTER SUBSCRIPTION name DISABLE_P' => ProductionRole::ObjectRef,
        'AlterSubscriptionStmt: ALTER SUBSCRIPTION name SKIP definition' => ProductionRole::ObjectRef,
        'DropSubscriptionStmt: DROP SUBSCRIPTION name opt_drop_behavior' => ProductionRole::ObjectRef,
        'DropSubscriptionStmt: DROP SUBSCRIPTION IF_P EXISTS name opt_drop_behavior' => ProductionRole::ObjectRef,
        'CreatedbStmt: CREATE DATABASE name opt_with createdb_opt_list' => ProductionRole::ObjectRef,
        'createdb_opt_list: createdb_opt_items' => ProductionRole::PassThrough,
        'createdb_opt_list:' => ProductionRole::PassThrough,
        'createdb_opt_items: createdb_opt_item' => ProductionRole::PassThrough,
        'createdb_opt_items: createdb_opt_items createdb_opt_item' => ProductionRole::PassThrough,
        'createdb_opt_item: createdb_opt_name opt_equal NumericOnly' => ProductionRole::PassThrough,
        'createdb_opt_item: createdb_opt_name opt_equal opt_boolean_or_string' => ProductionRole::PassThrough,
        'createdb_opt_item: createdb_opt_name opt_equal DEFAULT' => ProductionRole::PassThrough,
        'createdb_opt_name: IDENT' => ProductionRole::PassThrough,
        'createdb_opt_name: CONNECTION LIMIT' => ProductionRole::PassThrough,
        'createdb_opt_name: ENCODING' => ProductionRole::PassThrough,
        'createdb_opt_name: LOCATION' => ProductionRole::PassThrough,
        'createdb_opt_name: OWNER' => ProductionRole::PassThrough,
        'createdb_opt_name: TABLESPACE' => ProductionRole::PassThrough,
        'createdb_opt_name: TEMPLATE' => ProductionRole::PassThrough,
        'AlterDatabaseStmt: ALTER DATABASE name WITH createdb_opt_list' => ProductionRole::ObjectRef,
        'AlterDatabaseStmt: ALTER DATABASE name createdb_opt_list' => ProductionRole::ObjectRef,
        'AlterDatabaseStmt: ALTER DATABASE name SET TABLESPACE name' => ProductionRole::ObjectRef,
        'AlterDatabaseStmt: ALTER DATABASE name REFRESH COLLATION VERSION_P' => ProductionRole::ObjectRef,
        'AlterDatabaseSetStmt: ALTER DATABASE name SetResetClause' => ProductionRole::ObjectRef,
        'DropdbStmt: DROP DATABASE name' => ProductionRole::ObjectRef,
        'DropdbStmt: DROP DATABASE IF_P EXISTS name' => ProductionRole::ObjectRef,
        'DropdbStmt: DROP DATABASE name opt_with ( drop_option_list )' => ProductionRole::ObjectRef,
        'DropdbStmt: DROP DATABASE IF_P EXISTS name opt_with ( drop_option_list )' => ProductionRole::ObjectRef,
    ];
}
