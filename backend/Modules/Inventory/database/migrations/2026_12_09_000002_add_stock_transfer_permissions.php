<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Transfer of Goods (TOG) permissions. admin gets all of them; staff gets
 * view only (the same baseline RolesAndPermissionsSeeder gives staff for
 * every Inventory screen). Only ADDS — nobody loses anything.
 */
return new class extends Migration
{
    private const PERMISSIONS = [
        'view_stock_transfers',
        'create_stock_transfers',
        'edit_stock_transfers',
        'delete_stock_transfers',
        'dispatch_stock_transfers',
        'receive_stock_transfers',
    ];

    public function up(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        foreach (self::PERMISSIONS as $name) {
            Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web']);
        }

        if ($admin = Role::where('name', 'admin')->where('guard_name', 'web')->first()) {
            $admin->givePermissionTo(self::PERMISSIONS);
        }

        if ($staff = Role::where('name', 'staff')->where('guard_name', 'web')->first()) {
            $staff->givePermissionTo('view_stock_transfers');
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        Permission::whereIn('name', self::PERMISSIONS)->where('guard_name', 'web')->delete();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
