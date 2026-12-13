import { useMemo, useState } from 'react'
import { useQuery } from '@tanstack/react-query'
import { Boxes, RefreshCw, Search, X } from 'lucide-react'
import { getTransferableRolls } from '../../api/stockTransfers'

const fmt = (n, d = 4) => Number(n ?? 0).toLocaleString(undefined, { minimumFractionDigits: d, maximumFractionDigits: d })

/**
 * Pick whole rolls of a product to move on a Transfer of Goods. Only rolls that
 * are in stock at the source store/location are listed; dispatch re-checks this.
 */
export default function TransferRollPickerModal({
  product,          // { id, name, product_code, base_unit_symbol }
  storeId,
  locationId,
  selectedIds,      // Set of roll ids already on the transfer
  onApply,          // (rolls: [{ id, piece_code, roll_no, weight, color, batch_no }]) => void
  onClose,
}) {
  const [filter, setFilter] = useState('')
  const [picked, setPicked] = useState(() => new Set(selectedIds))

  const { data, isLoading, isError } = useQuery({
    queryKey: ['tog-available-rolls', product.id, storeId, locationId],
    queryFn:  () => getTransferableRolls({ productId: product.id, storeId, locationId }),
    staleTime: 0,
  })

  const rolls = useMemo(() => data ?? [], [data])
  const term = filter.trim().toLowerCase()
  const visible = term
    ? rolls.filter((r) => `${r.roll_no ?? ''} ${r.piece_code ?? ''} ${r.color ?? ''}`.toLowerCase().includes(term))
    : rolls

  const toggle = (id) => setPicked((prev) => {
    const next = new Set(prev)
    if (next.has(id)) next.delete(id); else next.add(id)
    return next
  })

  const allVisiblePicked = visible.length > 0 && visible.every((r) => picked.has(r.id))
  const toggleAll = () => setPicked((prev) => {
    const next = new Set(prev)
    visible.forEach((r) => (allVisiblePicked ? next.delete(r.id) : next.add(r.id)))
    return next
  })

  const chosen = rolls.filter((r) => picked.has(r.id))
  const total  = chosen.reduce((s, r) => s + Number(r.weight || 0), 0)

  return (
    <div className="fixed inset-0 z-50 flex items-center justify-center bg-black/40 p-4">
      <div className="flex max-h-[90vh] w-full max-w-2xl flex-col rounded-xl border border-slate-200 bg-white shadow-2xl">
        <div className="flex items-center justify-between rounded-t-xl border-b border-indigo-100 bg-indigo-50 px-4 py-2">
          <div className="flex items-center gap-2">
            <Boxes size={14} className="text-indigo-600" />
            <div>
              <h2 className="text-xs font-bold text-indigo-700">Select Rolls to Transfer — {product.name}</h2>
              <p className="text-[10px] text-indigo-400">
                <span className="font-mono">{product.product_code}</span> · Rolls move whole · weights in {product.base_unit_symbol || 'the stocking UOM'}
              </p>
            </div>
          </div>
          <button type="button" onClick={onClose} className="rounded p-1 text-indigo-400 transition-colors hover:bg-indigo-100 hover:text-indigo-600">
            <X size={14} />
          </button>
        </div>

        <div className="flex items-center gap-2 border-b border-slate-100 px-4 py-2">
          <div className="flex items-center gap-1 rounded border border-slate-200 bg-slate-50 px-1.5 py-0.5">
            <Search size={11} className="shrink-0 text-slate-400" />
            <input
              autoFocus
              type="text"
              value={filter}
              onChange={(e) => setFilter(e.target.value)}
              placeholder="Scan or filter by roll no, code, colour…"
              className="w-64 bg-transparent text-xs text-slate-700 outline-none placeholder-slate-400"
            />
          </div>
        </div>

        <div className="min-h-32 flex-1 overflow-y-auto">
          {isLoading && (
            <div className="flex items-center justify-center gap-2 py-10 text-xs text-slate-400">
              <RefreshCw size={12} className="animate-spin" /> Loading rolls…
            </div>
          )}
          {isError && <div className="py-10 text-center text-xs text-red-500">Failed to load rolls.</div>}
          {!isLoading && !isError && rolls.length === 0 && (
            <div className="py-10 text-center text-xs text-slate-400">No in-stock rolls of this product in the source store.</div>
          )}
          {!isLoading && !isError && rolls.length > 0 && (
            <table className="w-full text-xs">
              <thead className="sticky top-0 bg-slate-50">
                <tr className="border-b border-slate-200 text-left text-[10px] font-bold uppercase tracking-wider text-slate-500">
                  <th className="w-8 px-3 py-1.5">
                    <input type="checkbox" checked={allVisiblePicked} onChange={toggleAll} className="h-3.5 w-3.5 rounded border-slate-300 text-indigo-600" />
                  </th>
                  <th className="px-2 py-1.5">Roll No</th>
                  <th className="px-2 py-1.5">Piece Code</th>
                  <th className="px-2 py-1.5">Colour</th>
                  <th className="px-2 py-1.5">Batch</th>
                  <th className="px-2 py-1.5 text-right">Weight</th>
                  <th className="px-2 py-1.5">GRN</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-slate-100">
                {visible.map((r) => (
                  <tr key={r.id} onClick={() => toggle(r.id)} className={`cursor-pointer transition-colors hover:bg-slate-50 ${picked.has(r.id) ? 'bg-indigo-50/60' : ''}`}>
                    <td className="px-3 py-1">
                      <input type="checkbox" readOnly checked={picked.has(r.id)} className="h-3.5 w-3.5 rounded border-slate-300 text-indigo-600" />
                    </td>
                    <td className="px-2 py-1 font-medium text-slate-700">{r.roll_no || '—'}</td>
                    <td className="px-2 py-1 font-mono text-slate-500">{r.piece_code}</td>
                    <td className="px-2 py-1 text-slate-600">{r.color || '—'}</td>
                    <td className="px-2 py-1 font-mono text-[10px] text-slate-500">{r.batch_no || '—'}</td>
                    <td className="px-2 py-1 text-right tabular-nums text-slate-700">{fmt(r.weight)}</td>
                    <td className="px-2 py-1 font-mono text-[10px] text-slate-400">{r.grn_no || '—'}</td>
                  </tr>
                ))}
              </tbody>
            </table>
          )}
        </div>

        <div className="flex items-center justify-between gap-2 rounded-b-xl border-t border-slate-100 bg-slate-50/60 px-4 py-2">
          <span className="text-xs text-slate-500">
            Selected: <span className="font-bold text-slate-700">{chosen.length} roll{chosen.length !== 1 ? 's' : ''}</span>
            {' '}· <span className="font-bold tabular-nums text-slate-700">{fmt(total)} {product.base_unit_symbol}</span>
          </span>
          <div className="flex items-center gap-2">
            <button type="button" onClick={onClose} className="rounded border border-slate-300 bg-white px-3 py-1.5 text-xs font-bold text-slate-600 transition-all hover:bg-slate-50">
              Cancel
            </button>
            <button type="button" onClick={() => onApply(chosen)} className="rounded bg-indigo-600 px-4 py-1.5 text-xs font-bold text-white shadow-sm transition-all hover:bg-indigo-700">
              Apply Selection
            </button>
          </div>
        </div>
      </div>
    </div>
  )
}
