import { useMemo, useRef, useState } from 'react'
import { useNavigate, useParams } from 'react-router-dom'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import {
  AlertTriangle, ArrowRight, Ban, Boxes, CheckCheck, ClipboardEdit, MapPin, PackageCheck,
  Plus, RefreshCw, Save, Trash2, Truck, X,
} from 'lucide-react'
import {
  cancelStockTransfer, createStockTransfer, deleteStockTransfer, dispatchAndReceiveStockTransfer,
  dispatchStockTransfer, getNextStockTransferNo, getStockTransfer, receiveStockTransfer, updateStockTransfer,
} from '../../api/stockTransfers'
import { getAllProducts } from '../../api/products'
import { getAllStores } from '../../api/stores'
import { getAllLocations } from '../../api/locations'
import { getAllUnitTypesFlat } from '../../api/unitTypes'
import { getColourStock } from '../../api/stock'
import { getProductVariants } from '../../api/variants'
import VariantSelect from '../../components/inventory/VariantSelect'
import TransferRollPickerModal from '../../components/inventory/TransferRollPickerModal'
import Breadcrumb from '../../components/Breadcrumb'
import { usePermissions } from '../../hooks/usePermissions'
import { confirmAction, confirmDelete, showError, showSuccess } from '../../utils/alerts'
import { INPUT_CLS, INPUT_ERR_CLS, LABEL_CLS, SELECT_CLS, SELECT_ERR_CLS, TEXTAREA_CLS } from '../../utils/fieldStyles'
import { TOG_STATUS_STYLES } from '../../utils/stockTransferStatus'

const fmt = (n, d = 4) => Number(n ?? 0).toLocaleString(undefined, { minimumFractionDigits: 0, maximumFractionDigits: d })
const today = () => new Date().toISOString().slice(0, 10)
let keySeq = 0
const newKey = () => `l${++keySeq}`

const CELL_INPUT = 'block w-full rounded border-2 border-slate-200 bg-slate-50 px-1.5 py-0.5 text-right text-xs text-slate-800 outline-none transition-all focus:border-indigo-500 focus:bg-white'
const CELL_INPUT_ERR = 'block w-full rounded border-2 border-red-300 bg-red-50/40 px-1.5 py-0.5 text-right text-xs text-slate-800 outline-none focus:border-red-500 focus:bg-white'
const CELL_SELECT = 'block w-full rounded border-2 border-slate-200 bg-slate-50 px-1.5 py-0.5 text-xs text-slate-800 outline-none transition-all focus:border-indigo-500 focus:bg-white cursor-pointer'

/**
 * One quantity-tracked line: picks the variant or colour (when the product has
 * them) and shows what the source store/location holds of it.
 */
function QtyLineCells({ line, product, storeId, locationId, editable, error, onChange, qtyRef, onEnter }) {
  const ready = Boolean(storeId && locationId)

  const { data: variants } = useQuery({
    queryKey: ['variant-stock', line.product_id, storeId, locationId],
    queryFn:  () => getProductVariants(line.product_id, { storeId, locationId }),
    enabled:  editable && ready,
  })
  const { data: colours } = useQuery({
    queryKey: ['colour-stock', line.product_id, storeId, locationId],
    queryFn:  () => getColourStock(line.product_id, { storeId, locationId }),
    enabled:  editable && ready,
  })

  const hasVariants = (variants?.length ?? 0) > 0
  const colourRows  = (colours ?? []).filter((c) => c.attribute_id != null)

  let available = null
  if (hasVariants) {
    available = line.variant_id ? Number(variants.find((v) => String(v.id) === String(line.variant_id))?.stock ?? 0) : null
  } else if (colours) {
    available = line.attribute_id
      ? colours.filter((c) => String(c.attribute_id) === String(line.attribute_id)).reduce((s, c) => s + Number(c.quantity || 0), 0)
      : colours.reduce((s, c) => s + Number(c.quantity || 0), 0)
  }
  const over = available != null && Number(line.quantity || 0) > available + 1e-9

  return (
    <>
      <td className="px-2 py-1">
        {!editable ? (
          <span className="text-slate-600">
            {line.variant_label || line.color || (line.batch_no ? '' : '—')}
            {line.batch_no && <span className="ml-1 rounded bg-amber-50 px-1 font-mono text-[10px] text-amber-700" title="Batch">{line.batch_no}</span>}
          </span>
        ) : hasVariants ? (
          <VariantSelect
            options={variants}
            value={line.variant_id}
            onChange={(v) => onChange({ variant_id: v ? v.id : '', attribute_id: v?.attribute_id ?? '', variant_label: v?.variant_label ?? '' })}
            error={Boolean(error?.variant_id)}
            showStock
          />
        ) : colourRows.length > 0 ? (
          <select
            className={error?.attribute_id ? `${CELL_SELECT} !border-red-300 !bg-red-50/40` : CELL_SELECT}
            value={line.attribute_id}
            onChange={(e) => onChange({ attribute_id: e.target.value, color: colourRows.find((c) => String(c.attribute_id) === e.target.value)?.color ?? '' })}
          >
            <option value="">Select colour…</option>
            {colourRows.map((c) => <option key={c.attribute_id} value={c.attribute_id}>{c.color} ({fmt(c.quantity, 2)})</option>)}
          </select>
        ) : <span className="italic text-slate-300">—</span>}
        {(error?.variant_id || error?.attribute_id) && <p className="mt-0.5 text-[10px] text-red-500">{error.variant_id || error.attribute_id}</p>}
      </td>
      <td className={`px-2 py-1 text-right tabular-nums ${over ? 'font-semibold text-red-600' : 'text-slate-500'}`}>
        {editable ? (ready ? (available != null ? fmt(available) : '—') : <span className="text-[10px] text-slate-300">select source</span>) : ''}
      </td>
      <td className="px-2 py-1">
        {editable ? (
          <input
            ref={qtyRef}
            type="number" min="0" step="0.0001"
            className={error?.quantity || over ? CELL_INPUT_ERR : CELL_INPUT}
            value={line.quantity}
            onChange={(e) => onChange({ quantity: e.target.value })}
            onKeyDown={(e) => { if (e.key === 'Enter') { e.preventDefault(); onEnter?.() } }}
            title={over ? 'More than the source store holds' : undefined}
          />
        ) : <span className="block text-right tabular-nums text-slate-700">{fmt(line.quantity)}</span>}
        {error?.quantity && <p className="mt-0.5 text-[10px] text-red-500">{error.quantity}</p>}
      </td>
      <td className="px-2 py-1 text-slate-500">{product?.unit_symbol ?? ''}</td>
    </>
  )
}

export default function StockTransferFormPage() {
  const { id } = useParams()
  const isNew = !id
  const navigate = useNavigate()
  const queryClient = useQueryClient()
  const { can } = usePermissions()

  const [header, setHeader] = useState({
    transfer_date: today(), from_store_id: '', from_location_id: '', to_store_id: '', to_location_id: '', remarks: '',
  })
  const [lines, setLines] = useState([])
  const [errors, setErrors] = useState({})
  const [addProductId, setAddProductId] = useState('')
  const [rollPickerFor, setRollPickerFor] = useState(null)
  const [received, setReceived] = useState({})        // item id → received qty (base UOM)
  const [shortReason, setShortReason] = useState('')
  const addRef = useRef(null)
  const qtyRefs = useRef({})

  const { data: existing, isLoading: loadingExisting } = useQuery({
    queryKey: ['stock-transfer', id],
    queryFn:  () => getStockTransfer(id).then((r) => r.data),
    enabled:  !isNew,
  })
  const { data: nextNo } = useQuery({ queryKey: ['stock-transfer-next-no'], queryFn: getNextStockTransferNo, enabled: isNew, staleTime: 0 })
  const { data: products } = useQuery({ queryKey: ['all-products'], queryFn: getAllProducts, staleTime: 5 * 60 * 1000 })
  const { data: stores }   = useQuery({ queryKey: ['all-stores'], queryFn: getAllStores, staleTime: 5 * 60 * 1000 })
  const { data: locations } = useQuery({ queryKey: ['all-locations'], queryFn: () => getAllLocations().then((r) => r.data ?? r), staleTime: 5 * 60 * 1000 })
  const { data: units } = useQuery({ queryKey: ['all-unit-types-flat'], queryFn: getAllUnitTypesFlat, staleTime: 10 * 60 * 1000 })

  const status     = existing?.status ?? 'draft'
  const editable   = isNew || (status === 'draft' && can('edit_stock_transfers'))
  const receiving  = status === 'dispatched' && can('receive_stock_transfers')

  const productMap = useMemo(() => {
    const unitSym = new Map((units ?? []).map((u) => [u.id, u.symbol]))
    return new Map((products ?? []).map((p) => [p.id, { ...p, unit_symbol: unitSym.get(p.base_unit_type_id) ?? '' }]))
  }, [products, units])

  // Load a saved transfer into the form whenever a new copy arrives from the
  // server (adjusting state during render — no effect, no extra paint).
  const [loadedFrom, setLoadedFrom] = useState(null)
  if (existing && existing !== loadedFrom) {
    setLoadedFrom(existing)
    setHeader({
      transfer_date: existing.transfer_date ?? today(),
      from_store_id: existing.from_store_id ?? '',
      from_location_id: existing.from_location_id ?? '',
      to_store_id: existing.to_store_id ?? '',
      to_location_id: existing.to_location_id ?? '',
      remarks: existing.remarks ?? '',
    })
    setLines((existing.items ?? []).map((it) => ({
      _key: newKey(),
      id: it.id,
      product_id: it.product_id,
      variant_id: it.variant_id ?? '',
      variant_label: it.variant?.name ?? '',
      attribute_id: it.attribute_id ?? '',
      color: it.color ?? '',
      quantity: it.quantity,
      base_quantity: it.base_quantity,
      received_quantity: it.received_quantity,
      short_quantity: it.short_quantity,
      unit_cost: it.unit_cost,
      unit_symbol: it.product?.base_unit_symbol ?? it.unit?.symbol ?? '',
      product_name: it.product?.name,
      product_code: it.product?.product_code,
      grn_item_piece_id: it.grn_item_piece_id,
      piece_code: it.piece?.piece_code,
      roll_no: it.piece?.roll_no,
      batch_no: it.batch?.batch_no,
    })))
    setReceived(Object.fromEntries((existing.items ?? []).map((it) => [it.id, String(it.base_quantity)])))
  }

  const storeById = useMemo(() => new Map((stores ?? []).map((s) => [String(s.id), s])), [stores])

  // A store that belongs to a location brings its location along.
  const setStore = (side, storeId) => {
    const store = storeById.get(String(storeId))
    setHeader((h) => ({
      ...h,
      [`${side}_store_id`]: storeId,
      [`${side}_location_id`]: store?.location_id ?? h[`${side}_location_id`],
    }))
    if (side === 'from') {
      // Rolls and balances are per source position: rolls picked elsewhere no longer apply.
      setLines((ls) => ls.filter((l) => !l.grn_item_piece_id))
    }
  }

  const sameSite = header.from_location_id && String(header.from_location_id) === String(header.to_location_id)

  // ── Lines ────────────────────────────────────────────────────────────────
  const updateLine = (key, patch) => setLines((ls) => ls.map((l) => (l._key === key ? { ...l, ...patch } : l)))
  const removeLine = (key) => setLines((ls) => ls.filter((l) => l._key !== key))

  const addProduct = (productId) => {
    setAddProductId('')
    const product = productMap.get(Number(productId))
    if (!product) return
    // No tracking set means roll-tracked (Product::isRollTracked()).
    if (product.stock_tracking !== 'quantity') {
      if (!header.from_store_id || !header.from_location_id) {
        showError('Select the source store and location first — rolls are picked from there.')
        return
      }
      setRollPickerFor(product)
      return
    }
    const key = newKey()
    setLines((ls) => [...ls, { _key: key, product_id: product.id, variant_id: '', attribute_id: '', quantity: '' }])
    setTimeout(() => qtyRefs.current[key]?.focus(), 50)
  }

  const applyRolls = (product, rolls) => {
    setLines((ls) => {
      const others = ls.filter((l) => !(l.grn_item_piece_id && l.product_id === product.id))
      return [...others, ...rolls.map((r) => ({
        _key: newKey(),
        product_id: product.id,
        grn_item_piece_id: r.id,
        piece_code: r.piece_code,
        roll_no: r.roll_no,
        color: r.color,
        batch_no: r.batch_no,
        quantity: r.weight,
      }))]
    })
    setRollPickerFor(null)
  }

  const lineErrors = (index) => {
    const pick = (f) => errors[`items.${index}.${f}`]?.[0]
    return { quantity: pick('quantity'), variant_id: pick('variant_id'), attribute_id: pick('attribute_id'), grn_item_piece_id: pick('grn_item_piece_id'), product_id: pick('product_id') }
  }

  // ── Mutations ────────────────────────────────────────────────────────────
  const afterChange = (msg) => (res) => {
    showSuccess(msg)
    queryClient.invalidateQueries({ queryKey: ['stock-transfers'] })
    queryClient.invalidateQueries({ queryKey: ['stock-transfer', id] })
    return res
  }
  const onErr = (fallback) => (err) => {
    const resp = err?.response?.data
    if (resp?.errors) setErrors(resp.errors)
    showError(resp?.message || fallback)
  }

  const saveMutation = useMutation({
    mutationFn: (payload) => (isNew ? createStockTransfer(payload) : updateStockTransfer(id, payload)),
    onSuccess: (res) => {
      setErrors({})
      showSuccess(isNew ? `Transfer ${res.data.transfer_no} saved as draft.` : 'Transfer updated.')
      queryClient.invalidateQueries({ queryKey: ['stock-transfers'] })
      if (isNew) navigate(`/inventory/stock-transfers/${res.data.id}/edit`, { replace: true })
      else queryClient.invalidateQueries({ queryKey: ['stock-transfer', id] })
    },
    onError: onErr('Failed to save transfer.'),
  })
  const dispatchMutation = useMutation({ mutationFn: () => dispatchStockTransfer(id), onSuccess: afterChange('Dispatched — stock is now in transit.'), onError: onErr('Dispatch failed.') })
  const oneStepMutation  = useMutation({ mutationFn: () => dispatchAndReceiveStockTransfer(id), onSuccess: afterChange('Transferred — stock moved to the destination store.'), onError: onErr('Transfer failed.') })
  const receiveMutation  = useMutation({ mutationFn: (payload) => receiveStockTransfer(id, payload), onSuccess: afterChange('Received — stock added to the destination store.'), onError: onErr('Receive failed.') })
  const cancelMutation   = useMutation({ mutationFn: () => cancelStockTransfer(id), onSuccess: afterChange('Transfer cancelled.'), onError: onErr('Cancel failed.') })
  const deleteMutation   = useMutation({
    mutationFn: () => deleteStockTransfer(id),
    onSuccess: () => { showSuccess('Transfer deleted.'); queryClient.invalidateQueries({ queryKey: ['stock-transfers'] }); navigate('/inventory/stock-transfers') },
    onError: onErr('Delete failed.'),
  })

  const busy = saveMutation.isPending || dispatchMutation.isPending || oneStepMutation.isPending
    || receiveMutation.isPending || cancelMutation.isPending || deleteMutation.isPending

  const handleSave = () => {
    const missing = {}
    if (!header.transfer_date) missing.transfer_date = ['Required.']
    if (!header.from_store_id) missing.from_store_id = ['Required.']
    if (!header.from_location_id) missing.from_location_id = ['Required.']
    if (!header.to_store_id) missing.to_store_id = ['Required.']
    if (!header.to_location_id) missing.to_location_id = ['Required.']
    lines.forEach((l, i) => {
      if (!l.grn_item_piece_id && !(Number(l.quantity) > 0)) missing[`items.${i}.quantity`] = ['Enter a quantity.']
    })
    if (lines.length === 0) missing.items = ['Add at least one line.']
    if (Object.keys(missing).length) { setErrors(missing); showError('Please complete the highlighted fields.'); return }

    saveMutation.mutate({
      ...header,
      remarks: header.remarks || null,
      items: lines.map((l) => (l.grn_item_piece_id
        ? { product_id: l.product_id, grn_item_piece_id: l.grn_item_piece_id }
        : { product_id: l.product_id, variant_id: l.variant_id || null, attribute_id: l.attribute_id || null, quantity: l.quantity })),
    })
  }

  const handleDispatch = async () => {
    if (await confirmAction({
      title: `Dispatch ${existing?.transfer_no}?`,
      message: 'Stock leaves the source store now and stays in transit until the destination receives it. A dispatched transfer cannot be cancelled.',
      confirmText: 'Yes, Dispatch', confirmColor: '#d97706',
    })) dispatchMutation.mutate()
  }
  const handleOneStep = async () => {
    if (await confirmAction({
      title: `Transfer ${existing?.transfer_no} now?`,
      message: 'Both stores are in the same location: stock leaves the source and is received at the destination in one step.',
      confirmText: 'Yes, Transfer',
    })) oneStepMutation.mutate()
  }
  const handleCancel = async () => {
    if (await confirmAction({
      title: `Cancel ${existing?.transfer_no}?`, message: 'The transfer is closed without moving any stock.',
      confirmText: 'Yes, Cancel It', confirmColor: '#ef4444', icon: 'warning',
    })) cancelMutation.mutate()
  }
  const handleDelete = async () => { if (await confirmDelete(existing?.transfer_no)) deleteMutation.mutate() }

  // Receiving: what arrived vs what was sent.
  const shortLines = lines.filter((l) => l.id && Number(received[l.id] ?? l.base_quantity) < Number(l.base_quantity) - 1e-9)
  const totalShort = shortLines.reduce((s, l) => s + (Number(l.base_quantity) - Number(received[l.id] ?? 0)), 0)

  const handleReceive = async () => {
    if (shortLines.length && !shortReason.trim()) {
      setErrors({ short_reason: ['Enter why the goods were short.'] })
      showError('Enter the reason for the shortage.')
      return
    }
    if (!(await confirmAction({
      title: `Receive ${existing?.transfer_no}?`,
      message: shortLines.length
        ? `${shortLines.length} line(s) are short (${fmt(totalShort)} in total). The shortage is recorded as transit loss and cannot be received later.`
        : 'All dispatched goods are added to the destination store.',
      confirmText: 'Yes, Receive', icon: shortLines.length ? 'warning' : 'question',
    }))) return
    receiveMutation.mutate({
      items: lines.filter((l) => l.id).map((l) => ({ id: l.id, received_quantity: Number(received[l.id] ?? l.base_quantity) })),
      short_reason: shortLines.length ? shortReason.trim() : null,
    })
  }

  const showCost = lines.some((l) => l.unit_cost != null)
  const showReceipt = status === 'received'

  const CRUMBS = [
    { label: 'Inventory', to: '/inventory/products' },
    { label: 'Transfer of Goods', to: '/inventory/stock-transfers' },
    { label: isNew ? 'New Transfer' : (existing?.transfer_no ?? 'Loading…') },
  ]

  if (!isNew && loadingExisting) {
    return <div className="flex items-center justify-center py-20 text-sm text-slate-400"><RefreshCw size={14} className="mr-2 animate-spin" /> Loading…</div>
  }

  const locationName = (lid) => (locations ?? []).find((l) => String(l.id) === String(lid))?.location_name ?? ''
  const err = (f) => errors[f]?.[0]

  const routeSelect = (side) => {
    const storeKey = `${side}_store_id`
    const locKey = `${side}_location_id`
    const store = storeById.get(String(header[storeKey]))
    return (
      <>
        <div>
          <label className={LABEL_CLS}>{side === 'from' ? 'From Store *' : 'To Store *'}</label>
          <select className={err(storeKey) ? SELECT_ERR_CLS : SELECT_CLS} value={header[storeKey]} disabled={!editable}
            onChange={(e) => setStore(side, e.target.value)}>
            <option value="">Select store…</option>
            {(stores ?? []).map((s) => <option key={s.id} value={s.id}>{s.store_name}</option>)}
            {!editable && existing && !storeById.has(String(header[storeKey])) && (
              <option value={header[storeKey]}>{existing[`${side}_store`]?.name}</option>
            )}
          </select>
          {err(storeKey) && <p className="mt-0.5 text-[10px] text-red-500">{err(storeKey)}</p>}
        </div>
        <div>
          <label className={LABEL_CLS}>{side === 'from' ? 'From Location *' : 'To Location *'}</label>
          <select className={err(locKey) ? SELECT_ERR_CLS : SELECT_CLS} value={header[locKey]}
            disabled={!editable || Boolean(store?.location_id)}
            onChange={(e) => setHeader((h) => ({ ...h, [locKey]: e.target.value }))}>
            <option value="">Select location…</option>
            {(locations ?? []).map((l) => <option key={l.id} value={l.id}>{l.location_name ?? l.name}</option>)}
          </select>
          {err(locKey) && <p className="mt-0.5 text-[10px] text-red-500">{err(locKey)}</p>}
        </div>
      </>
    )
  }

  return (
    <div className="w-full">
      <div className="flex items-start justify-between">
        <div>
          <h1 className="text-xl font-bold leading-none text-slate-800">
            {isNew ? 'New Transfer of Goods' : existing?.transfer_no}
          </h1>
          <Breadcrumb crumbs={CRUMBS} />
        </div>
        {!isNew && existing && (
          <span className={`inline-flex items-center rounded-full px-2.5 py-1 text-xs font-semibold ${TOG_STATUS_STYLES[status] ?? 'bg-slate-100 text-slate-500'}`}>
            {existing.status_label}
          </span>
        )}
      </div>

      {existing?.short_reason && (
        <div className="mt-2 flex items-start gap-2 rounded-lg border border-red-200 bg-red-50 px-3 py-1.5 text-xs text-red-700">
          <AlertTriangle size={14} className="mt-px shrink-0" />
          <div><span className="font-bold">Transit loss:</span> {existing.short_reason}</div>
        </div>
      )}

      <div className="mt-2 grid grid-cols-1 gap-2 lg:grid-cols-3">
        {/* ── Document ─────────────────────────────────────────── */}
        <div className="overflow-hidden rounded-lg border border-slate-200 bg-white shadow-sm">
          <div className="flex items-center gap-1.5 border-b border-indigo-100 bg-indigo-50 px-3 py-1.5 text-indigo-700">
            <ClipboardEdit size={13} /><h2 className="text-xs font-bold">Document</h2>
          </div>
          <div className="grid grid-cols-2 gap-2 p-2">
            <div>
              <label className={LABEL_CLS}>TOG No</label>
              <input className={`${INPUT_CLS} font-mono`} value={isNew ? (nextNo ?? '…') : existing?.transfer_no ?? ''} disabled readOnly />
            </div>
            <div>
              <label className={LABEL_CLS}>Date *</label>
              <input type="date" className={err('transfer_date') ? INPUT_ERR_CLS : INPUT_CLS} value={header.transfer_date} disabled={!editable}
                onChange={(e) => setHeader((h) => ({ ...h, transfer_date: e.target.value }))} />
            </div>
            <div className="col-span-2">
              <label className={LABEL_CLS}>Remarks</label>
              <textarea rows={2} className={TEXTAREA_CLS} value={header.remarks} disabled={!editable}
                onChange={(e) => setHeader((h) => ({ ...h, remarks: e.target.value }))} />
            </div>
          </div>
        </div>

        {/* ── Route ────────────────────────────────────────────── */}
        <div className="overflow-hidden rounded-lg border border-slate-200 bg-white shadow-sm lg:col-span-2">
          <div className="flex items-center gap-1.5 border-b border-indigo-100 bg-indigo-50 px-3 py-1.5 text-indigo-700">
            <MapPin size={13} /><h2 className="text-xs font-bold">Route</h2>
            {sameSite && <span className="ml-auto rounded bg-emerald-100 px-1.5 py-0.5 text-[10px] font-semibold text-emerald-700">Same location — single-step move available</span>}
          </div>
          <div className="grid grid-cols-1 items-end gap-2 p-2 sm:grid-cols-[1fr_1fr_auto_1fr_1fr]">
            {routeSelect('from')}
            <div className="hidden pb-2 text-slate-300 sm:block"><ArrowRight size={16} /></div>
            {routeSelect('to')}
          </div>
          {!isNew && existing && (
            <div className="flex flex-wrap gap-x-4 gap-y-0.5 border-t border-slate-100 px-3 py-1 text-[10px] text-slate-500">
              {existing.created_by && <span>Created by <b className="text-slate-600">{existing.created_by.name}</b></span>}
              {existing.dispatched_at && <span>Dispatched {existing.dispatched_at} by <b className="text-slate-600">{existing.dispatched_by?.name}</b></span>}
              {existing.received_at && <span>Received {existing.received_at} by <b className="text-slate-600">{existing.received_by?.name}</b></span>}
              {existing.cancelled_at && <span>Cancelled {existing.cancelled_at} by <b className="text-slate-600">{existing.cancelled_by?.name}</b></span>}
              <span>{locationName(header.from_location_id)} → {locationName(header.to_location_id)}</span>
            </div>
          )}
        </div>
      </div>

      {/* ── Lines ───────────────────────────────────────────────── */}
      <div className="mt-2 overflow-hidden rounded-lg border border-slate-200 bg-white shadow-sm">
        <div className="flex items-center gap-2 border-b border-indigo-100 bg-indigo-50 px-3 py-1.5 text-indigo-700">
          <Boxes size={13} /><h2 className="text-xs font-bold">Goods ({lines.length})</h2>
          {editable && (
            <div className="ml-auto flex items-center gap-1.5">
              <Plus size={12} />
              <select
                ref={addRef}
                className="w-72 rounded border-2 border-indigo-200 bg-white px-1.5 py-0.5 text-xs text-slate-800 outline-none focus:border-indigo-500"
                value={addProductId}
                onChange={(e) => addProduct(e.target.value)}
              >
                <option value="">Add product…</option>
                {(products ?? []).map((p) => <option key={p.id} value={p.id}>{p.name} ({p.product_code}){p.stock_tracking !== 'quantity' ? ' — rolls' : ''}</option>)}
              </select>
            </div>
          )}
        </div>
        {err('items') && <p className="px-3 pt-1 text-[11px] text-red-500">{err('items')}</p>}

        <div className="overflow-x-auto">
          <table className="w-full text-xs">
            <thead>
              <tr className="border-b border-slate-200 bg-slate-50 text-left text-[10px] font-bold uppercase tracking-wider text-slate-500">
                <th className="w-8 px-2 py-1.5">#</th>
                <th className="px-2 py-1.5">Product</th>
                <th className="w-56 px-2 py-1.5">Variant / Colour / Roll</th>
                <th className="w-24 px-2 py-1.5 text-right">{editable ? 'Available' : ''}</th>
                <th className="w-28 px-2 py-1.5 text-right">{editable ? 'Qty *' : 'Dispatched'}</th>
                <th className="w-12 px-2 py-1.5">Unit</th>
                {showCost && <th className="w-24 px-2 py-1.5 text-right">Unit Cost</th>}
                {receiving && <th className="w-32 px-2 py-1.5 text-right">Received *</th>}
                {showReceipt && <th className="w-24 px-2 py-1.5 text-right">Received</th>}
                {(receiving || showReceipt) && <th className="w-20 px-2 py-1.5 text-right">Short</th>}
                {editable && <th className="w-8 px-2 py-1.5"></th>}
              </tr>
            </thead>
            <tbody className="divide-y divide-slate-100">
              {lines.length === 0 && (
                <tr><td colSpan={10} className="px-4 py-8 text-center text-xs text-slate-400">
                  {editable ? 'Select the route, then add products above. Roll products open a roll picker.' : 'No lines.'}
                </td></tr>
              )}
              {lines.map((l, i) => {
                const product = productMap.get(l.product_id)
                const unitSymbol = l.unit_symbol || product?.unit_symbol || ''
                const lineErr = lineErrors(i)
                const short = receiving ? Math.max(0, Number(l.base_quantity) - Number(received[l.id] ?? l.base_quantity)) : Number(l.short_quantity || 0)
                return (
                  <tr key={l._key} className="hover:bg-slate-50/60">
                    <td className="px-2 py-1 text-slate-400">{i + 1}</td>
                    <td className="max-w-64 truncate px-2 py-1 text-slate-700" title={product?.name ?? l.product_name}>
                      {product?.name ?? l.product_name}
                      <span className="ml-1 font-mono text-[10px] text-slate-400">{product?.product_code ?? l.product_code}</span>
                      {lineErr.product_id && <p className="text-[10px] text-red-500">{lineErr.product_id}</p>}
                    </td>
                    {l.grn_item_piece_id ? (
                      <>
                        <td className="px-2 py-1 text-slate-600">
                          <span className="font-mono">{l.piece_code}</span>
                          {l.roll_no && <span className="ml-1 text-[10px] text-slate-400">#{l.roll_no}</span>}
                          {l.color && <span className="ml-1 rounded bg-slate-100 px-1 text-[10px]">{l.color}</span>}
                          {lineErr.grn_item_piece_id && <p className="text-[10px] text-red-500">{lineErr.grn_item_piece_id}</p>}
                        </td>
                        <td className="px-2 py-1"></td>
                        <td className="px-2 py-1 text-right tabular-nums text-slate-700">{fmt(l.quantity)}</td>
                        <td className="px-2 py-1 text-slate-500">{unitSymbol}</td>
                      </>
                    ) : (
                      <QtyLineCells
                        line={l}
                        product={{ ...product, unit_symbol: unitSymbol }}
                        storeId={header.from_store_id}
                        locationId={header.from_location_id}
                        editable={editable}
                        error={lineErr}
                        onChange={(patch) => updateLine(l._key, patch)}
                        qtyRef={(el) => { qtyRefs.current[l._key] = el }}
                        onEnter={() => addRef.current?.focus()}
                      />
                    )}
                    {showCost && <td className="px-2 py-1 text-right tabular-nums text-slate-500">{l.unit_cost != null ? fmt(l.unit_cost, 2) : '—'}</td>}
                    {receiving && (
                      <td className="px-2 py-1">
                        {l.grn_item_piece_id ? (
                          <label className="flex items-center justify-end gap-1 text-[11px] text-slate-600">
                            <input
                              type="checkbox"
                              className="h-3.5 w-3.5 rounded border-slate-300 text-emerald-600"
                              checked={Number(received[l.id] ?? l.base_quantity) > 0}
                              onChange={(e) => setReceived((r) => ({ ...r, [l.id]: e.target.checked ? String(l.base_quantity) : '0' }))}
                            />
                            Arrived
                          </label>
                        ) : (
                          <input
                            type="number" min="0" max={l.base_quantity} step="0.0001"
                            className={short > 0 ? CELL_INPUT_ERR : CELL_INPUT}
                            value={received[l.id] ?? ''}
                            onChange={(e) => setReceived((r) => ({ ...r, [l.id]: e.target.value }))}
                          />
                        )}
                      </td>
                    )}
                    {showReceipt && <td className="px-2 py-1 text-right tabular-nums text-emerald-700">{fmt(l.received_quantity)}</td>}
                    {(receiving || showReceipt) && (
                      <td className={`px-2 py-1 text-right tabular-nums ${short > 0 ? 'font-semibold text-red-600' : 'text-slate-300'}`}>
                        {short > 0 ? fmt(short) : '—'}
                      </td>
                    )}
                    {editable && (
                      <td className="px-2 py-1 text-right">
                        <button type="button" title="Remove line" onClick={() => removeLine(l._key)} className="rounded p-1 text-red-400 hover:bg-red-50 hover:text-red-600">
                          <X size={12} />
                        </button>
                      </td>
                    )}
                  </tr>
                )
              })}
            </tbody>
          </table>
        </div>

        {receiving && shortLines.length > 0 && (
          <div className="border-t border-red-100 bg-red-50/50 px-3 py-2">
            <label className={LABEL_CLS}>Reason for shortage (transit loss) *</label>
            <input
              className={err('short_reason') ? INPUT_ERR_CLS : INPUT_CLS}
              placeholder="e.g. 2 cartons damaged in transit"
              value={shortReason}
              onChange={(e) => setShortReason(e.target.value)}
            />
            {err('short_reason') && <p className="mt-0.5 text-[10px] text-red-500">{err('short_reason')}</p>}
          </div>
        )}
      </div>

      {/* ── Actions ─────────────────────────────────────────────── */}
      <div className="mt-2 flex flex-wrap items-center justify-end gap-2 rounded-lg border border-slate-200 bg-white px-3 py-2 shadow-sm">
        {!isNew && status === 'draft' && can('delete_stock_transfers') && (
          <button type="button" onClick={handleDelete} disabled={busy}
            className="mr-auto flex items-center gap-1.5 rounded-lg bg-red-50 px-3 py-1.5 text-xs font-bold text-red-600 transition-colors hover:bg-red-100 disabled:opacity-50">
            <Trash2 size={13} /> Delete
          </button>
        )}
        {!isNew && status === 'draft' && can('edit_stock_transfers') && (
          <button type="button" onClick={handleCancel} disabled={busy}
            className="flex items-center gap-1.5 rounded-lg border border-red-200 bg-white px-3 py-1.5 text-xs font-bold text-red-600 transition-colors hover:bg-red-50 disabled:opacity-50">
            <Ban size={13} /> Cancel Transfer
          </button>
        )}
        {editable && (
          <button type="button" onClick={handleSave} disabled={busy}
            className="flex items-center gap-1.5 rounded-lg bg-slate-700 px-3 py-1.5 text-xs font-bold text-white transition-colors hover:bg-slate-800 disabled:opacity-50">
            <Save size={13} /> Save Draft
          </button>
        )}
        {!isNew && status === 'draft' && can('dispatch_stock_transfers') && (
          <button type="button" onClick={handleDispatch} disabled={busy}
            className="flex items-center gap-1.5 rounded-lg bg-amber-500 px-3 py-1.5 text-xs font-bold text-white transition-colors hover:bg-amber-600 disabled:opacity-50">
            <Truck size={13} /> Dispatch
          </button>
        )}
        {!isNew && status === 'draft' && sameSite && can('dispatch_stock_transfers') && can('receive_stock_transfers') && (
          <button type="button" onClick={handleOneStep} disabled={busy}
            className="flex items-center gap-1.5 rounded-lg bg-emerald-600 px-3 py-1.5 text-xs font-bold text-white transition-colors hover:bg-emerald-700 disabled:opacity-50">
            <CheckCheck size={13} /> Dispatch &amp; Receive
          </button>
        )}
        {receiving && (
          <button type="button" onClick={handleReceive} disabled={busy}
            className="flex items-center gap-1.5 rounded-lg bg-emerald-600 px-3 py-1.5 text-xs font-bold text-white transition-colors hover:bg-emerald-700 disabled:opacity-50">
            <PackageCheck size={13} /> Receive
          </button>
        )}
      </div>

      {editable && !isNew && lines.length > 0 && (
        <p className="mt-1 text-right text-[10px] text-slate-400">Save the draft before dispatching — dispatch posts what is saved.</p>
      )}

      {rollPickerFor && (
        <TransferRollPickerModal
          product={{ ...rollPickerFor, base_unit_symbol: rollPickerFor.unit_symbol }}
          storeId={header.from_store_id}
          locationId={header.from_location_id}
          selectedIds={new Set(lines.filter((l) => l.grn_item_piece_id && l.product_id === rollPickerFor.id).map((l) => l.grn_item_piece_id))}
          onApply={(rolls) => applyRolls(rollPickerFor, rolls)}
          onClose={() => setRollPickerFor(null)}
        />
      )}
    </div>
  )
}
