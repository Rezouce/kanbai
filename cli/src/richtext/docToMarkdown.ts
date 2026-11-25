import type { TipTapDoc, TipTapMark, TipTapNode } from './index.js';
import { ATTACHMENT_PREFIX, DEFAULT_ATTACHMENT_NAME } from './links.js';

/**
 * TipTap document (as returned by get_task: description, DoD, comments) -> readable Markdown, the
 * syntax markdownToDoc() reads back:
 *
 * - paragraphs, `#` headings, `-` / `1.` lists (nested, `start` kept), `>` quotes, fenced code blocks
 *   with their language, `---` rules; a hard break is a line break (`\` alone on an empty line);
 * - `**bold**`, `*italic*`, `~~strike~~`, `` `code` ``, `[text](href)`; underline has no Markdown syntax
 *   and is rendered `<u>text</u>` (read back as literal text);
 * - `image` -> `![alt](attachment:<attachmentId> "title")`, `attachment` -> `[name](attachment:<attachmentId>)`:
 *   the ID to pass to `kanbai attachment get <id>`. Inline or block, both are rendered in place;
 * - text is escaped where Markdown would read it as syntax.
 *
 * `null` gives an empty string. Never throws: an unknown node is rendered as its plain text, an unknown
 * mark is ignored, malformed parts are skipped.
 */
export function docToMarkdown(doc: TipTapDoc | null): string {
  if (doc === null || typeof doc !== 'object') {
    return '';
  }

  return renderBlocks(children(doc));
}

function renderBlocks(nodes: TipTapNode[]): string {
  return nodes
    .map(renderBlock)
    .filter((block) => block !== '')
    .join('\n\n');
}

function renderBlock(node: TipTapNode): string {
  switch (node.type) {
    case 'paragraph':
      return escapeLineStarts(renderInline(children(node)));
    case 'heading': {
      const level = attr(node, 'level');
      const hashes = '#'.repeat(typeof level === 'number' && Number.isInteger(level) ? Math.min(Math.max(level, 1), 6) : 1);
      const text = renderInline(children(node), true).replace(/(\s)(#+)$/, (_, space: string, closing: string) => `${space}\\${closing}`);

      return text === '' ? hashes : `${hashes} ${text}`;
    }
    case 'bulletList':
      return renderList(node, false);
    case 'orderedList':
      return renderList(node, true);
    case 'listItem':
      return renderItem('-', node);
    case 'blockquote':
      return prefixLines(renderBlocks(children(node)), '> ', '>');
    case 'codeBlock':
      return renderCodeBlock(node);
    case 'horizontalRule':
      return '---';
    case 'text':
    case 'hardBreak':
    case 'image':
    case 'attachment':
      return escapeLineStarts(renderInline([node]));
    default:
      return escapeLineStarts(escapeText(plainText(node)));
  }
}

function renderList(list: TipTapNode, ordered: boolean): string {
  const start = attr(list, 'start');
  const first = ordered && typeof start === 'number' && Number.isInteger(start) && start >= 0 ? start : 1;
  const items = children(list);
  // Loose (blank line between items) when an item has several blocks besides its sub-lists.
  const loose = items.some((item) => children(item).filter((child) => !isList(child)).length > 1);

  return items
    .map((item, index) => renderItem(ordered ? `${first + index}.` : '-', item))
    .join(loose ? '\n\n' : '\n');
}

function renderItem(marker: string, item: TipTapNode): string {
  const blocks = item.type === 'listItem' ? children(item) : [item];
  let body = '';
  let previous: TipTapNode | null = null;
  for (const block of blocks) {
    const rendered = renderBlock(block);
    if (rendered === '') {
      continue;
    }
    if (body !== '') {
      body += isList(block) && previous?.type === 'paragraph' ? '\n' : '\n\n';
    }
    body += rendered;
    previous = block;
  }
  if (body === '') {
    return marker;
  }
  const indent = ' '.repeat(marker.length + 1);
  const [firstLine = '', ...rest] = body.split('\n');

  return [`${marker} ${firstLine}`, ...rest.map((line) => (line === '' ? '' : indent + line))].join('\n');
}

function renderCodeBlock(node: TipTapNode): string {
  const text = children(node).map(plainText).join('');
  const longest = Math.max(0, ...(text.match(/`+/g) ?? []).map((run) => run.length));
  const fence = '`'.repeat(Math.max(3, longest + 1));
  const language = attr(node, 'language');
  const info = typeof language === 'string' ? language.replace(/[\s`]/g, '') : '';

  return `${fence}${info}\n${text}${text === '' || text.endsWith('\n') ? '' : '\n'}${fence}`;
}

/** Mark delimiters, outermost first: a link wraps the emphasis inside it. */
const MARK_ORDER = ['link', 'bold', 'italic', 'strike', 'underline'];

function renderInline(nodes: TipTapNode[], singleLine = false): string {
  let out = '';
  const active: TipTapMark[] = [];
  // Trailing white space of the previous text, written after its marks are closed (`**a** b`, not `**a **b`).
  let pendingSpace = '';

  const closeTo = (keep: number): void => {
    while (active.length > keep) {
      out += closing(active.pop()!);
    }
  };
  const flushSpace = (): void => {
    out += pendingSpace;
    pendingSpace = '';
  };

  for (const node of nodes) {
    if (node.type === 'text' && typeof node.text === 'string') {
      const marks = sortedMarks(node);
      const common = commonPrefix(active, marks);
      closeTo(common);
      flushSpace();
      const toOpen = marks.slice(common);
      if (hasMark(node, 'code')) {
        for (const mark of toOpen) {
          out += opening(mark);
          active.push(mark);
        }
        out += codeSpan(singleLine ? node.text.replace(/\n/g, ' ') : node.text);
        continue;
      }
      const [, lead = '', core = '', trail = ''] = /^(\s*)([\s\S]*?)(\s*)$/.exec(node.text) ?? [];
      if (core === '') {
        out += whiteSpace(node.text, singleLine);
        continue;
      }
      out += whiteSpace(lead, singleLine);
      for (const mark of toOpen) {
        out += opening(mark);
        active.push(mark);
      }
      out += escapeText(singleLine ? core.replace(/\n/g, ' ') : core);
      pendingSpace = whiteSpace(trail, singleLine);
      continue;
    }

    closeTo(0);
    if (node.type === 'hardBreak') {
      pendingSpace = '';
      // A line break; an empty line would end the paragraph, so it gets an explicit `\` break.
      out += singleLine ? ' ' : out === '' || out.endsWith('\n') ? '\\\n' : '\n';
      continue;
    }
    flushSpace();
    if (node.type === 'image' || node.type === 'attachment') {
      out += fileReference(node);
    } else {
      out += escapeText(singleLine ? plainText(node).replace(/\n/g, ' ') : plainText(node));
    }
  }
  closeTo(0);
  flushSpace();

  return out;
}

function whiteSpace(text: string, singleLine: boolean): string {
  return singleLine ? text.replace(/\n/g, ' ') : text;
}

function fileReference(node: TipTapNode): string {
  const id = attr(node, 'attachmentId');
  const target = ATTACHMENT_PREFIX + (typeof id === 'number' || typeof id === 'string' ? String(id) : '');
  if (node.type === 'image') {
    const alt = attr(node, 'alt');
    const title = attr(node, 'title');
    const titlePart = typeof title === 'string' && title !== '' ? ` "${title.replace(/["\\]/g, '\\$&')}"` : '';

    return `![${typeof alt === 'string' ? escapeText(alt) : ''}](${target}${titlePart})`;
  }
  const name = attr(node, 'name');

  return `[${escapeText(typeof name === 'string' && name !== '' ? name : DEFAULT_ATTACHMENT_NAME)}](${target})`;
}

function sortedMarks(node: TipTapNode): TipTapMark[] {
  return (Array.isArray(node.marks) ? node.marks : [])
    .filter((mark): mark is TipTapMark => typeof mark === 'object' && mark !== null && MARK_ORDER.includes(mark.type))
    .filter((mark) => mark.type !== 'link' || typeof mark.attrs?.href === 'string')
    .sort((a, b) => MARK_ORDER.indexOf(a.type) - MARK_ORDER.indexOf(b.type));
}

function hasMark(node: TipTapNode, type: string): boolean {
  return Array.isArray(node.marks) && node.marks.some((mark) => typeof mark === 'object' && mark !== null && mark.type === type);
}

function commonPrefix(active: TipTapMark[], marks: TipTapMark[]): number {
  let common = 0;
  while (common < active.length && common < marks.length && sameMark(active[common]!, marks[common]!)) {
    common++;
  }

  return common;
}

function sameMark(a: TipTapMark, b: TipTapMark): boolean {
  return a.type === b.type && (a.type !== 'link' || a.attrs?.href === b.attrs?.href);
}

function opening(mark: TipTapMark): string {
  switch (mark.type) {
    case 'link':
      return '[';
    case 'bold':
      return '**';
    case 'italic':
      return '*';
    case 'strike':
      return '~~';
    default:
      return '<u>';
  }
}

function closing(mark: TipTapMark): string {
  switch (mark.type) {
    case 'link':
      return `](${linkDestination(String(mark.attrs?.href ?? ''))})`;
    case 'bold':
      return '**';
    case 'italic':
      return '*';
    case 'strike':
      return '~~';
    default:
      return '</u>';
  }
}

function linkDestination(href: string): string {
  const url = href.trim();

  return /[\s()<>]/.test(url) ? `<${url.replace(/[\r\n]/g, '').replace(/</g, '%3C').replace(/>/g, '%3E')}>` : url;
}

function codeSpan(text: string): string {
  const longest = Math.max(0, ...(text.match(/`+/g) ?? []).map((run) => run.length));
  const fence = '`'.repeat(longest + 1);
  const pad = text.startsWith('`') || text.endsWith('`') || (/^ .* $/.test(text) && text.trim() !== '') ? ' ' : '';

  return `${fence}${pad}${text}${pad}${fence}`;
}

/** Escapes the characters Markdown would read as inline syntax. */
function escapeText(text: string): string {
  return text
    .replace(/[\\`*[\]<>~]/g, '\\$&')
    .replace(/_/g, (underscore: string, offset: number, whole: string) =>
      /[\p{L}\p{N}]/u.test(whole[offset - 1] ?? '') && /[\p{L}\p{N}]/u.test(whole[offset + 1] ?? '') ? underscore : '\\_',
    )
    .replace(/&(?=#?[a-z0-9]+;)/gi, '\\&');
}

/** Escapes, at the start of each line, what Markdown would read as a block (heading, list, quote, rule). */
function escapeLineStarts(text: string): string {
  return text
    .split('\n')
    .map((line) =>
      line
        .replace(/^(\s{0,3})(#{1,6}|[-+])(?=\s|$)/, '$1\\$2')
        .replace(/^(\s{0,3})(\d{1,9})([.)])(?=\s|$)/, '$1$2\\$3')
        .replace(/^(\s{0,3})(=+|-+)(\s*)$/, '$1\\$2$3'),
    )
    .join('\n');
}

function prefixLines(text: string, prefix: string, emptyPrefix: string): string {
  return text
    .split('\n')
    .map((line) => (line === '' ? emptyPrefix : prefix + line))
    .join('\n');
}

function isList(node: TipTapNode): boolean {
  return node.type === 'bulletList' || node.type === 'orderedList';
}

function attr(node: TipTapNode, name: string): unknown {
  return typeof node.attrs === 'object' && node.attrs !== null ? node.attrs[name] : undefined;
}

/** Child nodes that are objects with a string type; anything else is skipped. */
function children(node: { content?: unknown }): TipTapNode[] {
  return Array.isArray(node.content)
    ? node.content.filter((child): child is TipTapNode => typeof child === 'object' && child !== null && typeof (child as TipTapNode).type === 'string')
    : [];
}

/** Text of a node and its descendants; block children are separated by line breaks. */
function plainText(node: TipTapNode): string {
  if (typeof node.text === 'string') {
    return node.text;
  }
  if (node.type === 'hardBreak') {
    return '\n';
  }
  const nodes = children(node);
  const inline = nodes.some((child) => child.type === 'text' || child.type === 'hardBreak');

  return nodes.map(plainText).join(inline ? '' : '\n');
}
