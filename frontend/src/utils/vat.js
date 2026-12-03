import { fmtMoney } from './currency'

/**
 * Selling prices in the Product master are VAT-INCLUSIVE. A Tax invoice bills the
 * before-tax price and adds VAT on top, so the before-tax price is the inclusive
 * price DIVIDED by (1 + VAT%) — not the price less VAT% of itself:
 *   2,237 ÷ 1.18 = 1,895.76   (+18% = 2,237.00 ✔)
 *   2,237 − 18%  = 1,834.34   (+18% = 2,164.52 ✘)
 *
 * Same default rate the backend applies to un-costed lines (InvoiceService /
 * ProformaInvoiceService FALLBACK_VAT_PCT).
 */
export const DEFAULT_VAT_PCT = 18

/** Before-tax price of a VAT-inclusive price; null when there is no price. */
export const exVat = (price, pct = DEFAULT_VAT_PCT) => {
  const n = parseFloat(price)
  return Number.isFinite(n) && n > 0 ? n / (1 + (parseFloat(pct) || 0) / 100) : null
}

/** VAT-inclusive price of a before-tax price; null when there is no price. */
export const incVat = (price, pct = DEFAULT_VAT_PCT) => {
  const n = parseFloat(price)
  return Number.isFinite(n) && n > 0 ? n * (1 + (parseFloat(pct) || 0) / 100) : null
}

/** "1,895.76" or '' — for compact hints under price inputs. */
export const fmtExVat = (price, pct = DEFAULT_VAT_PCT) => {
  const v = exVat(price, pct)
  return v == null ? '' : fmtMoney(v)
}
