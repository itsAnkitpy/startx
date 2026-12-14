<?php

use App\Authorization\Permission;
use App\Tenancy\TenantContext;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Setting up the connections to a company's other tools, module 11 step 1.
 *
 * Granted to every role that may change the company's settings, at every client, because a
 * role's actions are rows and a name added now reaches nobody on its own. A new company's
 * Administrator role takes every action already.
 */
return new class extends Migration
{
    public function up(): void
    {
        TenantContext::cross(function (): void {
            DB::statement(
                'insert into role_permissions (tenant_id, role_id, permission, created_at, updated_at)
                   select tenant_id, role_id, ?, now(), now()
                     from role_permissions
                    where permission = ?
                 on conflict (tenant_id, role_id, permission) do nothing',
                [Permission::ManageConnections, Permission::ManageSettings],
            );
        }, 'granting the connections to every role that changes the settings');
    }

    public function down(): void
    {
        TenantContext::cross(function (): void {
            DB::statement('delete from role_permissions where permission = ?', [Permission::ManageConnections]);
        }, 'removing the connections from every role');
    }
};
