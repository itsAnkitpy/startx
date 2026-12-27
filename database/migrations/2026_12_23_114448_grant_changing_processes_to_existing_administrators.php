<?php

use App\Authorization\Permission;
use App\Models\Role;
use App\Tenancy\TenantContext;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Changing the company's processes, module 12 step 1.
 *
 * Granted to every client's Administrator role and to no other, because a role's actions are
 * rows and a name added now reaches nobody on its own. A new company's Administrator role
 * takes every action already.
 */
return new class extends Migration
{
    public function up(): void
    {
        TenantContext::cross(function (): void {
            DB::statement(
                'insert into role_permissions (tenant_id, role_id, permission, created_at, updated_at)
                   select roles.tenant_id, roles.id, ?, now(), now()
                     from roles
                    where roles.key = ?
                 on conflict (tenant_id, role_id, permission) do nothing',
                [Permission::ChangeProcesses, Role::AdministratorKey],
            );
        }, 'granting the processes to every client administrator');
    }

    /** Only off the Administrator roles it was put on, not a role a client ticked it on for. */
    public function down(): void
    {
        TenantContext::cross(function (): void {
            DB::statement(
                'delete from role_permissions
                       using roles
                      where role_permissions.role_id = roles.id
                        and role_permissions.tenant_id = roles.tenant_id
                        and roles.key = ?
                        and role_permissions.permission = ?',
                [Role::AdministratorKey, Permission::ChangeProcesses],
            );
        }, 'removing the processes from every client administrator');
    }
};
