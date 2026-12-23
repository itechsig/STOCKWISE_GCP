const two = new Intl.NumberFormat('id-ID', { minimumFractionDigits: 2, maximumFractionDigits: 2 })

/** An amount of money, always with two decimals: 12.500,00 */
export const money = (n: number | string) => two.format(Number(n))

/** A number put into a field for editing, with a decimal comma: there "1.125" would read as 1125 */
export const typed = (n: number | string) => String(n).replace('.', ',')

/** Rp 12.500,00; `empty` when there is no amount */
export const rupiah = (n: number | string | null | undefined, empty = '') => (n == null ? empty : `Rp ${money(n)}`)
