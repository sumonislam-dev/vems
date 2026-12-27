/**
 * Asia/Dhaka is UTC+6 all year (no daylight saving), so the conversion is a
 * fixed offset and needs no time-zone library.
 */
const DHAKA_OFFSET_MS = 6 * 60 * 60 * 1000;

/**
 * A moment as the server should store it: "2026-12-27T10:30:05+06:00".
 *
 * Always send times with the +06:00 offset, never `toISOString()` ("...Z"):
 * Laravel keeps the wall-clock time of the offset it is given, so a UTC
 * time would be saved 6 hours early.
 */
export function dhakaTimestamp(date: Date = new Date()): string {
  return new Date(date.getTime() + DHAKA_OFFSET_MS).toISOString().slice(0, 19) + '+06:00';
}
