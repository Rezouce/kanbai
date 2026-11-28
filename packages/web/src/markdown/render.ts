import { tasklist } from '@mdit/plugin-tasklist';
import DOMPurify from 'dompurify';
import MarkdownIt from 'markdown-it';

/**
 * Markdown as the forges show it in issues and comments: raw HTML allowed (issues often hold
 * `<details>` or `<img>` written on the forge), tables, strikethrough, task lists, bare URLs turned
 * into links, and a line break wherever the text has one.
 */
const markdown = new MarkdownIt({ html: true, linkify: true, breaks: true }).use(tasklist, {
  disabled: true,
});

const purify = DOMPurify(window);

/** Tags that would let issue content act on the page or restyle it. */
const FORBIDDEN_TAGS = ['style', 'form', 'button', 'select', 'option', 'textarea'];

/**
 * Renders Markdown written on a forge to HTML that is safe to insert with `v-html`. DOMPurify
 * removes scripts, event handlers and `javascript:` URLs. Links open in a new tab, without access
 * to this page (`rel="noopener noreferrer"`). The only inputs kept are task list checkboxes, and
 * they are disabled: ticking happens on the forge or in the content editor.
 */
export function renderMarkdown(source: string): string {
  const body = purify.sanitize(markdown.render(source), {
    RETURN_DOM: true,
    FORBID_TAGS: FORBIDDEN_TAGS,
    FORBID_ATTR: ['style'],
    ALLOW_DATA_ATTR: false,
  });
  for (const link of body.querySelectorAll('a[href]')) {
    link.setAttribute('target', '_blank');
    link.setAttribute('rel', 'noopener noreferrer');
  }
  for (const input of body.querySelectorAll('input')) {
    if (input.type === 'checkbox') {
      input.disabled = true;
    } else {
      input.remove();
    }
  }
  return body.innerHTML;
}
