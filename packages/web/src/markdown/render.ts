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
 * Classes the renderer writes itself. Any other class comes from the issue content, and would
 * apply the app's own utility classes to it (`fixed inset-0` covering the whole app).
 */
const OWN_CLASS = /^(language-[\w+#.-]+|task-list-(container|item|item-checkbox|item-label))$/;

export interface RenderOptions {
  /**
   * Web URL of the repository the content comes from (`https://gitlab.com/group/web`). Relative
   * URLs are resolved against it, as the forge does: `/uploads/…` (files dragged into a GitLab
   * issue) inside the repository, other `/…` paths on its host, the rest below the repository.
   * Without it, relative URLs are dropped, since they would point at KanbAI's own server.
   */
  readonly baseUrl?: string | undefined;
}

/**
 * Renders Markdown written on a forge to HTML that is safe to insert with `v-html`. DOMPurify
 * removes scripts, event handlers and `javascript:` URLs; classes and styles of the content are
 * removed too. Links open in a new tab, without access to this page (`rel="noopener noreferrer"`).
 * The only inputs kept are task list checkboxes, and they are disabled: ticking happens on the
 * forge or in the content editor.
 */
export function renderMarkdown(source: string, options: RenderOptions = {}): string {
  const body = purify.sanitize(markdown.render(source), {
    RETURN_DOM: true,
    FORBID_TAGS: FORBIDDEN_TAGS,
    FORBID_ATTR: ['style'],
    ALLOW_DATA_ATTR: false,
  });
  for (const element of body.querySelectorAll('[class]')) {
    const own = [...element.classList].filter((name) => OWN_CLASS.test(name));
    if (own.length === 0) element.removeAttribute('class');
    else element.setAttribute('class', own.join(' '));
  }
  for (const element of body.querySelectorAll('[href], [src]')) {
    for (const attribute of ['href', 'src']) {
      const url = element.getAttribute(attribute);
      if (url === null) continue;
      const resolved = resolveUrl(url, options.baseUrl);
      if (resolved === null) element.removeAttribute(attribute);
      else if (resolved !== url) element.setAttribute(attribute, resolved);
    }
  }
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

/** `url` made absolute against the repository, as is when already absolute; `null` when it cannot be. */
function resolveUrl(url: string, baseUrl: string | undefined): string | null {
  const trimmed = url.trim();
  // An absolute URL (`https:`, `mailto:`), already checked by DOMPurify.
  if (/^[a-z][a-z\d+.-]*:/i.test(trimmed)) return url;
  if (baseUrl === undefined) return null;
  const repository = baseUrl.replace(/\/+$/, '');
  try {
    if (trimmed.startsWith('/uploads/')) return new URL(repository + trimmed).href;
    if (trimmed.startsWith('#')) return new URL(trimmed, repository).href;
    return new URL(trimmed, `${repository}/`).href;
  } catch {
    return null;
  }
}
