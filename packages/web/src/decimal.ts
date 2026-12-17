/** A plain decimal number, `.` or `,` as separator. `Number` alone would take `Infinity` or `0x10`. */
const DECIMAL = /^-?\d+(?:[.,]\d+)?$/;

/**
 * Number typed by the user as a plain decimal (`3`, `0.5`, `0,5`, `-1`), trimmed. Returns
 * `undefined` for any other text: empty, `Infinity`, `1e2`, `0x10`, `0b11`, `3.`, `.5`, or digits
 * too many to be finite.
 */
export function parseDecimal(text: string): number | undefined {
  const trimmed = text.trim();
  if (!DECIMAL.test(trimmed)) return undefined;
  // A digit string too long for a double reads as `Infinity`.
  const value = Number(trimmed.replace(',', '.'));
  return Number.isFinite(value) ? value : undefined;
}

/**
 * Story points typed in a field of the sprint start or closing form: `null` when empty,
 * `undefined` when not a number (the field says so). Negative numbers are kept, for the server
 * to refuse.
 */
export function parseSp(text: string): number | null | undefined {
  if (text.trim() === '') return null;
  return parseDecimal(text);
}

/**
 * Story points typed by the user: `undefined` when left empty, `null` when not a number ≥ 0
 * (the server checks the canonical format).
 */
export function parseStoryPoints(text: string): number | null | undefined {
  const trimmed = text.trim();
  if (trimmed === '') return undefined;
  const value = parseDecimal(trimmed);
  return value !== undefined && value >= 0 ? value : null;
}
