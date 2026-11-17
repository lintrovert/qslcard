// QSO helpers shared with the old pages: UTC date/time entry (public/qso-datetime.js) and frequency labels
// (public/qso-spectrum.js).

// "202611152246", "2026-11-15 22:46", or date only when allowed. Returns null when not a real date/time.
export function parseQsoDateTime(value: string, allowDateOnly = false): { date: string; time: string; value: string } | null {
  const raw = String(value || '').trim()
  const match = raw.match(/^(\d{4})(\d{2})(\d{2})(?:(\d{2})(\d{2}))?$/) || raw.match(/^(\d{4})-(\d{2})-(\d{2})(?:[ T](\d{2}):(\d{2}))?$/)
  if (!match || (!allowDateOnly && match[4] === undefined)) return null
  const year = Number(match[1]), month = Number(match[2]), day = Number(match[3])
  const hour = Number(match[4] || 0), minute = Number(match[5] || 0)
  if (year < 1000 || month < 1 || month > 12 || day < 1 || hour > 23 || minute > 59) return null
  const check = new Date(0); check.setUTCFullYear(year, month - 1, day); check.setUTCHours(hour, minute, 0, 0)
  if (check.getUTCFullYear() !== year || check.getUTCMonth() !== month - 1 || check.getUTCDate() !== day) return null
  const date = match.slice(1, 4).join('-'), time = match[4] === undefined ? '' : match[4] + ':' + match[5]
  return { date, time, value: date + (time ? ' ' + time : '') }
}

function mhz(value: unknown) {
  if (value === null || value === undefined || !/^\d+$/.test(String(value))) return ''
  const hz = BigInt(String(value))
  if (hz <= 0n) return ''
  const fraction = String(hz % 1000000n).padStart(6, '0').replace(/0+$/, '')
  return String(hz / 1000000n) + (fraction ? '.' + fraction : '') + ' MHz'
}
export function frequencyLabel(frequency: unknown, band: unknown, receive: unknown) {
  const tx = mhz(frequency), rx = mhz(receive)
  const text = [tx, String(band || '').replace(/^(\d+(?:\.\d+)?)(cm|mm|m)$/, '$1 $2')].filter(Boolean).join(' / ') || '-'
  return rx && rx !== tx ? text + ' · RX ' + rx : text
}
