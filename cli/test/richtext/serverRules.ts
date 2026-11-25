/**
 * Test port of the server checks a document sent to create_task / add_comment goes through:
 * FileReferences::collect (fileIndex integer in [0, fileCount)), TaskCreation::checkFileReferences (an
 * index shared by the description and the DoD is refused), then RichTextValidator on the rewritten
 * document (node / mark whitelist, heading level, safe links, integer reference). Returns the problems
 * found, [] when the server would accept the document.
 */
const NODE_TYPES = ['paragraph', 'heading', 'text', 'bulletList', 'orderedList', 'listItem', 'blockquote', 'codeBlock', 'hardBreak', 'horizontalRule', 'image', 'attachment'];
const MARK_TYPES = ['bold', 'italic', 'underline', 'strike', 'code', 'link'];
const LINK_PATTERN = /^(?:https?:\/\/[^\s/?#]+|mailto:\S)/i;

export function serverProblems(document: unknown, fileCount: number): string[] {
  const problems: string[] = [];
  const root = document as { type?: unknown };
  if (typeof document !== 'object' || document === null || root.type !== 'doc') {
    return ['root must be a doc'];
  }
  checkContent(document as Record<string, unknown>, 'root', fileCount, problems);

  return problems;
}

/** Indexes referenced by a document (FileReferences::collect), distinct. */
export function fileIndexes(node: unknown): number[] {
  const found = new Set<number>();
  const walk = (current: unknown): void => {
    if (typeof current !== 'object' || current === null) {
      return;
    }
    const { type, attrs, content } = current as { type?: unknown; attrs?: Record<string, unknown>; content?: unknown };
    if ((type === 'image' || type === 'attachment') && typeof attrs?.fileIndex === 'number') {
      found.add(attrs.fileIndex);
    }
    if (Array.isArray(content)) {
      content.forEach(walk);
    }
  };
  walk(node);

  return [...found];
}

/** TaskCreation::checkFileReferences: indexes referenced by both documents. */
export function sharedIndexes(description: unknown, dod: unknown): number[] {
  const dodIndexes = fileIndexes(dod);

  return fileIndexes(description).filter((index) => dodIndexes.includes(index));
}

function checkContent(node: Record<string, unknown>, path: string, fileCount: number, problems: string[]): void {
  if (!('content' in node)) {
    return;
  }
  if (!Array.isArray(node.content)) {
    problems.push(`${path}: content must be a list`);
    return;
  }
  node.content.forEach((child, index) => checkNode(child, `${path}.content[${index}]`, fileCount, problems));
}

function checkNode(value: unknown, path: string, fileCount: number, problems: string[]): void {
  if (typeof value !== 'object' || value === null || Array.isArray(value)) {
    problems.push(`${path}: a node must be an object`);
    return;
  }
  const node = value as Record<string, unknown>;
  if (typeof node.type !== 'string' || !NODE_TYPES.includes(node.type)) {
    problems.push(`${path}: node type ${String(node.type)} is not allowed`);
    return;
  }
  const attrs = (node.attrs ?? {}) as Record<string, unknown>;
  if (node.type === 'text' && (typeof node.text !== 'string' || node.text === '')) {
    problems.push(`${path}: a text node must have a non-empty text`);
  }
  if (node.type === 'heading' && !(Number.isInteger(attrs.level) && (attrs.level as number) >= 1 && (attrs.level as number) <= 6)) {
    problems.push(`${path}: invalid heading level`);
  }
  if (node.type === 'image' || node.type === 'attachment') {
    if ('attachmentId' in attrs) {
      problems.push(`${path}: attachmentId cannot be sent over MCP`);
    }
    const index = attrs.fileIndex;
    if (!Number.isInteger(index) || (index as number) < 0 || (index as number) >= fileCount) {
      problems.push(`${path}: fileIndex must be an integer from 0 to ${fileCount - 1}`);
    }
  }
  if ('marks' in node) {
    if (!Array.isArray(node.marks)) {
      problems.push(`${path}: marks must be a list`);
    } else {
      for (const mark of node.marks as Array<{ type?: unknown; attrs?: { href?: unknown } }>) {
        if (typeof mark.type !== 'string' || !MARK_TYPES.includes(mark.type)) {
          problems.push(`${path}: mark ${String(mark.type)} is not allowed`);
        } else if (mark.type === 'link' && !(typeof mark.attrs?.href === 'string' && LINK_PATTERN.test(mark.attrs.href.trim()))) {
          problems.push(`${path}: unsafe link`);
        }
      }
    }
  }
  checkContent(node, path, fileCount, problems);
}
