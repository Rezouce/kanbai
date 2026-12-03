/** A plain decimal number, `.` or `,` as separator. `Number` alone would take `Infinity` or `0x10`. */
const DECIMAL = /^-?\d+(?:[.,]\d+)?$/;

/**
 * Number typed by the user as a plain decimal (`3`, `0.5`, `0,5`, `-1`), trimmed. Returns
 * `undefined` for any other text: empty, `Infinity`, `1e2`, `0x10`, `0b11`, `3.`, `.5`.
 */
export function parseDecimal(text: string): number | undefined {
  const trimmed = text.trim();
  return DECIMAL.test(trimmed) ? Number(trimmed.replace(',', '.')) : undefined;
}
