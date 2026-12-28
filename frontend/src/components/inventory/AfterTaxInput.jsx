import { useState } from 'react'
import { afterTaxOf, beforeTaxOf } from '../../utils/vat'

// Plain decimal text without trailing zeros ("1276", "1993.05084746")
const text = (n, decimals) => (n == null ? '' : String(Number(n.toFixed(decimals))))

/**
 * The After Tax twin of a Before Tax price box. Only the Before Tax price is saved:
 * typing here works it out (8 decimals, as stored) and hands it to onChange; otherwise
 * the box just shows Before Tax + VAT. While being typed in, it keeps the user's own text.
 *
 * vatPct = the VAT in force from the server; until it is known the box is locked, so a
 * saved price is never worked out from a guessed rate.
 */
export default function AfterTaxInput({ beforeTax, vatPct, onChange, onBlur, disabled, className, ...props }) {
  const [draft, setDraft] = useState(null) // null = not being typed in
  const ready = vatPct != null

  return (
    <input
      type="number" min="0" step="0.01" autoComplete="off"
      {...props}
      value={draft ?? (ready ? text(afterTaxOf(beforeTax, vatPct), 4) : '')}
      disabled={disabled || !ready}
      title={ready ? `Includes ${vatPct}% VAT — the Before Tax price is worked out and saved` : 'VAT rate not loaded'}
      onChange={(e) => {
        setDraft(e.target.value)
        onChange(text(beforeTaxOf(e.target.value, vatPct), 8))
      }}
      onBlur={() => {
        setDraft(null)
        onBlur?.()
      }}
      className={className}
    />
  )
}
