import { describe, expect, it } from 'vitest';
import { docToMarkdown, type TipTapDoc, type TipTapMark, type TipTapNode } from '../../src/richtext/index.js';

const doc = (...content: TipTapNode[]): TipTapDoc => ({ type: 'doc', content });
const text = (value: string, ...marks: TipTapMark[]): TipTapNode => (marks.length > 0 ? { type: 'text', text: value, marks } : { type: 'text', text: value });
const paragraph = (...content: TipTapNode[]): TipTapNode => ({ type: 'paragraph', content });
const item = (...content: TipTapNode[]): TipTapNode => ({ type: 'listItem', content });
const link = (href: string): TipTapMark => ({ type: 'link', attrs: { href, target: '_blank', rel: 'noopener noreferrer nofollow', class: null } });

describe('docToMarkdown', () => {
  it('renders null and empty documents as an empty string', () => {
    expect(docToMarkdown(null)).toBe('');
    expect(docToMarkdown(doc())).toBe('');
    expect(docToMarkdown(doc({ type: 'paragraph' }))).toBe('');
  });

  it('renders paragraphs, headings and hard breaks', () => {
    expect(
      docToMarkdown(
        doc(
          { type: 'heading', attrs: { level: 1 }, content: [text('Title')] },
          { type: 'heading', attrs: { level: 6 }, content: [text('Small'), { type: 'hardBreak' }, text('title')] },
          paragraph(text('one'), { type: 'hardBreak' }, text('two'), { type: 'hardBreak' }, { type: 'hardBreak' }, text('three')),
        ),
      ),
    ).toBe('# Title\n\n###### Small title\n\none\ntwo\n\\\nthree');
  });

  it('renders every mark, nested and adjacent', () => {
    expect(
      docToMarkdown(
        doc(
          paragraph(
            text('plain '),
            text('bold', { type: 'bold' }),
            text(' '),
            text('italic', { type: 'italic' }),
            text(' '),
            text('underline', { type: 'underline' }),
            text(' '),
            text('strike', { type: 'strike' }),
            text(' '),
            text('code', { type: 'code' }),
            text(' '),
            text('both', { type: 'italic' }, { type: 'bold' }),
            text(' '),
            text('site', link('https://example.com/a?b=c')),
            text(' and '),
            text('a ', { type: 'bold' }),
            text('b', { type: 'bold' }, { type: 'italic' }),
            text(' c', { type: 'bold' }),
          ),
        ),
      ),
    ).toBe('plain **bold** *italic* <u>underline</u> ~~strike~~ `code` ***both*** [site](https://example.com/a?b=c) and **a *b* c**');
  });

  it('moves the white space at the edges of a mark outside it, and handles code spans with backticks', () => {
    expect(docToMarkdown(doc(paragraph(text('a'), text(' bold ', { type: 'bold' }), text('b'))))).toBe('a **bold** b');
    expect(docToMarkdown(doc(paragraph(text('a `tick` b', { type: 'code' }), text(' '), text('`x', { type: 'code' }))))).toBe('``a `tick` b`` `` `x ``');
    expect(docToMarkdown(doc(paragraph(text('x', link('https://example.com/a b(1)')))))).toBe('[x](<https://example.com/a b(1)>)');
  });

  it('renders lists, nested and numbered from their start', () => {
    expect(
      docToMarkdown(
        doc(
          { type: 'bulletList', content: [item(paragraph(text('a'))), item(paragraph(text('b')), { type: 'orderedList', content: [item(paragraph(text('x'))), item(paragraph(text('y')))] })] },
          { type: 'orderedList', attrs: { start: 9, type: null }, content: [item(paragraph(text('nine'))), item(paragraph(text('ten')), paragraph(text('more')))] },
        ),
      ),
    ).toBe('- a\n- b\n  1. x\n  2. y\n\n9. nine\n\n10. ten\n\n    more');
  });

  it('renders block quotes, code blocks and horizontal rules', () => {
    expect(
      docToMarkdown(
        doc(
          { type: 'blockquote', content: [paragraph(text('quoted')), paragraph(text('second'))] },
          { type: 'codeBlock', attrs: { language: 'ts' }, content: [text('const a = 1;\n\nreturn a;')] },
          { type: 'codeBlock', attrs: { language: null }, content: [text('```\nfenced\n```')] },
          { type: 'horizontalRule' },
          { type: 'codeBlock' },
        ),
      ),
    ).toBe('> quoted\n>\n> second\n\n```ts\nconst a = 1;\n\nreturn a;\n```\n\n````\n```\nfenced\n```\n````\n\n---\n\n```\n```');
  });

  it('renders images and attachments with their attachment ID, block or inline', () => {
    expect(
      docToMarkdown(
        doc(
          { type: 'image', attrs: { attachmentId: 12, alt: 'Login [v2]', title: 'Say "hi"' } },
          { type: 'image', attrs: { attachmentId: 13, alt: null, title: null } },
          { type: 'attachment', attrs: { attachmentId: 14, name: 'logs.zip' } },
          paragraph(text('See '), { type: 'attachment', attrs: { attachmentId: 15 } }, text('.')),
        ),
      ),
    ).toBe('![Login \\[v2\\]](attachment:12 "Say \\"hi\\"")\n\n![](attachment:13)\n\n[logs.zip](attachment:14)\n\nSee [Attachment](attachment:15).');
  });

  it('escapes the text Markdown would read as syntax', () => {
    expect(docToMarkdown(doc(paragraph(text('a*b* _c_ snake_case [x](y) <u> `t` ~~s~~ \\ &amp; 1 < 2'))))).toBe(
      'a\\*b\\* \\_c\\_ snake_case \\[x\\](y) \\<u\\> \\`t\\` \\~\\~s\\~\\~ \\\\ \\&amp; 1 \\< 2',
    );
    expect(docToMarkdown(doc(paragraph(text('# not a title'), { type: 'hardBreak' }, text('- not an item'), { type: 'hardBreak' }, text('2. nor this'), { type: 'hardBreak' }, text('---'))))).toBe(
      '\\# not a title\n\\- not an item\n2\\. nor this\n\\---',
    );
    expect(docToMarkdown(doc({ type: 'heading', attrs: { level: 2 }, content: [text('C #')] }))).toBe('## C \\#');
  });

  it('renders an unknown node as its text, ignores unknown marks and never throws on malformed parts', () => {
    const malformed = {
      type: 'doc',
      content: [
        { type: 'table', content: [{ type: 'tableRow', content: [{ type: 'tableCell', content: [paragraph(text('cell 1'))] }, { type: 'tableCell', content: [paragraph(text('cell *2*'))] }] }] },
        paragraph(text('marked', { type: 'highlight' }), { type: 'mention', attrs: { id: 3 } }, text(' end')),
        'raw',
        null,
        { type: 'paragraph', content: 'oops' },
        { type: 'heading', attrs: { level: 'x' }, content: [text('Bad level')] },
        { type: 'bulletList', content: [{ type: 'listItem' }] },
      ],
    } as unknown as TipTapDoc;

    expect(docToMarkdown(malformed)).toBe('cell 1\ncell \\*2\\*\n\nmarked end\n\n# Bad level\n\n-');
    expect(docToMarkdown({ type: 'doc' } as unknown as TipTapDoc)).toBe('');
  });
});
