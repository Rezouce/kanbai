import { basename } from 'node:path';
import MarkdownIt, { type Token } from 'markdown-it';
import { UsageError } from '../errors.js';
import type { FileCollector, TipTapDoc, TipTapMark, TipTapNode } from './index.js';
import { ATTACHMENT_PREFIX, SAFE_LINK } from './links.js';

/**
 * Markdown (CommonMark + GitHub strikethrough) -> TipTap document accepted by the server
 * (App\Service\RichText\RichTextValidator), with the structure of the web editor
 * (frontend/src/components/richtext/extensions.ts):
 *
 * - paragraphs, headings (level 1-6), bullet and ordered lists (`start` kept when it is not 1), block
 *   quotes, code blocks (fenced or indented; `language` from the info string), horizontal rules;
 * - `**bold**`, `*italic*`, `~~strike~~`, `` `code` ``, links (http(s) with a host, mailto, autolinks
 *   `<https://...>` and bare `https://...` URLs or e-mail addresses);
 * - a line break inside a paragraph is a hard break (as in GitHub comments), like a trailing `\`;
 * - `![alt](path/to/file.png "title")`: local file, added to the FileCollector, block node
 *   `{type: 'image', attrs: {fileIndex, alt, title}}` (alt / title null when empty);
 * - `[name](attachment:path/to/file.pdf)`: local file, block node `{type: 'attachment', attrs: {fileIndex,
 *   name}}` (name = link text, or the base name of the file when the text is blank). Paths are relative
 *   to the base directory of the collector; a path with spaces needs `<...>`:
 *   `[a](<attachment:my file.pdf>)`. `![alt](attachment:file.png)` is accepted too.
 *
 * Images and attachments are block nodes in the editor: a paragraph (or heading) containing one is split
 * around it. A list item that would start with one gets an empty first paragraph (`listItem` content is
 * `paragraph block*`). Raw HTML is disabled (kept as literal text). Underline has no Markdown syntax.
 *
 * Refused with a UsageError (exit code 2), nothing is sent: tables, remote images (http(s) URL), images
 * with another URL scheme, links that are not http(s)/mailto/attachment (relative links, `javascript:`,
 * ...), images or attachment links without a path.
 *
 * Indexes: the whole document is converted inside `files.withDocument()`, so the same path cited twice
 * gets one index, and the same path cited by another document (description and DoD) another index.
 */
export function markdownToDoc(markdown: string, files: FileCollector): TipTapDoc {
  if (markdown.trim() === '') {
    return { type: 'doc', content: [] };
  }
  const tokens = parser.parse(markdown, {});
  const convert = (): TipTapDoc => ({ type: 'doc', content: new Converter(tokens, files).document() });

  return typeof files.withDocument === 'function' ? files.withDocument(convert) : convert();
}

const parser = createParser();

function createParser(): MarkdownIt {
  // 'default' preset: CommonMark + tables (enabled only to refuse them) + strikethrough.
  const md = new MarkdownIt('default', { html: false, linkify: true, typographer: false, breaks: false });
  // Only URLs with a scheme (or e-mail addresses) become links: `README.md` stays text.
  md.linkify.set({ fuzzyLink: false });
  // Every link reaches the converter as written, which accepts or refuses it explicitly (the default
  // validation silently turns `javascript:` links into text, the default normalization percent-encodes
  // local paths).
  md.validateLink = () => true;
  md.normalizeLink = (url: string) => url;

  return md;
}

/** Inline content split around image / attachment block nodes. */
type Segment = { kind: 'inline'; nodes: TipTapNode[] } | { kind: 'block'; node: TipTapNode };

const MARK_TOKENS: Record<string, string> = { strong: 'bold', em: 'italic', s: 'strike' };

/** URL scheme of at least two characters (`C:\...` is a Windows drive, not a scheme). */
const SCHEME = /^[a-z][a-z0-9+.-]+:/i;

class Converter {
  private position = 0;

  constructor(
    private readonly tokens: Token[],
    private readonly files: FileCollector,
  ) {}

  document(): TipTapNode[] {
    return this.blocks(null);
  }

  /** Block nodes until the token `close` (consumed), or the end. */
  private blocks(close: string | null): TipTapNode[] {
    const nodes: TipTapNode[] = [];
    while (this.position < this.tokens.length) {
      const token = this.tokens[this.position++]!;
      if (token.type === close) {
        break;
      }
      switch (token.type) {
        case 'paragraph_open':
          nodes.push(...this.textBlock({ type: 'paragraph' }, 'paragraph_close'));
          break;
        case 'heading_open':
          nodes.push(...this.textBlock({ type: 'heading', attrs: { level: headingLevel(token.tag) } }, 'heading_close'));
          break;
        case 'bullet_list_open':
          nodes.push({ type: 'bulletList', content: this.blocks('bullet_list_close') });
          break;
        case 'ordered_list_open': {
          const start = Number(token.attrGet('start') ?? 1);
          const list: TipTapNode = { type: 'orderedList', content: this.blocks('ordered_list_close') };
          if (Number.isInteger(start) && start !== 1) {
            list.attrs = { start };
          }
          nodes.push(list);
          break;
        }
        case 'list_item_open':
          nodes.push({ type: 'listItem', content: startingWithParagraph(this.blocks('list_item_close')) });
          break;
        case 'blockquote_open': {
          const content = this.blocks('blockquote_close');
          nodes.push({ type: 'blockquote', content: content.length > 0 ? content : [{ type: 'paragraph' }] });
          break;
        }
        case 'fence':
        case 'code_block':
          nodes.push(codeBlock(token));
          break;
        case 'hr':
          nodes.push({ type: 'horizontalRule' });
          break;
        case 'table_open':
          throw new UsageError(
            `Tables are not supported by Kanbai rich text${lineOf(token)}: use a list or a code block instead.`,
          );
        default:
          // html_block cannot occur (HTML disabled); anything else carries no content.
          break;
      }
    }

    return nodes;
  }

  /** Paragraph or heading (`node` without content) from the inline token that follows, split around file nodes. */
  private textBlock(node: TipTapNode, close: string): TipTapNode[] {
    const inline = this.tokens[this.position];
    const segments = inline?.type === 'inline' ? new InlineConverter(this.files, inline).segments() : [];
    while (this.position < this.tokens.length && this.tokens[this.position++]!.type !== close) {
      // Skips the inline token and the closing token.
    }

    if (segments.length === 0) {
      return [{ ...node }];
    }
    const nodes: TipTapNode[] = [];
    segments.forEach((segment, index) => {
      if (segment.kind === 'block') {
        nodes.push(segment.node);
        return;
      }
      let content = segment.nodes;
      if (segments[index - 1]?.kind === 'block') {
        content = trimInline(content, 'start');
      }
      if (segments[index + 1]?.kind === 'block') {
        content = trimInline(content, 'end');
      }
      if (content.length > 0 || segments.length === 1) {
        nodes.push(content.length > 0 ? { ...node, content } : { ...node });
      }
    });

    return nodes;
  }
}

/** Converts the children of one inline token. */
class InlineConverter {
  private readonly result: Segment[] = [];
  private marks: TipTapMark[] = [];
  /** Open `[name](attachment:path)` link: its text is the attachment name. */
  private attachment: { path: string; name: string } | null = null;

  constructor(
    private readonly files: FileCollector,
    private readonly token: Token,
  ) {}

  segments(): Segment[] {
    for (const child of this.token.children ?? []) {
      this.child(child);
    }

    return this.result;
  }

  private child(token: Token): void {
    const markType = MARK_TOKENS[token.type.replace(/_(open|close)$/, '')];
    if (markType !== undefined) {
      if (token.type.endsWith('_open')) {
        this.marks = [...this.marks, { type: markType }];
      } else {
        this.removeMark(markType);
      }
      return;
    }

    switch (token.type) {
      case 'text':
      case 'text_special':
        this.text(token.content);
        break;
      case 'code_inline':
        if (this.attachment !== null) {
          this.attachment.name += token.content;
        } else {
          this.push({ type: 'text', text: token.content, marks: [...this.marks, { type: 'code' }] });
        }
        break;
      case 'softbreak':
      case 'hardbreak':
        if (this.attachment !== null) {
          this.attachment.name += ' ';
        } else {
          this.push({ type: 'hardBreak' });
        }
        break;
      case 'link_open':
        this.openLink(token.attrGet('href') ?? '');
        break;
      case 'link_close':
        this.closeLink();
        break;
      case 'image':
        this.image(token);
        break;
      default:
        // html_inline cannot occur (HTML disabled).
        if (token.content !== '') {
          this.text(token.content);
        }
    }
  }

  private text(text: string): void {
    if (this.attachment !== null) {
      this.attachment.name += text;
    } else if (text !== '') {
      this.push({ type: 'text', text, marks: this.marks });
    }
  }

  private openLink(href: string): void {
    const target = href.trim();
    if (target.toLowerCase().startsWith(ATTACHMENT_PREFIX)) {
      this.attachment = { path: localPath(target.slice(ATTACHMENT_PREFIX.length), `Attachment link "${href}"`, this.token), name: '' };
      return;
    }
    if (!SAFE_LINK.test(target)) {
      throw new UsageError(
        `Link "${href}"${lineOf(this.token)} is not allowed: use an http(s) URL with a host, a mailto: address, or attachment:<local path> to attach a file.`,
      );
    }
    this.marks = [...this.marks, { type: 'link', attrs: { href: target } }];
  }

  private closeLink(): void {
    if (this.attachment !== null) {
      const { path, name } = this.attachment;
      this.attachment = null;
      const fileIndex = this.files.add(path);
      this.block({ type: 'attachment', attrs: { fileIndex, name: name.trim() !== '' ? name.trim() : basename(path) } });
      return;
    }
    this.removeMark('link');
  }

  private image(token: Token): void {
    const src = (token.attrGet('src') ?? '').trim();
    const description = `Image "${src}"`;
    if (/^https?:/i.test(src)) {
      throw new UsageError(
        `${description}${lineOf(this.token)}: remote images are not supported by Kanbai; download the file and reference its local path, as in ![alt](path/to/image.png).`,
      );
    }
    const path = localPath(src.toLowerCase().startsWith(ATTACHMENT_PREFIX) ? src.slice(ATTACHMENT_PREFIX.length) : src, description, this.token);
    const alt = plainText(token.children ?? []).trim();
    const title = (token.attrGet('title') ?? '').trim();
    const fileIndex = this.files.add(path);
    this.block({ type: 'image', attrs: { fileIndex, alt: alt !== '' ? alt : null, title: title !== '' ? title : null } });
  }

  private removeMark(type: string): void {
    const index = this.marks.map((mark) => mark.type).lastIndexOf(type);
    if (index >= 0) {
      this.marks = [...this.marks.slice(0, index), ...this.marks.slice(index + 1)];
    }
  }

  /** Appends an inline node to the current inline segment, merging adjacent texts with the same marks. */
  private push(node: TipTapNode): void {
    let last = this.result[this.result.length - 1];
    if (last?.kind !== 'inline') {
      last = { kind: 'inline', nodes: [] };
      this.result.push(last);
    }
    if (node.marks !== undefined && node.marks.length === 0) {
      delete node.marks;
    }
    const previous = last.nodes[last.nodes.length - 1];
    if (node.type === 'text' && previous?.type === 'text' && sameMarks(previous.marks, node.marks)) {
      previous.text = (previous.text ?? '') + (node.text ?? '');
      return;
    }
    last.nodes.push(node);
  }

  private block(node: TipTapNode): void {
    this.result.push({ kind: 'block', node });
  }
}

function headingLevel(tag: string): number {
  const level = Number(tag.slice(1));

  return Number.isInteger(level) && level >= 1 && level <= 6 ? level : 1;
}

function codeBlock(token: Token): TipTapNode {
  const text = token.content.replace(/\n$/, '');
  const language = token.type === 'fence' ? (token.info.trim().split(/\s+/)[0] ?? '') : '';
  const node: TipTapNode = { type: 'codeBlock', attrs: { language: language !== '' ? language : null } };
  if (text !== '') {
    node.content = [{ type: 'text', text }];
  }

  return node;
}

/** `listItem` content is `paragraph block*` in the editor. */
function startingWithParagraph(content: TipTapNode[]): TipTapNode[] {
  return content[0]?.type === 'paragraph' ? content : [{ type: 'paragraph' }, ...content];
}

/** Path of a local file, or a UsageError when it is empty or a URL. */
function localPath(path: string, description: string, token: Token): string {
  const trimmed = path.trim();
  if (trimmed === '') {
    throw new UsageError(`${description}${lineOf(token)} has no file path.`);
  }
  if (SCHEME.test(trimmed)) {
    throw new UsageError(`${description}${lineOf(token)} is not a local file path.`);
  }

  return trimmed;
}

/** Removes the white space and hard breaks at one end of inline content (next to a file node). */
function trimInline(nodes: TipTapNode[], end: 'start' | 'end'): TipTapNode[] {
  const result = nodes.map((node) => ({ ...node }));
  while (result.length > 0) {
    const index = end === 'start' ? 0 : result.length - 1;
    const node = result[index]!;
    if (node.type === 'text') {
      node.text = end === 'start' ? (node.text ?? '').trimStart() : (node.text ?? '').trimEnd();
      if (node.text !== '') {
        break;
      }
    } else if (node.type !== 'hardBreak') {
      break;
    }
    result.splice(index, 1);
  }

  return result;
}

function sameMarks(a: TipTapMark[] | undefined, b: TipTapMark[] | undefined): boolean {
  return JSON.stringify(a ?? []) === JSON.stringify(b ?? []);
}

function plainText(tokens: Token[]): string {
  return tokens.map((token) => (token.children ? plainText(token.children) : token.content)).join('');
}

function lineOf(token: Token): string {
  return token.map ? ` (line ${token.map[0] + 1})` : '';
}
