<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * The client's decision (29 Dec 2026): the dashboard's company totals are for
 * admin and super admin only. 2026_11_12_100001 had given view_dashboard to
 * staff as well; this takes it back once. An administrator can still grant it
 * later, and no later deployment removes it again.
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->change(fn (Role $staff, Permission $permission) => $staff->revokePermissionTo($permission));
    }

    public function down(): void
    {
        $this->change(fn (Role $staff, Permission $permission) => $staff->givePermissionTo($permission));
    }

    private function change(callable $apply): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $staff      = Role::where('name', 'staff')->where('guard_name', 'web')->first();
        $permission = Permission::where('name', 'view_dashboard')->where('guard_name', 'web')->first();

        if ($staff !== null && $permission !== null) {
            $apply($staff, $permission);
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
