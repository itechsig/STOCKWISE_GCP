/** The rights of an integration as the screen ticks them. Stored: the right of a kind of data, `price:<kind>`, `hide:<kind>.<field>` and `only:<kind>.<part>` (App\Services\Integration\Access). */

export interface AccessField { path: string; type: string; price: boolean }
export interface AccessData { key: string; label: string; scope: string; names: string; fields: AccessField[]; limit?: { scope: string; label: string } | null }
export interface AccessGroup { label: string; data: AccessData[]; actions: { scope: string; label: string }[] }

const hidden = (d: AccessData, f: AccessField) => `hide:${d.key}.${f.path}`
const price = (d: AccessData) => `price:${d.key}`
/** what belongs to one kind of data */
const own = (d: AccessData, s: string) => s === d.scope || s === price(d) || s === d.limit?.scope || s.startsWith(`hide:${d.key}.`)

export const fieldOn = (v: string[], d: AccessData, f: AccessField) => !v.includes(hidden(d, f)) && (!f.price || v.includes(price(d)))
export const fieldsOn = (v: string[], d: AccessData) => d.fields.filter((f) => fieldOn(v, d, f))

/** Exactly these fields of one kind of data. The prices need a right of their own, so no price ticked = no price right. */
export function withFields(v: string[], d: AccessData, on: AccessField[]): string[] {
  const prices = on.some((f) => f.price)
  return [...v.filter((s) => !own(d, s)), d.scope, ...(prices ? [price(d)] : []), ...(d.limit && v.includes(d.limit.scope) ? [d.limit.scope] : []), ...d.fields.filter((f) => !on.includes(f) && (!f.price || prices)).map((f) => hidden(d, f))]
}
export const withField = (v: string[], d: AccessData, f: AccessField, on: boolean) => withFields(v, d, d.fields.filter((x) => (x === f ? on : fieldOn(v, d, x))))
/** A kind of data on (all but its prices) or off. */
export const withData = (v: string[], d: AccessData, on: boolean) => (on ? withFields(v, d, d.fields.filter((f) => !f.price)) : v.filter((s) => !own(d, s)))

export const rightsOf = (g: AccessGroup) => [...g.data.map((d) => d.scope), ...g.actions.map((a) => a.scope)]
/** A whole module: what is already ticked keeps its fields. Writing is never ticked along; it is a choice of its own. */
export function withGroup(v: string[], g: AccessGroup, on: boolean): string[] {
  const next = g.data.reduce((x, d) => (on && x.includes(d.scope) ? x : withData(x, d, on)), v)
  return on ? next : next.filter((s) => !g.actions.some((a) => a.scope === s))
}

const priced = (v: string[], groups: AccessGroup[]) => groups.flatMap((g) => g.data).filter((d) => v.includes(d.scope) && d.fields.some((f) => f.price))
/** null: nothing ticked has prices */
export const pricesOn = (v: string[], groups: AccessGroup[]) => { const l = priced(v, groups); return l.length ? l.every((d) => d.fields.every((f) => !f.price || fieldOn(v, d, f))) : null }
export const withPrices = (v: string[], groups: AccessGroup[], on: boolean) => priced(v, groups).reduce((x, d) => withFields(x, d, d.fields.filter((f) => (f.price ? on : fieldOn(x, d, f)))), v)

/** Without what is left over of a kind of data that is not ticked. */
export const tidy = (v: string[], groups: AccessGroup[]) => groups.flatMap((g) => g.data).reduce((x, d) => (x.includes(d.scope) ? x : x.filter((s) => !own(d, s))), v)

const SHORT: Record<string, string> = { id: 'ID', po: 'PO', bom: 'BoM', npbg: 'NPBG' }
export const fieldLabel = (path: string) => {
  const words = path.replace(/^.*\./, '').split('_').map((w) => SHORT[w] ?? w).join(' ')
  return words[0].toUpperCase() + words.slice(1)
}
