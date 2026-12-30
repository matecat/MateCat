const panelDateFormat = new Intl.DateTimeFormat(undefined, {
  dateStyle: 'medium',
  timeStyle: 'short',
})

/**
 * Date of an issue comment or a segment comment as the reader's locale writes
 * it. Takes a Date, a unix timestamp in seconds, or the server's
 * `YYYY-MM-DD HH:mm:ss`, which not every engine parses with the space.
 * Anything it cannot read comes back as it was.
 */
export const formatPanelDate = (value) => {
  if (value === undefined || value === null || value === '') return ''
  const date =
    value instanceof Date
      ? value
      : typeof value === 'number'
        ? new Date(value * 1000)
        : new Date(String(value).replace(' ', 'T'))
  return Number.isNaN(date.getTime())
    ? String(value)
    : panelDateFormat.format(date)
}
