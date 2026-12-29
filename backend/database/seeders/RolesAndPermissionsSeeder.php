<?php

declare(strict_types=1);

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

class RolesAndPermissionsSeeder extends Seeder
{
    /**
     * Single source of truth: resource_key => [actions].
     * Permission names are built as "{action}_{resource_key}".
     * Keep this in sync with App\Http\Controllers\PermissionController::GROUPS
     * (that class only controls how these are grouped/labelled in the UI matrix).
     */
    private const INVENTORY_RESOURCES = [
        // ── Master data ──────────────────────────────────────────────
        'products'          => ['view', 'create', 'edit', 'delete'],
        'categories'        => ['view', 'create', 'edit', 'delete'],
        'unit_categories'   => ['view', 'create', 'edit', 'delete'],
        'unit_types'        => ['view', 'create', 'edit', 'delete'],
        // create/delete included to match what the live database already
        // grants — the code previously declared only view/edit, so those two
        // permissions existed in production but never appeared in the UI matrix.
        'unit_conversions'  => ['view', 'create', 'edit', 'delete'],
        'sales_channels'    => ['view', 'create', 'edit', 'delete'],
        'attribute_types'   => ['view', 'create', 'edit', 'delete'],
        'attributes'        => ['view', 'create', 'edit', 'delete'],
        'customer_masters'  => ['view', 'create', 'edit', 'delete'],
        'store_types'       => ['view', 'create', 'edit', 'delete'],
        'stores'            => ['view', 'create', 'edit', 'delete'],
        'drivers'           => ['view', 'create', 'edit', 'delete'],
        'vehicle_masters'   => ['view', 'create', 'edit', 'delete'],

        // ── Transactions ─────────────────────────────────────────────
        'purchase_requests'     => ['view', 'create', 'edit', 'delete', 'approve'],
        'purchase_orders'       => ['view', 'create', 'edit', 'delete'],
        'grns'                  => ['view', 'create', 'edit', 'delete', 'confirm'],
        'supplier_returns'      => ['view', 'create', 'edit', 'delete', 'confirm'],
        'costings'              => ['view', 'create', 'edit', 'delete', 'confirm'],
        'stock_reconciliations' => ['view', 'create', 'edit', 'delete', 'approve'],
        'stock_transfers'       => ['view', 'create', 'edit', 'delete', 'dispatch', 'receive'],
        'costing_expense_types' => ['manage'],
        'sales_orders'          => ['view', 'create', 'edit', 'delete'],
        'delivery_orders'       => ['view', 'create', 'edit', 'delete'],
        'invoices'              => ['view', 'create', 'edit', 'delete'],
        'proforma_invoices'     => ['view', 'create', 'edit', 'delete'],
        // void is separate from confirm: undoing something already in the books
        // and already in the general ledger is a different level of trust.
        'supplier_payments'     => ['view', 'create', 'edit', 'delete', 'confirm', 'void'],
        'supplier_credit_notes' => ['view'],
        'customer_receipts'     => ['view', 'create', 'edit', 'delete', 'confirm', 'void'],
        'customer_credit_notes' => ['view'],
        'customer_returns'      => ['view', 'create', 'edit', 'delete', 'confirm'],
        'reports'               => ['view'],
    ];

    /**
     * Shared master data owned by core (app/), not by any one module. Reachable
     * whenever ANY owning module is enabled — see routes/master_data.php.
     *
     * IMPORTANT: the five resources moved out of INVENTORY_RESOURCES in Step 1
     * keep their EXACT permission names (view_supplier_masters stays
     * view_supplier_masters), so existing role assignments survive the move.
     * Spatie's pivot is keyed by permission_id and firstOrCreate never recreates
     * an existing row.
     */
    private const MASTER_DATA_RESOURCES = [
        // ── Moved out of Inventory in Step 1 (names unchanged) ───────
        'supplier_masters'  => ['view', 'create', 'edit', 'delete'],
        'industries'        => ['view', 'create', 'edit', 'delete'],
        'companies'         => ['view', 'create', 'edit', 'delete'],
        'locations'         => ['view', 'create', 'edit', 'delete'],
        'payment_modes'     => ['view', 'create', 'edit', 'delete'],

        // ── New in Step 1 ────────────────────────────────────────────
        'supplier_groups'   => ['view', 'create', 'edit', 'delete'],
        'banks'             => ['view', 'create', 'edit', 'delete'],
        'bank_branches'     => ['view', 'create', 'edit', 'delete'],
        'employees'         => ['view', 'create', 'edit', 'delete'],

        // ── Tax master (VAT / SSCL rates used by every module) ───────
        'taxes'             => ['view', 'create', 'edit', 'delete'],

        // ── Home dashboard (each section also checks its own screen's view right)
        'dashboard'         => ['view'],
    ];

    /**
     * Finance module resources.
     *
     * Registered unconditionally, exactly like the Inventory ones: permissions
     * are a catalogue of what the software CAN do, while entitlement is decided
     * by the module.finance toggle in global_settings. A client who has not
     * bought Finance simply never reaches a route that checks these, so having
     * the rows costs nothing and avoids a seeder that behaves differently per
     * installation.
     */
    private const FINANCE_RESOURCES = [
        // Chart of accounts (Step 2)
        'account_categories' => ['view', 'create', 'edit', 'delete'],
        'control_accounts'   => ['view', 'create', 'edit', 'delete'],
        'ledger_accounts'    => ['view', 'create', 'edit', 'delete'],

        // General ledger (Step 3). post and reverse are separate from create
        // on purpose: entering a voucher and committing it to the books are
        // different levels of trust, and reversing something already posted is
        // a third. There is no 'edit' because a posted journal is immutable.
        'journal_entries' => ['view', 'create', 'post', 'reverse', 'delete'],

        // Payables (Bill Entry). confirm posts to the ledger and void reverses
        // it, so both are separate from create/edit for the same reason.
        'bills' => ['view', 'create', 'edit', 'delete', 'confirm', 'void'],

        // Charge Types: what a bill line is for (Freight, Customs Duty, Import
        // VAT...) and so where it posts. Admin-only by default like every
        // Finance screen.
        'charge_types' => ['view', 'create', 'edit', 'delete'],

        // Bill Payment: same split. confirm pays out money, void puts it back.
        'bill_payments' => ['view', 'create', 'edit', 'delete', 'confirm', 'void'],

        // Bank Deposit: same split. confirm moves the money into the bank.
        'bank_deposits' => ['view', 'create', 'edit', 'delete', 'confirm', 'void'],

        // Bank Reconciliation: post freezes the matching against the statement;
        // void undoes the latest one. Both above plain create/edit.
        'bank_reconciliations' => ['view', 'create', 'edit', 'delete', 'post', 'void'],

    ];

    /**
     * Finance permissions kept OUT of the staff read-only default.
     *
     * No Finance screen is handed to staff by default (bills, payments and the
     * books are admin-only until granted per person). These two are kept out
     * of even a broad per-person grant of Finance screens, being different in
     * kind:
     *
     *   finance_reports  — the Trial Balance is the whole company position:
     *                      total payables, cash, revenue and profit in one
     *                      screen. Granting it to every staff member by
     *                      default would disclose far more than any single
     *                      document does.
     *   finance_settings — configuration, not data. Repointing
     *                      accounts_payable changes every future GRN and
     *                      payment, so it is gated apart from the
     *                      chart-of-accounts permissions. That also lets
     *                      mapping rights go to a senior accountant without
     *                      making them an administrator.
     *
     * Same treatment as ADMIN_RESOURCES below, and for the same reason: an
     * administrator grants these deliberately, per person.
     */
    private const FINANCE_RESTRICTED_RESOURCES = [
        'finance_reports'  => ['view'],
        // Changing mappings / posting mode / party ledger mode / maker-checker
        // is super admin only (no permission row); only viewing is grantable.
        'finance_settings'    => ['view'],
        'finance_period_lock' => ['manage'],
    ];

    /**
     * Inventory screens that only admin and super_admin see by default (the
     * client's decision): the dashboard's company totals, money received from
     * customers, stock count results and customer credit. Like every FINANCE_RESOURCES screen, staff get them
     * only when an administrator grants them per person.
     */
    private const STAFF_HIDDEN_RESOURCES = [
        'dashboard',
        'customer_receipts',
        'stock_reconciliations',
        'customer_credit_notes',
    ];

    /**
     * Administration resources (user & role management).
     * Deliberately excluded from the staff read-only default set.
     */
    private const ADMIN_RESOURCES = [
        'users' => ['view', 'create', 'edit', 'delete'],
        'roles' => ['manage'],
    ];

    public function run(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $allPermissions = [];
        $staffViewPerms = [];
        $newPermissions = [];

        // ── Shared master data + Inventory + Finance permissions ─────────
        foreach ([self::MASTER_DATA_RESOURCES, self::INVENTORY_RESOURCES, self::FINANCE_RESOURCES] as $resources) {
            foreach ($resources as $resource => $actions) {
                foreach ($actions as $action) {
                    $perm = "{$action}_{$resource}";
                    if (Permission::firstOrCreate(['name' => $perm, 'guard_name' => 'web'])->wasRecentlyCreated) {
                        $newPermissions[] = $perm;
                    }
                    $allPermissions[] = $perm;

                    if ($action === 'view'
                        && ! array_key_exists($resource, self::FINANCE_RESOURCES)
                        && ! in_array($resource, self::STAFF_HIDDEN_RESOURCES, true)) {
                        $staffViewPerms[] = $perm;
                    }
                }
            }
        }

        // ── Permissions an administrator grants deliberately ─────────────
        //
        // Created and given to admin, but never added to $staffViewPerms, so a
        // staff member gets them only when somebody ticks the box.
        foreach ([self::ADMIN_RESOURCES, self::FINANCE_RESTRICTED_RESOURCES] as $resources) {
            foreach ($resources as $resource => $actions) {
                foreach ($actions as $action) {
                    $perm = "{$action}_{$resource}";
                    if (Permission::firstOrCreate(['name' => $perm, 'guard_name' => 'web'])->wasRecentlyCreated) {
                        $newPermissions[] = $perm;
                    }
                    $allPermissions[] = $perm;
                }
            }
        }

        // ── Roles ────────────────────────────────────────────────────────
        //
        // ADDITIVE ON PURPOSE. These use givePermissionTo, never
        // syncPermissions, because this seeder is re-run on every deployment to
        // register newly added permissions — and on a live system the client's
        // own role configuration is the source of truth, not these defaults.
        //
        // syncPermissions would mean "make the list exactly this" and silently
        // revoke anything an administrator had granted through the UI. On the
        // production database that would have stripped create/edit/delete
        // Sales Orders from the staff role, which real users depend on.
        //
        // givePermissionTo is idempotent: already-granted permissions are left
        // alone, so re-running this seeder is safe.
        //
        // DEFAULTS APPLY ONCE. A role receives its default set only when the
        // role is new (a fresh install) or the permission is new (this release
        // introduced it). A permission that already existed is the client's
        // decision either way: if an administrator took view_costings away from
        // staff, a deployment must not quietly hand it back.

        // super_admin: holds NO permission rows by design — Gate::before() in
        // AppServiceProvider grants it everything unconditionally.
        Role::firstOrCreate(['name' => 'super_admin', 'guard_name' => 'web']);

        // admin: full access to everything this release knows about.
        $admin = Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $admin->givePermissionTo($this->defaultsFor($admin, $allPermissions, $newPermissions));

        // staff: read access to shared master data and Inventory as a BASELINE.
        // Anything extra an administrator granted is preserved.
        $staff = Role::firstOrCreate(['name' => 'staff', 'guard_name' => 'web']);
        $staff->givePermissionTo($this->defaultsFor($staff, $staffViewPerms, $newPermissions));
    }

    /**
     * @param  list<string> $defaults        the role's default permission set
     * @param  list<string> $newPermissions  permissions created by this run
     * @return list<string>                  what may be granted without overriding a client decision
     */
    private function defaultsFor(Role $role, array $defaults, array $newPermissions): array
    {
        return $role->wasRecentlyCreated
            ? $defaults
            : array_values(array_intersect($defaults, $newPermissions));
    }
}
