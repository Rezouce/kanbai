import { join, resolve } from 'node:path';
import { describe, expect, it } from 'vitest';
import { UsageError } from '../../src/errors.js';
import { FileCollector, markdownToDoc, type TipTapNode } from '../../src/richtext/index.js';

const BASE = resolve('/work/notes');

function convert(markdown: string, files = new FileCollector(BASE)): TipTapNode[] {
  return markdownToDoc(markdown, files).content;
}

const text = (value: string, ...marks: TipTapNode['marks'] & object): TipTapNode =>
  marks.length > 0 ? { type: 'text', text: value, marks } : { type: 'text', text: value };
const paragraph = (...content: TipTapNode[]): TipTapNode => ({ type: 'paragraph', content });

describe('markdownToDoc', () => {
  it('gives an empty document for empty or blank Markdown', () => {
    expect(markdownToDoc('', new FileCollector(BASE))).toEqual({ type: 'doc', content: [] });
    expect(markdownToDoc(' \n\t\n ', new FileCollector(BASE))).toEqual({ type: 'doc', content: [] });
  });

  it('converts paragraphs and headings of every level', () => {
    expect(convert('# One\n\n###### Six\n\nFirst paragraph.\n\nSecond one.')).toEqual([
      { type: 'heading', attrs: { level: 1 }, content: [text('One')] },
      { type: 'heading', attrs: { level: 6 }, content: [text('Six')] },
      paragraph(text('First paragraph.')),
      paragraph(text('Second one.')),
    ]);
    expect(convert('Setext\n===')).toEqual([{ type: 'heading', attrs: { level: 1 }, content: [text('Setext')] }]);
  });

  it('turns line breaks inside a paragraph into hard breaks', () => {
    expect(convert('one\ntwo\\\nthree  \nfour')).toEqual([
      paragraph(text('one'), { type: 'hardBreak' }, text('two'), { type: 'hardBreak' }, text('three'), { type: 'hardBreak' }, text('four')),
    ]);
  });

  it('converts the marks, nested and merged', () => {
    expect(convert('**bold** *italic* _italic_ ~~strike~~ `code` ***both*** **a *b* c**')).toEqual([
      paragraph(
        text('bold', { type: 'bold' }),
        text(' '),
        text('italic', { type: 'italic' }),
        text(' '),
        text('italic', { type: 'italic' }),
        text(' '),
        text('strike', { type: 'strike' }),
        text(' '),
        text('code', { type: 'code' }),
        text(' '),
        text('both', { type: 'italic' }, { type: 'bold' }),
        text(' '),
        text('a ', { type: 'bold' }),
        text('b', { type: 'bold' }, { type: 'italic' }),
        text(' c', { type: 'bold' }),
      ),
    ]);
    expect(convert('**`x`**')).toEqual([paragraph(text('x', { type: 'bold' }, { type: 'code' }))]);
  });

  it('converts links: http(s), mailto, autolinks and bare URLs, with marks inside', () => {
    const link = (href: string) => ({ type: 'link', attrs: { href } });
    expect(convert('[site](https://example.com/a?b=c) [**mail**](mailto:a@example.com) <http://example.org> see https://kanbai.dev/x or bob@example.com, not README.md')).toEqual([
      paragraph(
        text('site', link('https://example.com/a?b=c')),
        text(' '),
        text('mail', link('mailto:a@example.com'), { type: 'bold' }),
        text(' '),
        text('http://example.org', link('http://example.org')),
        text(' see '),
        text('https://kanbai.dev/x', link('https://kanbai.dev/x')),
        text(' or '),
        text('bob@example.com', link('mailto:bob@example.com')),
        text(', not README.md'),
      ),
    ]);
  });

  it('converts bullet and ordered lists, nested, keeping a start other than 1', () => {
    expect(convert('- a\n- b\n  1. x\n  2. y\n\n3. three\n4. four')).toEqual([
      {
        type: 'bulletList',
        content: [
          { type: 'listItem', content: [paragraph(text('a'))] },
          {
            type: 'listItem',
            content: [
              paragraph(text('b')),
              {
                type: 'orderedList',
                content: [
                  { type: 'listItem', content: [paragraph(text('x'))] },
                  { type: 'listItem', content: [paragraph(text('y'))] },
                ],
              },
            ],
          },
        ],
      },
      {
        type: 'orderedList',
        attrs: { start: 3 },
        content: [
          { type: 'listItem', content: [paragraph(text('three'))] },
          { type: 'listItem', content: [paragraph(text('four'))] },
        ],
      },
    ]);
    expect(convert('-')).toEqual([{ type: 'bulletList', content: [{ type: 'listItem', content: [{ type: 'paragraph' }] }] }]);
  });

  it('converts block quotes, code blocks and horizontal rules', () => {
    expect(convert('> quoted\n>\n> - item\n\n```ts\nconst a = 1;\n\nreturn a;\n```\n\n    indented\n\n---\n\n```\n```')).toEqual([
      {
        type: 'blockquote',
        content: [paragraph(text('quoted')), { type: 'bulletList', content: [{ type: 'listItem', content: [paragraph(text('item'))] }] }],
      },
      { type: 'codeBlock', attrs: { language: 'ts' }, content: [text('const a = 1;\n\nreturn a;')] },
      { type: 'codeBlock', attrs: { language: null }, content: [text('indented')] },
      { type: 'horizontalRule' },
      { type: 'codeBlock', attrs: { language: null } },
    ]);
  });

  it('keeps raw HTML as literal text', () => {
    expect(convert('<script>alert(1)</script>\n\nA <b>bold</b> word')).toEqual([
      paragraph(text('<script>alert(1)</script>')),
      paragraph(text('A <b>bold</b> word')),
    ]);
  });

  it('turns a local image into an image block node referencing the collected file', () => {
    const files = new FileCollector(BASE);

    expect(convert('![Login screen](shots/login.png "The title")\n\n![](../b.png)', files)).toEqual([
      { type: 'image', attrs: { fileIndex: 0, alt: 'Login screen', title: 'The title' } },
      { type: 'image', attrs: { fileIndex: 1, alt: null, title: null } },
    ]);
    expect(files.files).toEqual([join(BASE, 'shots', 'login.png'), resolve(BASE, '..', 'b.png')]);
  });

  it('turns an attachment: link into an attachment block node named after the link text or the file', () => {
    const files = new FileCollector(BASE);

    expect(convert('[The **logs**](attachment:out/logs.zip) [](<attachment:my report.pdf>) [ `x` ](ATTACHMENT:x.txt)', files)).toEqual([
      { type: 'attachment', attrs: { fileIndex: 0, name: 'The logs' } },
      { type: 'attachment', attrs: { fileIndex: 1, name: 'my report.pdf' } },
      { type: 'attachment', attrs: { fileIndex: 2, name: 'x' } },
    ]);
    expect(files.files).toEqual([join(BASE, 'out', 'logs.zip'), join(BASE, 'my report.pdf'), join(BASE, 'x.txt')]);
  });

  it('splits the paragraph around a file node, as the web editor stores them (block nodes)', () => {
    expect(convert('The screen: ![shot](a.png) and [the logs](attachment:logs.zip).\nNext line')).toEqual([
      paragraph(text('The screen:')),
      { type: 'image', attrs: { fileIndex: 0, alt: 'shot', title: null } },
      paragraph(text('and')),
      { type: 'attachment', attrs: { fileIndex: 1, name: 'the logs' } },
      paragraph(text('.'), { type: 'hardBreak' }, text('Next line')),
    ]);
    expect(convert('- ![shot](a.png)')).toEqual([
      { type: 'bulletList', content: [{ type: 'listItem', content: [{ type: 'paragraph' }, { type: 'image', attrs: { fileIndex: 0, alt: 'shot', title: null } }] }] },
    ]);
  });

  it('accepts absolute paths, Windows ones included', () => {
    const files = new FileCollector(BASE);
    const absolute = resolve('/elsewhere/shot.png');

    expect(convert(`![a](<${absolute}>)`, files)).toEqual([{ type: 'image', attrs: { fileIndex: 0, alt: 'a', title: null } }]);
    expect(files.files).toEqual([absolute]);
    if (process.platform === 'win32') {
      convert('![b](C:\\temp\\b.png)', files);
      expect(files.files[1]).toBe('C:\\temp\\b.png');
    }
  });

  it('gives one index to a file cited twice in a document, and distinct indexes across documents', () => {
    const files = new FileCollector(BASE);

    const description = convert('![a](a.png) ![again](./a.png) [b](attachment:b.pdf)', files);
    const dod = convert('Done when ![a](a.png) and [b](attachment:b.pdf) and [c](attachment:c.txt)', files);

    expect(description.map((node) => node.attrs?.fileIndex)).toEqual([0, 0, 1]);
    expect(dod.filter((node) => node.attrs !== undefined).map((node) => node.attrs?.fileIndex)).toEqual([2, 3, 4]);
    expect(files.files).toEqual(['a.png', 'b.pdf', 'a.png', 'b.pdf', 'c.txt'].map((name) => join(BASE, name)));
    // Direct additions (--file) keep their own scope.
    expect(files.add('a.png')).toBe(5);
    expect(files.add('a.png')).toBe(5);
    expect(files.add('d.log')).toBe(6);
  });

  it('resolves the paths through the add() of the object it is given (wrapper of 204)', () => {
    const shared = new FileCollector(BASE);
    const other = resolve('/other/dir');
    const wrapper = new Proxy(shared, {
      get(target, property) {
        if (property === 'add') {
          return (path: string): number => target.add(resolve(other, path));
        }
        const value: unknown = Reflect.get(target, property, target);

        return typeof value === 'function' ? value.bind(target) : value;
      },
    });

    markdownToDoc('![a](a.png) ![a](a.png)', wrapper);
    markdownToDoc('![a](a.png)', wrapper);

    expect(shared.files).toEqual([join(other, 'a.png'), join(other, 'a.png')]);
  });

  it.each([
    ['| a | b |\n|---|---|\n| 1 | 2 |', 'Tables are not supported by Kanbai rich text (line 1): use a list or a code block instead.'],
    ['text\n\n![shot](https://example.com/a.png)', 'Image "https://example.com/a.png" (line 3): remote images are not supported by Kanbai; download the file and reference its local path, as in ![alt](path/to/image.png).'],
    ['![shot](data:image/png;base64,AAAA)', 'Image "data:image/png;base64,AAAA" (line 1) is not a local file path.'],
    ['![shot]()', 'Image "" (line 1) has no file path.'],
    ['[click](javascript:alert(1))', 'Link "javascript:alert(1)" (line 1) is not allowed: use an http(s) URL with a host, a mailto: address, or attachment:<local path> to attach a file.'],
    ['[doc](docs/readme.md)', 'Link "docs/readme.md" (line 1) is not allowed: use an http(s) URL with a host, a mailto: address, or attachment:<local path> to attach a file.'],
    ['[x](https:///nohost)', 'Link "https:///nohost" (line 1) is not allowed: use an http(s) URL with a host, a mailto: address, or attachment:<local path> to attach a file.'],
    ['[logs](attachment:)', 'Attachment link "attachment:" (line 1) has no file path.'],
    ['[logs](attachment:https://example.com/a.zip)', 'Attachment link "attachment:https://example.com/a.zip" (line 1) is not a local file path.'],
  ])('refuses %j with a usage error', (markdown, message) => {
    const files = new FileCollector(BASE);
    let error: unknown;
    try {
      markdownToDoc(markdown, files);
    } catch (caught) {
      error = caught;
    }

    expect(error).toBeInstanceOf(UsageError);
    expect((error as UsageError).message).toBe(message);
    expect((error as UsageError).exitCode).toBe(2);
  });

  it('leaves the collector usable after a refused document', () => {
    const files = new FileCollector(BASE);
    expect(() => markdownToDoc('![a](a.png) [x](javascript:void)', files)).toThrow(UsageError);

    expect(files.add('a.png')).toBe(1);
    expect(convert('![a](a.png)', files)[0]?.attrs?.fileIndex).toBe(2);
  });
});
