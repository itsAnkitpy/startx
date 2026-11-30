<?php

use App\Authorization\Permission;
use App\Models\Role;
use App\Tenancy\TenantContext;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Issuing a document to a leaver after their exit has closed, module 09 step 5.
 *
 * **Its own action rather than the one for withdrawing an exit** (Ankit, 27 November 2026,
 * P16): payroll often sits in finance, which should not gain the power to withdraw an exit
 * to send a certificate. On every client's Administrator and HR Head roles, because a role's
 * actions are rows and a name added now reaches nobody on its own.
 */
return new class extends Migration
{
    private const Roles = [Role::AdministratorKey, 'hr_head'];

    public function up(): void
    {
        TenantContext::cross(function (): void {
            DB::statement(
                'insert into role_permissions (tenant_id, role_id, permission, created_at, updated_at)
                   select roles.tenant_id, roles.id, ?, now(), now()
                     from roles
                    where roles.key in (?, ?)
                 on conflict (tenant_id, role_id, permission) do nothing',
                [Permission::IssueAfterClose, ...self::Roles],
            );
        }, 'granting issuing a document after the exit to every client administrator and HR head');
    }

    /** Only off the two roles it was put on. */
    public function down(): void
    {
        TenantContext::cross(function (): void {
            DB::statement(
                'delete from role_permissions
                       using roles
                      where role_permissions.role_id = roles.id
                        and role_permissions.tenant_id = roles.tenant_id
                        and roles.key in (?, ?)
                        and role_permissions.permission = ?',
                [...self::Roles, Permission::IssueAfterClose],
            );
        }, 'removing issuing a document after the exit from every client administrator and HR head');
    }
};
