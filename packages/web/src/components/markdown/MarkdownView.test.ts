import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';
import MarkdownView from './MarkdownView.vue';

function render(source: string): HTMLElement {
  const wrapper = mount(MarkdownView, { props: { source } });
  return wrapper.element as HTMLElement;
}

/** Attributes that run script, on any element of the rendered tree. */
function eventHandlers(root: HTMLElement): string[] {
  return [root, ...root.querySelectorAll('*')].flatMap((element) =>
    [...element.attributes].filter((attr) => attr.name.startsWith('on')).map((attr) => attr.name),
  );
}

describe('MarkdownView', () => {
  describe('neutralizes XSS', () => {
    it('drops event handlers of raw HTML, and keeps the image', () => {
      const root = render('Look: <img src=x onerror=alert(1)>');

      const img = root.querySelector('img');
      expect(img?.getAttribute('src')).toBe('x');
      expect(eventHandlers(root)).toEqual([]);
      expect(root.innerHTML).not.toContain('alert(1)');
    });

    it('drops `javascript:` URLs, in Markdown links, raw HTML and autolinks', () => {
      const root = render(
        [
          '[click](javascript:alert(1))',
          '<a href="javascript:alert(2)">raw</a>',
          '<a href="JaVaScRiPt&colon;alert(3)">encoded</a>',
          '<javascript:alert(4)>',
          '![img](javascript:alert(5))',
        ].join('\n\n'),
      );

      // markdown-it leaves an invalid Markdown link as text; DOMPurify strips the raw HTML `href`.
      expect(root.querySelectorAll('[href], [src]')).toHaveLength(0);
      expect([...root.querySelectorAll('a')].map((link) => link.textContent)).toEqual([
        'raw',
        'encoded',
      ]);
      expect(root.querySelector('img')).toBeNull();
    });

    it('removes scripts, iframes, styles and forms', () => {
      const root = render(
        [
          '<script>alert(1)</script>',
          '<iframe src="https://evil.example"></iframe>',
          '<style>body { display: none }</style>',
          '<form action="https://evil.example"><input name="q"><button>Go</button></form>',
          '<p style="position:fixed">styled</p>',
          '<svg><script>alert(2)</script></svg>',
        ].join('\n\n'),
      );

      expect(root.querySelector('script, iframe, style, form, button, input')).toBeNull();
      expect(root.querySelector('[style]')).toBeNull();
      expect(root.textContent).toContain('styled');
    });

    it('opens links in a new tab, without access to the page', () => {
      const root = render('[docs](https://example.com/docs) and https://example.com/bare');

      const links = [...root.querySelectorAll('a')];
      expect(links.map((link) => link.getAttribute('href'))).toEqual([
        'https://example.com/docs',
        'https://example.com/bare',
      ]);
      for (const link of links) {
        expect(link.getAttribute('target')).toBe('_blank');
        expect(link.getAttribute('rel')).toBe('noopener noreferrer');
      }
    });

    it('overrides the target and rel of raw HTML links', () => {
      const root = render('<a href="https://example.com" target="_self" rel="opener">x</a>');

      const link = root.querySelector('a');
      expect(link?.getAttribute('target')).toBe('_blank');
      expect(link?.getAttribute('rel')).toBe('noopener noreferrer');
    });
  });

  it('renders a task list with disabled checkboxes, keeping the checked state', () => {
    const root = render('- [ ] Write the tests\n- [x] Read the issue\n- A plain item');

    const items = [...root.querySelectorAll('li')];
    expect(items.map((item) => item.textContent.trim())).toEqual([
      'Write the tests',
      'Read the issue',
      'A plain item',
    ]);
    const boxes = [...root.querySelectorAll<HTMLInputElement>('input[type="checkbox"]')];
    expect(boxes.map((box) => box.checked)).toEqual([false, true]);
    expect(boxes.every((box) => box.disabled)).toBe(true);
  });

  it('disables checkboxes written as raw HTML too', () => {
    const root = render('<input type="checkbox" checked> <input type="text" value="x">');

    const inputs = [...root.querySelectorAll<HTMLInputElement>('input')];
    expect(inputs.map((input) => [input.type, input.checked, input.disabled])).toEqual([
      ['checkbox', true, true],
    ]);
  });

  it('renders a table', () => {
    const root = render('| Status | SP |\n|---|---:|\n| To do | 5 |\n| Done | 3 |');

    const rows = [...root.querySelectorAll('tr')].map((row) =>
      [...row.querySelectorAll('th, td')].map((cell) => cell.textContent),
    );
    expect(rows).toEqual([
      ['Status', 'SP'],
      ['To do', '5'],
      ['Done', '3'],
    ]);
    expect(root.querySelectorAll('thead th')).toHaveLength(2);
  });

  it('renders a fenced code block as text, without interpreting it', () => {
    const root = render('```ts\nconst html = "<b>not bold</b>";\n```');

    const code = root.querySelector('pre > code');
    expect(code?.className).toBe('language-ts');
    expect(code?.textContent).toBe('const html = "<b>not bold</b>";\n');
    expect(root.querySelector('b')).toBeNull();
  });

  it('renders inline Markdown, and keeps line breaks as the forges do', () => {
    const root = render('**bold** and `code` and ~~gone~~\nnext line');

    expect(root.querySelector('strong')?.textContent).toBe('bold');
    expect(root.querySelector('code')?.textContent).toBe('code');
    expect(root.querySelector('s')?.textContent).toBe('gone');
    expect(root.querySelector('br')).not.toBeNull();
  });

  it('shows the empty text for a blank source', () => {
    const wrapper = mount(MarkdownView, {
      props: { source: ' \n\u200B', emptyText: 'No description.' },
    });

    expect(wrapper.find('[data-testid="markdown-view"]').exists()).toBe(false);
    expect(wrapper.get('[data-testid="markdown-empty"]').text()).toBe('No description.');
  });
});
