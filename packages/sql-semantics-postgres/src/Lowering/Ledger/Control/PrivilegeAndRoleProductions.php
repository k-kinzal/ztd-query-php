<?php

declare(strict_types=1);

namespace SqlSemantics\Platform\PostgreSql\Lowering\Ledger\Control;

use SqlSemantics\Contract\ProductionRole;

/**
 * PostgreSQL grammar production roles for roles, ownership, GRANT, REVOKE, and row-level security.
 *
 * @visibility SqlSemantics\Platform\PostgreSql\Lowering
 */
final class PrivilegeAndRoleProductions
{
    /**
     * @var array<string, ProductionRole>
     */
    public const ROLES = [
        'CreateRoleStmt: CREATE ROLE RoleId opt_with OptRoleList' => ProductionRole::ObjectRef,
        'OptRoleList: OptRoleList CreateOptRoleElem' => ProductionRole::PassThrough,
        'OptRoleList:' => ProductionRole::PassThrough,
        'CreateUserStmt: CREATE USER RoleId opt_with OptRoleList' => ProductionRole::PassThrough,
        'AlterRoleStmt: ALTER ROLE RoleSpec opt_with AlterOptRoleList' => ProductionRole::ObjectRef,
        'AlterRoleStmt: ALTER USER RoleSpec opt_with AlterOptRoleList' => ProductionRole::ObjectRef,
        'AlterRoleSetStmt: ALTER ROLE RoleSpec opt_in_database SetResetClause' => ProductionRole::ObjectRef,
        'AlterRoleSetStmt: ALTER ROLE ALL opt_in_database SetResetClause' => ProductionRole::ObjectRef,
        'AlterRoleSetStmt: ALTER USER RoleSpec opt_in_database SetResetClause' => ProductionRole::ObjectRef,
        'AlterRoleSetStmt: ALTER USER ALL opt_in_database SetResetClause' => ProductionRole::ObjectRef,
        'DropRoleStmt: DROP ROLE role_list' => ProductionRole::ObjectRef,
        'DropRoleStmt: DROP ROLE IF_P EXISTS role_list' => ProductionRole::ObjectRef,
        'DropRoleStmt: DROP USER role_list' => ProductionRole::ObjectRef,
        'DropRoleStmt: DROP USER IF_P EXISTS role_list' => ProductionRole::ObjectRef,
        'DropRoleStmt: DROP GROUP_P role_list' => ProductionRole::ObjectRef,
        'DropRoleStmt: DROP GROUP_P IF_P EXISTS role_list' => ProductionRole::ObjectRef,
        'CreateUserMappingStmt: CREATE USER MAPPING FOR auth_ident SERVER name create_generic_options' => ProductionRole::ObjectRef,
        'CreateUserMappingStmt: CREATE USER MAPPING IF_P NOT EXISTS FOR auth_ident SERVER name create_generic_options' => ProductionRole::ObjectRef,
        'DropUserMappingStmt: DROP USER MAPPING FOR auth_ident SERVER name' => ProductionRole::ObjectRef,
        'DropUserMappingStmt: DROP USER MAPPING IF_P EXISTS FOR auth_ident SERVER name' => ProductionRole::ObjectRef,
        'AlterUserMappingStmt: ALTER USER MAPPING FOR auth_ident SERVER name alter_generic_options' => ProductionRole::ObjectRef,
        'DropOwnedStmt: DROP OWNED BY role_list opt_drop_behavior' => ProductionRole::ObjectRef,
        'ReassignOwnedStmt: REASSIGN OWNED BY role_list TO RoleSpec' => ProductionRole::ObjectRef,
        'security_label: Sconst' => ProductionRole::PassThrough,
        'security_label: NULL_P' => ProductionRole::PassThrough,
        'GrantStmt: GRANT privileges ON privilege_target TO grantee_list opt_grant_grant_option opt_granted_by' => ProductionRole::ObjectRef,
        'RevokeStmt: REVOKE privileges ON privilege_target FROM grantee_list opt_granted_by opt_drop_behavior' => ProductionRole::PassThrough,
        'RevokeStmt: REVOKE GRANT OPTION FOR privileges ON privilege_target FROM grantee_list opt_granted_by opt_drop_behavior' => ProductionRole::PassThrough,
        'privileges: privilege_list' => ProductionRole::PassThrough,
        'privileges: ALL' => ProductionRole::PassThrough,
        'privileges: ALL PRIVILEGES' => ProductionRole::PassThrough,
        'privileges: ALL ( columnList )' => ProductionRole::PassThrough,
        'privileges: ALL PRIVILEGES ( columnList )' => ProductionRole::PassThrough,
        'privilege_list: privilege' => ProductionRole::PassThrough,
        'privilege_list: privilege_list , privilege' => ProductionRole::PassThrough,
        'privilege: SELECT opt_column_list' => ProductionRole::PassThrough,
        'privilege: REFERENCES opt_column_list' => ProductionRole::PassThrough,
        'privilege: CREATE opt_column_list' => ProductionRole::PassThrough,
        'privilege: ALTER SYSTEM_P' => ProductionRole::PassThrough,
        'privilege: ColId opt_column_list' => ProductionRole::PassThrough,
        'privilege_target: qualified_name_list' => ProductionRole::PassThrough,
        'privilege_target: TABLE qualified_name_list' => ProductionRole::PassThrough,
        'privilege_target: SEQUENCE qualified_name_list' => ProductionRole::PassThrough,
        'privilege_target: FOREIGN DATA_P WRAPPER name_list' => ProductionRole::PassThrough,
        'privilege_target: FOREIGN SERVER name_list' => ProductionRole::PassThrough,
        'privilege_target: FUNCTION function_with_argtypes_list' => ProductionRole::PassThrough,
        'privilege_target: PROCEDURE function_with_argtypes_list' => ProductionRole::PassThrough,
        'privilege_target: ROUTINE function_with_argtypes_list' => ProductionRole::PassThrough,
        'privilege_target: DATABASE name_list' => ProductionRole::PassThrough,
        'privilege_target: DOMAIN_P any_name_list' => ProductionRole::PassThrough,
        'privilege_target: LANGUAGE name_list' => ProductionRole::PassThrough,
        'privilege_target: LARGE_P OBJECT_P NumericOnly_list' => ProductionRole::PassThrough,
        'privilege_target: PARAMETER parameter_name_list' => ProductionRole::PassThrough,
        'privilege_target: SCHEMA name_list' => ProductionRole::PassThrough,
        'privilege_target: TABLESPACE name_list' => ProductionRole::PassThrough,
        'privilege_target: TYPE_P any_name_list' => ProductionRole::PassThrough,
        'privilege_target: ALL TABLES IN_P SCHEMA name_list' => ProductionRole::PassThrough,
        'privilege_target: ALL SEQUENCES IN_P SCHEMA name_list' => ProductionRole::PassThrough,
        'privilege_target: ALL FUNCTIONS IN_P SCHEMA name_list' => ProductionRole::PassThrough,
        'privilege_target: ALL PROCEDURES IN_P SCHEMA name_list' => ProductionRole::PassThrough,
        'privilege_target: ALL ROUTINES IN_P SCHEMA name_list' => ProductionRole::PassThrough,
        'grantee_list: grantee' => ProductionRole::PassThrough,
        'grantee_list: grantee_list , grantee' => ProductionRole::PassThrough,
        'grantee: RoleSpec' => ProductionRole::PassThrough,
        'grantee: GROUP_P RoleSpec' => ProductionRole::PassThrough,
        'opt_grant_grant_option: WITH GRANT OPTION' => ProductionRole::PassThrough,
        'opt_grant_grant_option:' => ProductionRole::PassThrough,
        'GrantRoleStmt: GRANT privilege_list TO role_list opt_granted_by' => ProductionRole::ObjectRef,
        'GrantRoleStmt: GRANT privilege_list TO role_list WITH grant_role_opt_list opt_granted_by' => ProductionRole::ObjectRef,
        'RevokeRoleStmt: REVOKE privilege_list FROM role_list opt_granted_by opt_drop_behavior' => ProductionRole::PassThrough,
        'RevokeRoleStmt: REVOKE ColId OPTION FOR privilege_list FROM role_list opt_granted_by opt_drop_behavior' => ProductionRole::PassThrough,
        'grant_role_opt_list: grant_role_opt_list , grant_role_opt' => ProductionRole::PassThrough,
        'grant_role_opt_list: grant_role_opt' => ProductionRole::PassThrough,
        'grant_role_opt: ColLabel grant_role_opt_value' => ProductionRole::PassThrough,
        'grant_role_opt_value: OPTION' => ProductionRole::PassThrough,
        'grant_role_opt_value: TRUE_P' => ProductionRole::PassThrough,
        'grant_role_opt_value: FALSE_P' => ProductionRole::PassThrough,
        'opt_granted_by: GRANTED BY RoleSpec' => ProductionRole::PassThrough,
        'opt_granted_by:' => ProductionRole::PassThrough,
        'role_list: RoleSpec' => ProductionRole::PassThrough,
        'role_list: role_list , RoleSpec' => ProductionRole::PassThrough,
    ];
}
