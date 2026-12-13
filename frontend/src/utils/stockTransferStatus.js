// Transfer of Goods status badge colours (amber = in transit, green = received).
export const TOG_STATUS_STYLES = {
  draft:      'bg-slate-100 text-slate-600',
  dispatched: 'bg-amber-100 text-amber-700',
  received:   'bg-green-100 text-green-700',
  cancelled:  'bg-red-100 text-red-700',
}

export const TOG_STATUS_OPTIONS = [
  { value: 'draft',      label: 'Draft' },
  { value: 'dispatched', label: 'In Transit' },
  { value: 'received',   label: 'Received' },
  { value: 'cancelled',  label: 'Cancelled' },
]
