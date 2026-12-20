/** Whether a click event landed inside an interactive control that should handle it itself. */
export function isInteractiveTarget(event: MouseEvent): boolean {
  const target = event.target as Element | null;
  return target?.closest('a, button, input, select, textarea, label') != null;
}
