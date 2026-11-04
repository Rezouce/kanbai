/** Plain text of a TipTap document: the `text` nodes, one line per top-level block. */
export function plainText(node: unknown): string {
  if (node === null || typeof node !== 'object') {
    return ''
  }
  const { type, text, content } = node as { type?: string; text?: string; content?: unknown[] }
  if (typeof text === 'string') {
    return text
  }
  const children = Array.isArray(content) ? content : []
  return children.map(plainText).join(type === 'doc' ? '\n' : '')
}
