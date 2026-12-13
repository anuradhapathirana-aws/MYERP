import { useState } from 'react'
import { Link } from 'react-router-dom'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { AlertTriangle, ArrowRight, Plus, Truck } from 'lucide-react'
import { deleteStockTransfer, dispatchStockTransfer, getStockTransfers } from '../../api/stockTransfers'
import { getAllStores } from '../../api/stores'
import Pagination from '../../components/ui/Pagination'
import Breadcrumb from '../../components/Breadcrumb'
import TableFilter, { FilterField } from '../../components/TableFilter'
import { useTableFilter } from '../../hooks/useTableFilter'
import { usePermissions } from '../../hooks/usePermissions'
import { confirmAction, confirmDelete, showError, showSuccess } from '../../utils/alerts'
import { ViewBtn, EditBtn, DeleteBtn } from '../../components/ui/ActionButtons'
import { FILTER_INPUT_CLS, FILTER_SELECT_CLS } from '../../utils/fieldStyles'
import { TOG_STATUS_OPTIONS as STATUS_OPTIONS, TOG_STATUS_STYLES } from '../../utils/stockTransferStatus'

const CRUMBS = [
  { label: 'Inventory', to: '/inventory/products' },
  { label: 'Transfer of Goods' },
]

const INITIAL_FILTERS = { search: '', status: '', from_store_id: '', to_store_id: '', date_from: '', date_to: '', has_loss: '' }

const fmt = (n) => Number(n ?? 0).toLocaleString(undefined, { maximumFractionDigits: 4 })

export default function StockTransfersPage() {
  const [page, setPage] = useState(1)
  const queryClient     = useQueryClient()
  const { can }         = usePermissions()
  const resetPage       = () => setPage(1)

  const { open, toggle, draft, setDraft, applied, apply, clear, activeCount } = useTableFilter(INITIAL_FILTERS)

  const { data, isLoading, isError } = useQuery({
    queryKey: ['stock-transfers', page, applied],
    queryFn:  () => getStockTransfers(page, applied),
    placeholderData: (prev) => prev,
  })

  const { data: stores } = useQuery({ queryKey: ['all-stores'], queryFn: getAllStores, staleTime: 5 * 60 * 1000 })

  const invalidate = () => queryClient.invalidateQueries({ queryKey: ['stock-transfers'] })

  const deleteMutation = useMutation({
    mutationFn: deleteStockTransfer,
    onSuccess:  () => { invalidate(); showSuccess('Transfer deleted.') },
    onError:    (err) => showError(err?.response?.data?.message || 'Only a draft transfer can be deleted.'),
  })

  const dispatchMutation = useMutation({
    mutationFn: dispatchStockTransfer,
    onSuccess:  () => { invalidate(); showSuccess('Dispatched — stock is now in transit.') },
    onError:    (err) => showError(err?.response?.data?.message || 'Dispatch failed.'),
  })

  const handleDelete = async (r) => {
    if (await confirmDelete(r.transfer_no)) deleteMutation.mutate(r.id)
  }

  const handleDispatch = async (r) => {
    const ok = await confirmAction({
      title: `Dispatch ${r.transfer_no}?`,
      message: `Stock leaves ${r.from_store?.name ?? 'the source store'} now and is in transit until ${r.to_store?.name ?? 'the destination'} receives it. A dispatched transfer cannot be cancelled.`,
      confirmText: 'Yes, Dispatch',
      confirmColor: '#d97706',
    })
    if (ok) dispatchMutation.mutate(r.id)
  }

  const setF = (k, v) => setDraft((d) => ({ ...d, [k]: v }))
  const meta = data?.meta
  const rows = data?.data ?? []

  return (
    <div className="w-full">
      <div className="flex items-start justify-between">
        <div>
          <h1 className="text-xl font-bold leading-none text-slate-800">Transfer of Goods</h1>
          <Breadcrumb crumbs={CRUMBS} />
        </div>
        {can('create_stock_transfers') && (
          <Link
            to="/inventory/stock-transfers/create"
            className="flex items-center gap-1.5 rounded-lg bg-indigo-600 px-3 py-1.5 text-sm font-semibold text-white transition-colors hover:bg-indigo-700"
          >
            <Plus size={14} strokeWidth={2.5} />
            New Transfer
          </Link>
        )}
      </div>

      <TableFilter open={open} onToggle={toggle} onApply={() => apply(resetPage)} onClear={() => clear(resetPage)} activeCount={activeCount}>
        <FilterField label="Search">
          <input className={FILTER_INPUT_CLS} placeholder="TOG No or remarks…" value={draft.search} onChange={(e) => setF('search', e.target.value)} />
        </FilterField>
        <FilterField label="Status">
          <select className={FILTER_SELECT_CLS} value={draft.status} onChange={(e) => setF('status', e.target.value)}>
            <option value="">All statuses</option>
            {STATUS_OPTIONS.map((s) => <option key={s.value} value={s.value}>{s.label}</option>)}
          </select>
        </FilterField>
        <FilterField label="From Store">
          <select className={FILTER_SELECT_CLS} value={draft.from_store_id} onChange={(e) => setF('from_store_id', e.target.value)}>
            <option value="">Any</option>
            {(stores ?? []).map((s) => <option key={s.id} value={s.id}>{s.store_name}</option>)}
          </select>
        </FilterField>
        <FilterField label="To Store">
          <select className={FILTER_SELECT_CLS} value={draft.to_store_id} onChange={(e) => setF('to_store_id', e.target.value)}>
            <option value="">Any</option>
            {(stores ?? []).map((s) => <option key={s.id} value={s.id}>{s.store_name}</option>)}
          </select>
        </FilterField>
        <FilterField label="Date From">
          <input type="date" className={FILTER_INPUT_CLS} value={draft.date_from} onChange={(e) => setF('date_from', e.target.value)} />
        </FilterField>
        <FilterField label="Date To">
          <input type="date" className={FILTER_INPUT_CLS} value={draft.date_to} onChange={(e) => setF('date_to', e.target.value)} />
        </FilterField>
        <FilterField label="Transit Loss">
          <select className={FILTER_SELECT_CLS} value={draft.has_loss} onChange={(e) => setF('has_loss', e.target.value)}>
            <option value="">All</option>
            <option value="1">With loss only</option>
          </select>
        </FilterField>
      </TableFilter>

      <div className="mt-2 overflow-hidden rounded-lg border border-slate-200 bg-white shadow-sm">
        {isLoading && <div className="flex items-center justify-center py-14 text-sm text-slate-400">Loading…</div>}
        {isError && <div className="flex items-center justify-center py-14 text-sm text-red-500">Failed to load transfers.</div>}

        {!isLoading && !isError && (
          <>
            <div className="max-h-[calc(100vh-14rem)] overflow-auto">
              <table className="w-full text-xs">
                <thead className="sticky top-0 z-10">
                  <tr className="border-b border-slate-200 bg-slate-50 text-left font-semibold uppercase tracking-wider text-slate-500">
                    <th className="w-8 px-3 py-2">#</th>
                    <th className="w-32 px-3 py-2">TOG No</th>
                    <th className="w-24 px-3 py-2">Date</th>
                    <th className="px-3 py-2">From</th>
                    <th className="w-6 px-0 py-2"></th>
                    <th className="px-3 py-2">To</th>
                    <th className="w-14 px-3 py-2 text-right">Lines</th>
                    <th className="w-24 px-3 py-2 text-right">Loss</th>
                    <th className="w-24 px-3 py-2">Status</th>
                    <th className="sticky right-0 w-32 bg-slate-50 px-3 py-2 text-right">Actions</th>
                  </tr>
                </thead>
                <tbody className="divide-y divide-slate-100">
                  {rows.length === 0 ? (
                    <tr>
                      <td colSpan={10} className="px-4 py-12 text-center text-sm text-slate-400">
                        {activeCount > 0 ? 'No transfers match the current filters.' : 'No transfers yet.'}
                      </td>
                    </tr>
                  ) : rows.map((r, i) => (
                    <tr key={r.id} className="group transition-colors hover:bg-slate-50">
                      <td className="px-3 py-2 text-slate-400">{(page - 1) * (meta?.per_page ?? 50) + i + 1}</td>
                      <td className="px-3 py-2 font-mono font-medium text-indigo-600">
                        <Link to={`/inventory/stock-transfers/${r.id}`} className="hover:underline">{r.transfer_no}</Link>
                      </td>
                      <td className="px-3 py-2 text-slate-600">{r.transfer_date}</td>
                      <td className="max-w-48 truncate px-3 py-2 text-slate-700" title={`${r.from_store?.name} · ${r.from_location?.name}`}>
                        {r.from_store?.name} <span className="text-[10px] text-slate-400">· {r.from_location?.name}</span>
                      </td>
                      <td className="px-0 py-2 text-slate-300"><ArrowRight size={12} /></td>
                      <td className="max-w-48 truncate px-3 py-2 text-slate-700" title={`${r.to_store?.name} · ${r.to_location?.name}`}>
                        {r.to_store?.name} <span className="text-[10px] text-slate-400">· {r.to_location?.name}</span>
                      </td>
                      <td className="px-3 py-2 text-right tabular-nums text-slate-600">{r.items_count}</td>
                      <td className="px-3 py-2 text-right tabular-nums">
                        {r.short_quantity_total > 0
                          ? <span className="inline-flex items-center gap-1 font-semibold text-red-600" title={r.short_reason ?? ''}><AlertTriangle size={11} />{fmt(r.short_quantity_total)}</span>
                          : <span className="text-slate-300">—</span>}
                      </td>
                      <td className="px-3 py-2">
                        <span className={`inline-flex items-center rounded-full px-2 py-0.5 text-[10px] font-semibold ${TOG_STATUS_STYLES[r.status] ?? 'bg-slate-100 text-slate-500'}`}>
                          {r.status_label}
                        </span>
                      </td>
                      <td className="sticky right-0 bg-white px-3 py-2 group-hover:bg-slate-50">
                        <div className="flex items-center justify-end gap-1">
                          <ViewBtn to={`/inventory/stock-transfers/${r.id}`} />
                          {r.status === 'draft' && can('edit_stock_transfers') && (
                            <EditBtn to={`/inventory/stock-transfers/${r.id}/edit`} />
                          )}
                          {r.status === 'draft' && can('dispatch_stock_transfers') && (
                            <button
                              type="button"
                              title="Dispatch"
                              onClick={() => handleDispatch(r)}
                              disabled={dispatchMutation.isPending}
                              className="inline-flex items-center justify-center rounded-lg bg-amber-50 p-1.5 text-amber-600 transition-colors hover:bg-amber-100 disabled:opacity-50"
                            >
                              <Truck size={14} strokeWidth={2} />
                            </button>
                          )}
                          {r.status === 'draft' && can('delete_stock_transfers') && (
                            <DeleteBtn onClick={() => handleDelete(r)} disabled={deleteMutation.isPending} />
                          )}
                        </div>
                      </td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
            <Pagination meta={meta} page={page} onPageChange={setPage} />
          </>
        )}
      </div>
    </div>
  )
}
