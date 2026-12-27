/**
 * Dates and times come from the API already in the company's time zone
 * (Asia/Dhaka): "2026-12-21" and "08:30". Show them as they are; never
 * convert them through the phone's time zone.
 */

const MONTHS = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
const DAYS = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'];

/** "2026-12-21" → "Mon, 21 Dec 2026" */
export function formatDate(value: string | null | undefined): string {
  const match = /^(\d{4})-(\d{2})-(\d{2})/.exec(value ?? '');
  if (!match) return '';

  const [, year, month, day] = match.map(Number);
  const weekday = new Date(Date.UTC(year, month - 1, day)).getUTCDay();

  return `${DAYS[weekday]}, ${day} ${MONTHS[month - 1]} ${year}`;
}

/** "08:30" + "12:00" → "08:30 – 12:00" */
export function formatTimeRange(start: string | null | undefined, end: string | null | undefined): string {
  return [start, end].filter(Boolean).join(' – ');
}

/**
 * An API timestamp ("2026-12-21T08:42:10+06:00", already in Asia/Dhaka) →
 * "08:42", with the date in front when it isn't `sameDayAs` ("Mon, 21 Dec 2026 08:42").
 * Read from the string itself, so the phone's time zone never shifts it.
 */
export function formatTimestamp(value: string | null | undefined, sameDayAs?: string | null): string {
  const match = /^(\d{4}-\d{2}-\d{2})T(\d{2}:\d{2})/.exec(value ?? '');
  if (!match) return '';

  const [, date, time] = match;

  return date === sameDayAs ? time : `${formatDate(date)} ${time}`;
}

/** "in_progress" → "In progress", "pick-up" → "Pick-up" */
export function humanize(value: string | null | undefined): string {
  if (!value) return '';
  const text = value.replace(/_/g, ' ');

  return text.charAt(0).toUpperCase() + text.slice(1);
}
