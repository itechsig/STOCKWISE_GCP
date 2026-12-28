/** Today as yyyy-mm-dd on this device's clock (toISOString gives yesterday before 07:00 WIB). */
export const today = () => {
  const d = new Date()
  return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`
}

/** What is wrong with the date of a transaction; null when it is fine: always filled in, never a later day. */
export const docDateError = (date: string, what = 'date') => (!date ? `Fill in the ${what}.` : date > today() ? `The ${what} cannot be after today.` : null)
