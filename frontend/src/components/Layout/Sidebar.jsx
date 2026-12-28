import { useEffect, useState } from 'react'
import { NavLink, useLocation, useNavigate } from 'react-router-dom'
import { useQuery, useQueryClient } from '@tanstack/react-query'
import { getMe } from '../../api/system'
import { clearSession, readProfile, saveProfile } from '../../utils/session'
import {
  AlertTriangle,
  Blocks,
  ArrowLeftRight,
  BarChart2,
  BookOpen,
  Box,
  Building2,
  Bus,
  Car,
  Database,
  ChevronDown,
  ChevronLeft,
  ChevronRight,
  ClipboardList,
  Clock,
  CreditCard,
  DollarSign,
  FileClock,
  FileText,
  FlaskConical,
  FolderTree,
  LayoutDashboard,
  LifeBuoy,
  Landmark,
  Percent,
  Tags,
  Layers,
  ListTree,
  Lock,
  LogOut,
  MapPin,
  Package,
  PackageCheck,
  PackageMinus,
  PackageSearch,
  QrCode,
  Receipt,
  Ruler,
  Scale,
  BookOpenCheck,
  BookOpenText,
  NotebookPen,
  Search,
  Settings2,
  Ship,
  Shield,
  ShoppingBag,
  ShoppingCart,
  SlidersHorizontal,
  Tag,
  TrendingUp,
  Truck,
  Undo2,
  UserCircle,
  UserCog,
  Users,
  UsersRound,
  Store,
  Wallet,
  Warehouse,
  X,
  PiggyBank,
  ListChecks,
  ScrollText,
} from 'lucide-react'
import UpgradeModal from './UpgradeModal'

// ── Nav definition ─────────────────────────────────────────────────────────
// moduleKey  → shown when that module is switched on for the installation
//              (System Settings > Modules; refreshed from /api/me on load)
// roleGuard  → guarded by user_roles in localStorage (array: any match grants access)
// superAdminOnly → the same super-admin check the server's System Settings routes make
// children   → renders as a section header with always-visible child links
const NAV_ITEMS = [
  {
    label: 'Dashboard',
    to: '/dashboard',
    icon: LayoutDashboard,
  },
  {
    label: 'User Manual',
    to: '/help',
    icon: LifeBuoy,
  },
  {
    label: 'Inventory',
    icon: Package,
    moduleKey: 'inventory',
    children: [
      { label: 'Purchase Requests', to: '/inventory/purchase-requests',    icon: ClipboardList, permissionGuard: 'view_purchase_requests' },
      { label: 'Purchase Orders',   to: '/inventory/purchase-orders',      icon: ShoppingBag,   permissionGuard: 'view_purchase_orders' },
      { label: 'GRN',               to: '/inventory/goods-received-notes', icon: PackageCheck,  permissionGuard: 'view_grns' },
      { label: 'Print Piece Labels', to: '/inventory/piece-labels',        icon: QrCode,        permissionGuard: 'view_grns' },
      { label: 'Supplier Returns',  to: '/inventory/supplier-returns',     icon: PackageMinus,  permissionGuard: 'view_supplier_returns' },
      { label: 'Supplier Payments', to: '/inventory/supplier-payments',    icon: DollarSign,    permissionGuard: 'view_supplier_payments' },
      { label: 'Supplier Credit Notes', to: '/inventory/supplier-credit-notes', icon: CreditCard, permissionGuard: 'view_supplier_credit_notes' },
      { label: 'Costings',          to: '/inventory/costings',             icon: Receipt,       permissionGuard: 'view_costings' },
      { label: 'Stock Reconciliations', to: '/inventory/stock-reconciliations', icon: Scale,    permissionGuard: 'view_stock_reconciliations' },
      { label: 'Transfer of Goods', to: '/inventory/stock-transfers',        icon: ArrowLeftRight, permissionGuard: 'view_stock_transfers' },
      { label: 'Proforma Invoices', to: '/inventory/proforma-invoices',    icon: FileClock,     permissionGuard: 'view_proforma_invoices' },
      { label: 'Sales Orders',      to: '/inventory/sales-orders',         icon: ShoppingCart,  permissionGuard: 'view_sales_orders' },
      { label: 'Delivery Orders',   to: '/inventory/delivery-orders',      icon: Truck,         permissionGuard: 'view_delivery_orders' },
      { label: 'Invoices',          to: '/inventory/invoices',             icon: FileText,      permissionGuard: 'view_invoices' },
      { label: 'Customer Receipts', to: '/inventory/customer-receipts',    icon: DollarSign,    permissionGuard: 'view_customer_receipts' },
      { label: 'Customer Returns',  to: '/inventory/customer-returns',     icon: Undo2,         permissionGuard: 'view_customer_returns' },
      { label: 'Customer Credit Notes', to: '/inventory/customer-credit-notes', icon: CreditCard, permissionGuard: 'view_customer_credit_notes' },
      {
        label: 'Reports',
        icon: BarChart2,
        isSubgroup: true,
        children: [
          {
            label: 'Sales Report',
            icon: TrendingUp,
            isSubgroup: true,
            children: [
              { label: 'Sales By Item Summary',        to: '/inventory/reports/sales-by-item-summary',        icon: ShoppingCart, permissionGuard: 'view_reports' },
              { label: 'Sales By Item Detail Summary', to: '/inventory/reports/sales-by-item-detail-summary', icon: ListTree,      permissionGuard: 'view_reports' },
              { label: 'Sales By Customer Details',    to: '/inventory/reports/sales-by-customer-details',    icon: Users,         permissionGuard: 'view_reports' },
              { label: 'Outstanding Summary',          to: '/inventory/reports/outstanding-summary',          icon: Receipt,       permissionGuard: 'view_reports' },
              { label: 'Sales Summary',                to: '/inventory/reports/sales-summary',                icon: Wallet,        permissionGuard: 'view_reports' },
            ],
          },
          {
            label: 'Stock Report',
            icon: BarChart2,
            isSubgroup: true,
            children: [
              { label: 'Item Search Report', to: '/inventory/reports/item-search',        icon: Search,         permissionGuard: 'view_reports' },
              { label: 'Available Stock',    to: '/inventory/reports/available-stock',    icon: PackageSearch,  permissionGuard: 'view_reports' },
              { label: 'Stock Levels',       to: '/inventory/reports/stock-levels',       icon: BarChart2,      permissionGuard: 'view_reports', disabled: true },
              { label: 'Stock Movements',    to: '/inventory/reports/stock-movements',    icon: ArrowLeftRight, permissionGuard: 'view_reports', disabled: true },
              { label: 'Bin Card',           to: '/inventory/reports/bin-card',           icon: BookOpen,       permissionGuard: 'view_reports' },
              { label: 'Movement Summary',   to: '/inventory/reports/movement-summary',   icon: TrendingUp,     permissionGuard: 'view_reports' },
              { label: 'Low Stock Alert',    to: '/inventory/reports/low-stock',          icon: AlertTriangle,  permissionGuard: 'view_reports', disabled: true },
              { label: 'Stock Valuation',    to: '/inventory/reports/stock-valuation',    icon: DollarSign,     permissionGuard: 'view_reports', disabled: true },
              { label: 'Batch / Expiry',     to: '/inventory/reports/batch-expiry',       icon: FlaskConical,   permissionGuard: 'view_reports', disabled: true },
              { label: 'Purchase Requests',  to: '/inventory/reports/purchase-requests',  icon: ClipboardList,  permissionGuard: 'view_reports', disabled: true },
              { label: 'Purchase Orders',    to: '/inventory/reports/purchase-orders',    icon: ShoppingBag,    permissionGuard: 'view_reports', disabled: true },
              { label: 'Outstanding POs',    to: '/inventory/reports/outstanding-pos',    icon: Clock,          permissionGuard: 'view_reports', disabled: true },
              { label: 'GRN Report',         to: '/inventory/reports/grn',               icon: PackageCheck,   permissionGuard: 'view_reports', disabled: true },
              { label: 'Supplier Wise GRN Details', to: '/inventory/reports/supplier-wise-grn-details', icon: Truck, permissionGuard: 'view_reports' },
              { label: 'Supplier Summary',   to: '/inventory/reports/supplier-summary',   icon: Users,          permissionGuard: 'view_reports', disabled: true },
              { label: 'Landed Costs',       to: '/inventory/reports/landed-costs',       icon: Receipt,        permissionGuard: 'view_reports', disabled: true },
            ],
          },
        ],
      },
      {
        label: 'Configuration',
        icon: Settings2,
        isSubgroup: true,
        children: [
          // Industries, Companies, Locations, Suppliers and Payment Modes moved
          // to the shared Master Data section in Step 1 — they are no longer
          // owned by Inventory.
          { label: 'Stores',           to: '/inventory/stores',           icon: Store,             permissionGuard: 'view_stores' },
          { label: 'Store Types',      to: '/inventory/store-types',      icon: Warehouse,         permissionGuard: 'view_store_types' },
          { label: 'Customers',        to: '/inventory/customers',        icon: UsersRound,        permissionGuard: 'view_customer_masters' },
          { label: 'Unit Categories',  to: '/inventory/unit-categories',  icon: Tag,               permissionGuard: 'view_unit_categories' },
          { label: 'Unit Types',       to: '/inventory/unit-types',       icon: Ruler,             permissionGuard: 'view_unit_types' },
          { label: 'Unit Conversions', to: '/inventory/unit-conversions', icon: ArrowLeftRight,    permissionGuard: 'view_unit_conversions' },
          { label: 'Attribute Types',  to: '/inventory/attribute-types',  icon: Layers,            permissionGuard: 'view_attribute_types' },
          { label: 'Attributes',       to: '/inventory/attributes',       icon: SlidersHorizontal, permissionGuard: 'view_attributes' },
          { label: 'Drivers',          to: '/inventory/drivers',          icon: Car,               permissionGuard: 'view_drivers' },
          { label: 'Vehicles',         to: '/inventory/vehicles',         icon: Bus,               permissionGuard: 'view_vehicle_masters' },
          { label: 'Categories',       to: '/inventory/categories',       icon: FolderTree,        permissionGuard: 'view_categories' },
          { label: 'Products',         to: '/inventory/products',         icon: Box,               permissionGuard: 'view_products' },
          { label: 'Sales Channels',   to: '/inventory/sales-channels',   icon: ShoppingCart,      permissionGuard: 'view_sales_channels' },
        ],
      },
    ],
  },
  {
    // Shared master data — visible whenever ANY owning module is active, so a
    // Finance-only client still reaches suppliers, banks and employees. Mirrors
    // the server-side `module:inventory,finance,hr` gate on these routes.
    label: 'Master Data',
    icon: Database,
    moduleKeys: ['inventory', 'finance', 'hr'],
    children: [
      { label: 'Industries',      to: '/inventory/industries',        icon: Building2,  permissionGuard: 'view_industries' },
      { label: 'Companies',       to: '/inventory/companies',         icon: Building2,  permissionGuard: 'view_companies' },
      { label: 'Locations',       to: '/inventory/locations',         icon: MapPin,     permissionGuard: 'view_locations' },
      { label: 'Employees',       to: '/master-data/employees',       icon: UserCircle, permissionGuard: 'view_employees' },
      { label: 'Suppliers',       to: '/inventory/suppliers',         icon: Truck,      permissionGuard: 'view_supplier_masters' },
      { label: 'Supplier Groups', to: '/master-data/supplier-groups', icon: Layers,     permissionGuard: 'view_supplier_groups' },
      { label: 'Banks',           to: '/master-data/banks',           icon: Landmark,   permissionGuard: 'view_banks' },
      { label: 'Bank Branches',   to: '/master-data/bank-branches',   icon: Building2,  permissionGuard: 'view_bank_branches' },
      { label: 'Payment Modes',   to: '/inventory/payment-modes',     icon: CreditCard, permissionGuard: 'view_payment_modes' },
      { label: 'Taxes',           to: '/master-data/taxes',           icon: Percent,    permissionGuard: 'view_taxes' },
      { label: 'Tax Codes',       to: '/master-data/tax-codes',       icon: Tags,       permissionGuard: 'view_taxes' },
    ],
  },
  {
    label: 'Finance',
    icon: DollarSign,
    moduleKey: 'finance',
    children: [
      {
        label: 'Chart of Accounts',
        icon: ListTree,
        isSubgroup: true,
        children: [
          { label: 'Account Categories', to: '/finance/account-categories', icon: FolderTree, permissionGuard: 'view_account_categories' },
          { label: 'Control Accounts',   to: '/finance/control-accounts',   icon: ListTree,   permissionGuard: 'view_control_accounts' },
          { label: 'Ledger Accounts',    to: '/finance/ledger-accounts',    icon: BookOpen,   permissionGuard: 'view_ledger_accounts' },
        ],
      },
      {
        label: 'General Ledger',
        icon: BookOpenCheck,
        isSubgroup: true,
        children: [
          { label: 'Journal Vouchers', to: '/finance/journal-entries', icon: NotebookPen, permissionGuard: 'view_journal_entries' },
          { label: 'Trial Balance',    to: '/finance/trial-balance',   icon: Scale,       permissionGuard: 'view_finance_reports' },
          { label: 'Ledger Details',   to: '/finance/ledger-details',  icon: BookOpenText, permissionGuard: 'view_finance_reports' },
          { label: 'Account Mapping', to: '/finance/account-mapping', icon: Settings2,   permissionGuard: 'view_finance_settings' },
        ],
      },
      {
        label: 'Financial Statements',
        icon: BarChart2,
        isSubgroup: true,
        children: [
          { label: 'Profit & Loss', to: '/finance/reports/profit-loss', icon: TrendingUp, permissionGuard: 'view_finance_reports' },
        ],
      },
      {
        label: 'Payables',
        icon: Receipt,
        isSubgroup: true,
        children: [
          { label: 'Bills',         to: '/finance/bills',         icon: FileText, permissionGuard: 'view_bills' },
          { label: 'Bill Payments', to: '/finance/bill-payments', icon: Wallet,   permissionGuard: 'view_bill_payments' },
          { label: 'Charge Types',  to: '/finance/charge-types',  icon: Ship,     permissionGuard: 'view_charge_types' },
        ],
      },
      {
        label: 'Banking',
        icon: Landmark,
        isSubgroup: true,
        children: [
          { label: 'Bank Deposits', to: '/finance/bank-deposits', icon: PiggyBank, permissionGuard: 'view_bank_deposits' },
          { label: 'Bank Reconciliation', to: '/finance/bank-reconciliations', icon: ListChecks, permissionGuard: 'view_bank_reconciliations' },
          { label: 'Uncleared Cheques', to: '/finance/reports/uncleared-cheques', icon: ScrollText, permissionGuard: ['view_bank_reconciliations', 'view_finance_reports'] },
        ],
      },
    ],
  },
  {
    label: 'HR',
    icon: Users,
    moduleKey: 'hr',
    children: [],
  },
  {
    label: 'Team Management',
    to: '/admin/users',
    icon: UserCog,
    permGuard: 'view_users',
  },
  {
    label: 'Roles & Permissions',
    to: '/admin/roles',
    icon: Shield,
    permGuard: 'manage_roles',
  },
  {
    label: 'System Settings',
    to: '/admin/modules',
    icon: Blocks,
    superAdminOnly: true,
  },
]

// ── Recursive nav helpers ────────────────────────────────────────────────────
// A subgroup can itself contain subgroups (Reports → Sales Report → pages), so
// visibility, flattening (collapsed sidebar) and indentation all need to recurse
// rather than assume a fixed two-level shape.

function isNavItemVisible(node, isSuperAdmin, userPermissions) {
  if (node.isSubgroup) {
    return (node.children ?? []).some((c) => isNavItemVisible(c, isSuperAdmin, userPermissions))
  }
  // permissionGuard: one permission, or a list of which any one is enough.
  return !node.permissionGuard || isSuperAdmin || [].concat(node.permissionGuard).some((p) => userPermissions.includes(p))
}

function flattenLeaves(items) {
  return (items ?? []).flatMap((child) => (child.isSubgroup ? flattenLeaves(child.children) : [child]))
}

// ── Module open/close state ──────────────────────────────────────────────────
// Each module section can be opened or closed so a user with every module on
// doesn't have to scroll a very long menu. The choice is a per-browser
// convenience kept in localStorage (guarded — storage may be unavailable).
const OPEN_MODULES_KEY = 'sidebar_open_modules'

function readOpenModules() {
  try {
    const parsed = JSON.parse(localStorage.getItem(OPEN_MODULES_KEY) ?? '{}')
    return parsed && typeof parsed === 'object' ? parsed : {}
  } catch {
    return {}
  }
}

function writeOpenModules(value) {
  try {
    localStorage.setItem(OPEN_MODULES_KEY, JSON.stringify(value))
  } catch {
    // storage blocked — state just won't persist
  }
}

/** True when the module has a leaf whose route is the current page (or a sub-page of it). */
function moduleContainsPath(item, pathname) {
  return flattenLeaves(item.children).some(
    (leaf) => leaf.to && (pathname === leaf.to || pathname.startsWith(`${leaf.to}/`)),
  )
}

// Left padding grows with nesting depth. Kept as literal class names (not built from
// a template string) so Tailwind's JIT scanner can find and generate them.
const NAV_INDENT_PL = ['pl-5', 'pl-9', 'pl-[52px]', 'pl-[68px]']
const navIndentPl = (depth) => NAV_INDENT_PL[Math.min(depth, NAV_INDENT_PL.length - 1)]

/** Renders one nesting level of subgroup/leaf items; recurses into child subgroups. */
function renderNavItems({ items, parentKey, depth, isSuperAdmin, userPermissions, openSubgroups, toggleSubgroup }) {
  return (items ?? [])
    .filter((item) => isNavItemVisible(item, isSuperAdmin, userPermissions))
    .map((item) => {
      if (item.isSubgroup) {
        const { label: sg, icon: SGIcon, children: sgChildren } = item
        const sgKey  = `${parentKey}__${sg}`
        const isOpen = !!openSubgroups[sgKey]
        return (
          <div key={sgKey}>
            <button
              type="button"
              onClick={() => toggleSubgroup(sgKey)}
              className={`flex w-full items-center gap-2 rounded-lg ${navIndentPl(depth)} pr-3 py-2 text-sm text-slate-400 hover:bg-slate-800 hover:text-white transition-colors duration-150`}
            >
              {SGIcon && <SGIcon size={16} className="shrink-0" />}
              <span className="flex-1 text-left">{sg}</span>
              <ChevronDown
                size={14}
                className={['shrink-0 transition-transform duration-200', isOpen ? 'rotate-180' : ''].join(' ')}
              />
            </button>
            {isOpen && renderNavItems({
              items: sgChildren, parentKey: sgKey, depth: depth + 1,
              isSuperAdmin, userPermissions, openSubgroups, toggleSubgroup,
            })}
          </div>
        )
      }

      // Depth-0 leaves sit directly under a module (e.g. "Purchase Requests") and read
      // slightly larger than leaves nested inside a subgroup — same as before this
      // renderer had to handle arbitrary nesting.
      const { label: cl, to: ct, icon: CI, disabled } = item
      const leafPy       = depth === 0 ? 'py-2' : 'py-1.5'
      const leafIconSize = depth === 0 ? 16 : 14

      if (disabled) {
        return (
          <div
            key={cl}
            title="Coming soon"
            className={`flex cursor-not-allowed items-center gap-3 rounded-lg ${navIndentPl(depth)} pr-3 ${leafPy} text-sm text-slate-600`}
          >
            {CI ? <CI size={leafIconSize} className="shrink-0" /> : <span className="h-1.5 w-1.5 shrink-0 rounded-full bg-current opacity-60" />}
            <span>{cl}</span>
          </div>
        )
      }
      return (
        <NavLink
          key={cl}
          to={ct}
          className={({ isActive }) =>
            [
              `flex items-center gap-3 rounded-lg ${navIndentPl(depth)} pr-3 ${leafPy} text-sm transition-colors duration-150`,
              isActive ? 'bg-indigo-600/20 text-indigo-400 font-medium' : 'text-slate-400 hover:bg-slate-800 hover:text-white',
            ].join(' ')
          }
        >
          {CI ? <CI size={leafIconSize} className="shrink-0" /> : <span className="h-1.5 w-1.5 shrink-0 rounded-full bg-current opacity-60" />}
          <span>{cl}</span>
        </NavLink>
      )
    })
}

export default function Sidebar({ collapsed, onToggleCollapse, mobileOpen, onClose }) {
  const navigate     = useNavigate()
  const { pathname } = useLocation()
  const queryClient  = useQueryClient()

  // Refreshed from the server on every app load, so the menu always follows
  // the installation's module switches (no stale menu until the next login).
  const { data: me } = useQuery({
    queryKey: ['me'],
    queryFn:  getMe,
    staleTime: 60_000,
  })
  useEffect(() => { if (me) saveProfile(me) }, [me])

  const profile         = me ?? readProfile()
  const activeModules   = profile.active_modules ?? []
  const userRoles       = profile.roles ?? []
  const userPermissions = profile.permissions ?? []
  const isSuperAdmin    = userRoles.includes('super_admin')
  const isSystemAdmin   = Boolean(profile.is_super_admin)

  const [lockedModule, setLockedModule]       = useState(null)
  const [openSubgroups, setOpenSubgroups]     = useState({})

  const [openModules, setOpenModules]         = useState(readOpenModules)

  const toggleSubgroup = (key) =>
    setOpenSubgroups((prev) => ({ ...prev, [key]: !prev[key] }))

  const toggleModule = (label) =>
    setOpenModules((prev) => {
      const next = { ...prev, [label]: !prev[label] }
      writeOpenModules(next)
      return next
    })

  // The module holding the current page always opens, so the active link is
  // never hidden inside a closed section after navigating (e.g. from Dashboard).
  // Adjusted during render when the route changes (no effect → no extra render pass).
  const [seenPathname, setSeenPathname] = useState(null)
  if (seenPathname !== pathname) {
    setSeenPathname(pathname)
    const active = NAV_ITEMS.find((item) => item.children && moduleContainsPath(item, pathname))
    if (active && !openModules[active.label]) {
      const next = { ...openModules, [active.label]: true }
      writeOpenModules(next)
      setOpenModules(next)
    }
  }

  const userName    = localStorage.getItem('user_name')  || ''
  const userEmail   = localStorage.getItem('user_email') || ''
  const displayName = userName || userEmail || 'User'
  const initials    = userName
    ? userName.split(/\s+/).map((w) => w[0]?.toUpperCase() ?? '').slice(0, 2).join('')
    : (userEmail[0]?.toUpperCase() ?? 'U')

  const handleLogout = () => {
    clearSession()
    queryClient.clear()
    navigate('/login')
  }

  return (
    <>
      <aside
        className={[
          'fixed inset-y-0 left-0 z-30 flex flex-col bg-slate-900 transition-all duration-300 ease-in-out',
          'lg:static lg:shrink-0',
          collapsed ? 'w-64 lg:w-16' : 'w-64',
          mobileOpen ? 'translate-x-0' : '-translate-x-full lg:translate-x-0',
        ].join(' ')}
      >
        {/* ── Header ── */}
        <div
          className={[
            'flex h-16 shrink-0 items-center border-b border-slate-700/60',
            collapsed ? 'justify-center' : 'justify-between px-4',
          ].join(' ')}
        >
          {!collapsed && (
            <span className="text-base font-bold uppercase tracking-widest text-white">
              ERP
            </span>
          )}

          <button
            onClick={onClose}
            className="rounded-lg p-1.5 text-slate-400 hover:bg-slate-700 hover:text-white lg:hidden"
            aria-label="Close sidebar"
          >
            <X size={18} />
          </button>

          <button
            onClick={onToggleCollapse}
            className="hidden rounded-lg p-1.5 text-slate-400 hover:bg-slate-700 hover:text-white lg:block"
            aria-label={collapsed ? 'Expand sidebar' : 'Collapse sidebar'}
          >
            {collapsed ? <ChevronRight size={18} /> : <ChevronLeft size={18} />}
          </button>
        </div>

        {/* ── Navigation ── */}
        <nav className="flex-1 overflow-y-auto px-2 py-4 space-y-1">
          {NAV_ITEMS.map((item) => {
            const { label, to, icon: Icon, moduleKey, moduleKeys, roleGuard, permGuard, superAdminOnly, children } = item

            // ── Permission-gated standalone link (e.g. Team Management, Roles) ──
            if (permGuard || superAdminOnly) {
              const hasAccess = superAdminOnly
                ? isSystemAdmin
                : isSuperAdmin || userPermissions.includes(permGuard)
              if (!hasAccess) return null

              return (
                <NavLink
                  key={label}
                  to={to}
                  title={collapsed ? label : undefined}
                  className={({ isActive }) =>
                    [
                      'flex items-center gap-3 rounded-lg px-3 py-2.5 text-sm font-medium transition-colors duration-150',
                      collapsed ? 'justify-center' : '',
                      isActive
                        ? 'bg-indigo-600 text-white'
                        : 'text-slate-400 hover:bg-slate-800 hover:text-white',
                    ].join(' ')
                  }
                >
                  <Icon size={20} className="shrink-0" />
                  {!collapsed && <span>{label}</span>}
                </NavLink>
              )
            }

            // ── Role-gated standalone link ──
            if (roleGuard) {
              const hasAccess = roleGuard.some((r) => userRoles.includes(r))
              if (!hasAccess) return null

              return (
                <NavLink
                  key={label}
                  to={to}
                  title={collapsed ? label : undefined}
                  className={({ isActive }) =>
                    [
                      'flex items-center gap-3 rounded-lg px-3 py-2.5 text-sm font-medium transition-colors duration-150',
                      collapsed ? 'justify-center' : '',
                      isActive
                        ? 'bg-indigo-600 text-white'
                        : 'text-slate-400 hover:bg-slate-800 hover:text-white',
                    ].join(' ')
                  }
                >
                  <Icon size={20} className="shrink-0" />
                  {!collapsed && <span>{label}</span>}
                </NavLink>
              )
            }

            // moduleKeys (any-of) generalises moduleKey: a shared section such
            // as Master Data unlocks as soon as ANY owning module is active,
            // which mirrors the server-side `module:inventory,finance,hr` gate.
            const gateKeys = moduleKeys ?? (moduleKey ? [moduleKey] : null)

            // ── Standard standalone link (no guard) ──
            if (!gateKeys) {
              return (
                <NavLink
                  key={label}
                  to={to}
                  title={collapsed ? label : undefined}
                  className={({ isActive }) =>
                    [
                      'flex items-center gap-3 rounded-lg px-3 py-2.5 text-sm font-medium transition-colors duration-150',
                      collapsed ? 'justify-center' : '',
                      isActive
                        ? 'bg-indigo-600 text-white'
                        : 'text-slate-400 hover:bg-slate-800 hover:text-white',
                    ].join(' ')
                  }
                >
                  <Icon size={20} className="shrink-0" />
                  {!collapsed && <span>{label}</span>}
                </NavLink>
              )
            }

            const isUnlocked = gateKeys.some((k) => activeModules.includes(k))

            // ── Locked module ──
            if (!isUnlocked) {
              return (
                <div key={label}>
                  <button
                    type="button"
                    title={collapsed ? `${label} (locked)` : undefined}
                    onClick={() => setLockedModule(item)}
                    className={[
                      'flex w-full items-center gap-3 rounded-lg px-3 py-2 text-xs font-semibold uppercase tracking-wider',
                      'text-slate-600 hover:text-slate-400 transition-colors duration-150',
                      collapsed ? 'justify-center' : '',
                    ].join(' ')}
                  >
                    <Icon size={18} className="shrink-0" />
                    {!collapsed && (
                      <>
                        <span className="flex-1 text-left">{label}</span>
                        <Lock size={12} className="shrink-0" />
                      </>
                    )}
                  </button>
                </div>
              )
            }

            // ── Unlocked module — clickable section header; children shown when open ──
            const isModuleOpen   = !!openModules[label]
            const holdsActive    = moduleContainsPath(item, pathname)
            return (
              <div key={label} className="pt-2 first:pt-0">
                {collapsed ? (
                  <button
                    type="button"
                    title={`${label} (${isModuleOpen ? 'click to close' : 'click to open'})`}
                    onClick={() => toggleModule(label)}
                    aria-expanded={isModuleOpen}
                    className={[
                      'relative flex w-full justify-center rounded-lg px-3 py-2 transition-colors duration-150 hover:bg-slate-800 hover:text-slate-300',
                      holdsActive ? 'text-indigo-400' : 'text-slate-500',
                      isModuleOpen ? 'bg-slate-800/60' : '',
                    ].join(' ')}
                  >
                    <Icon size={18} className="shrink-0" />
                    <ChevronDown
                      size={10}
                      className={['absolute bottom-0.5 right-1 transition-transform duration-200', isModuleOpen ? 'rotate-180' : ''].join(' ')}
                    />
                  </button>
                ) : (
                  <button
                    type="button"
                    onClick={() => toggleModule(label)}
                    aria-expanded={isModuleOpen}
                    className={[
                      'flex w-full items-center gap-2 rounded-md px-3 py-1.5 transition-colors duration-150 hover:bg-slate-800',
                      holdsActive ? 'text-indigo-400' : 'text-slate-500 hover:text-slate-300',
                    ].join(' ')}
                  >
                    <Icon size={14} className="shrink-0" />
                    <span className="flex-1 text-left text-[11px] font-semibold uppercase tracking-wider">
                      {label}
                    </span>
                    <ChevronDown
                      size={14}
                      className={['shrink-0 transition-transform duration-200', isModuleOpen ? 'rotate-180' : ''].join(' ')}
                    />
                  </button>
                )}

                {/* Children — shown while the module is open (subgroups may nest, e.g. Reports → Sales Report → pages) */}
                {!collapsed && isModuleOpen && renderNavItems({
                  items: children, parentKey: label, depth: 0,
                  isSuperAdmin, userPermissions, openSubgroups, toggleSubgroup,
                })}

                {/* Collapsed sidebar: show each leaf icon of an open module (flatten all nesting levels) */}
                {collapsed && isModuleOpen && flattenLeaves(children)
                  .filter((leaf) => isNavItemVisible(leaf, isSuperAdmin, userPermissions))
                  .map(({ label: cl, to: ct, icon: CI, disabled }) => (
                  disabled ? (
                    <div
                      key={cl}
                      title={`${cl} (coming soon)`}
                      className="flex w-full cursor-not-allowed justify-center rounded-lg px-3 py-2 text-slate-700"
                    >
                      {CI
                        ? <CI size={16} className="shrink-0" />
                        : <span className="h-1.5 w-1.5 rounded-full bg-current opacity-60" />
                      }
                    </div>
                  ) : (
                    <NavLink
                      key={cl}
                      to={ct}
                      title={cl}
                      className={({ isActive }) =>
                        [
                          'flex w-full justify-center rounded-lg px-3 py-2 transition-colors duration-150',
                          isActive
                            ? 'text-indigo-400'
                            : 'text-slate-500 hover:bg-slate-800 hover:text-white',
                        ].join(' ')
                      }
                    >
                      {CI
                        ? <CI size={16} className="shrink-0" />
                        : <span className="h-1.5 w-1.5 rounded-full bg-current opacity-60" />
                      }
                    </NavLink>
                  )
                ))}
              </div>
            )
          })}
        </nav>

        {/* ── Footer: user info + sign out ── */}
        <div className="shrink-0 border-t border-slate-700/60">
          {collapsed ? (
            <div className="flex flex-col items-center gap-2 py-3">
              <span className="flex h-8 w-8 items-center justify-center rounded-full bg-indigo-600 text-xs font-bold text-white">
                {initials}
              </span>
              <button
                onClick={handleLogout}
                title="Sign out"
                className="rounded-lg p-1.5 text-slate-400 hover:bg-slate-700 hover:text-red-400 transition-colors"
              >
                <LogOut size={16} />
              </button>
            </div>
          ) : (
            <div className="flex items-center gap-2 px-3 py-3">
              <span className="flex h-8 w-8 shrink-0 items-center justify-center rounded-full bg-indigo-600 text-xs font-bold text-white">
                {initials}
              </span>
              <div className="min-w-0 flex-1">
                <p className="truncate text-sm font-semibold text-white">{displayName}</p>
                {userEmail && (
                  <p className="truncate text-[11px] text-slate-400">{userEmail}</p>
                )}
              </div>
              <button
                onClick={handleLogout}
                title="Sign out"
                className="shrink-0 rounded-lg p-1.5 text-slate-400 hover:bg-slate-700 hover:text-red-400 transition-colors"
              >
                <LogOut size={16} />
              </button>
            </div>
          )}
        </div>
      </aside>

      <UpgradeModal
        module={lockedModule}
        canSwitchOn={isSystemAdmin}
        onOpenSettings={() => { setLockedModule(null); navigate('/admin/modules') }}
        onClose={() => setLockedModule(null)}
      />
    </>
  )
}
