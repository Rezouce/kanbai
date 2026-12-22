/** A Definition of Done criterion, as the content edit takes it. */
export interface DodCriterion {
  readonly text: string;
  readonly checked: boolean;
}

/** Whether two criteria lists have the exact same text and checked state in order. */
export function sameCriteria(a: readonly DodCriterion[], b: readonly DodCriterion[]): boolean {
  return (
    a.length === b.length &&
    a.every((item, index) => item.text === b[index]?.text && item.checked === b[index]?.checked)
  );
}

/** Whitespace and zero-width characters, the same rule as the core's `isBlank`. */
const BLANK = /^[\p{Z}\s\u200B-\u200D\u2060\uFEFF]*$/u;

/** True when `text` holds only Unicode whitespace or zero-width characters. */
export function isBlank(text: string): boolean {
  return BLANK.test(text);
}

/** A list item, with an optional task checkbox: `- [ ] text`, `* [x] text`, `1. text`. */
const LIST_LINE = /^[ \t]*(?:[-*+]|\d+[.)])(?:[ \t]+\[([ xX])\])?(?:[ \t]+(.*))?$/;

/** A top-level list item with a checkbox and some text: `- [ ] a`, `* [X] b`, `1. [x] c`. */
const CHECKBOX_LINE = /^(?:[-*+]|\d+[.)])[ \t]+\[[ xX]\][ \t]+\S/;

/**
 * True when every non-blank line of `markdown` is a top-level checkbox item, in any list syntax
 * the forges render. Such a section reads back into criteria with nothing left out.
 */
export function isChecklist(markdown: string): boolean {
  return markdown
    .split(/\r\n?|\n/)
    .filter((line) => !isBlank(line))
    .every((line) => CHECKBOX_LINE.test(line));
}

/** A criterion text that itself starts with a checkbox, which reading it back would take off. */
const LEADING_CHECKBOX = /^\[[ xX]\](?:[ \t]|$)/;

/** The criteria as a plain Markdown list, one `- text` line each: their checked state is not shown. */
export function formatDod(criteria: readonly DodCriterion[]): string {
  return criteria
    .map(({ text }) => text.trim())
    .map((text) => `- ${LEADING_CHECKBOX.test(text) ? '[ ] ' : ''}${text}`)
    .join('\n');
}

/**
 * Reads criteria back from Markdown: one criterion per line. A list marker and a checkbox are
 * taken off the text; a line without a checkbox is an unchecked criterion. Blank lines and items
 * are left out.
 */
export function parseDod(markdown: string): DodCriterion[] {
  return nonBlank(parseLines(markdown));
}

function parseLines(markdown: string): DodCriterion[] {
  return markdown.split(/\r\n?|\n/).map((line) => {
    const match = LIST_LINE.exec(line);
    if (match === null) {
      return { text: line.trim(), checked: false };
    }
    return { text: (match[2] ?? '').trim(), checked: match[1] !== undefined && match[1] !== ' ' };
  });
}

/**
 * The lines of a `formatDod` list after an edit of its text, blank ones included. The list does not
 * show which criteria are checked on the forge, so each line gets that state from `before`, the
 * lines before the edit: a line keeps it when others are added or removed around it, and while its
 * own text changes, even emptied then typed again. `checkedTexts` holds the texts seen checked
 * since the list was opened: a line cut then pasted elsewhere, or restored by an undo, is checked
 * again. A checkbox typed in the list is taken off the text and checks nothing.
 */
export function editDodLines(
  markdown: string,
  before: readonly DodCriterion[],
  checkedTexts: ReadonlySet<string>,
): DodCriterion[] {
  const texts = parseLines(markdown).map((line) => line.text);
  const shortest = Math.min(texts.length, before.length);
  let head = 0;
  while (head < shortest && texts[head] === before[head]?.text) head++;
  let tail = 0;
  while (tail < shortest - head && texts.at(-1 - tail) === before.at(-1 - tail)?.text) tail++;
  const replaced = before.slice(head, before.length - tail);
  const written = texts.slice(head, texts.length - tail);

  const isChecked = (text: string, index: number): boolean => {
    const same = replaced.find((line) => line.text === text);
    if (same !== undefined) return same.checked;
    const edited = replaced[index];
    if (edited !== undefined && !written.includes(edited.text)) {
      if (edited.checked || !isBlank(edited.text)) return edited.checked;
    }
    return checkedTexts.has(text) && texts.filter((other) => other === text).length === 1;
  };
  return [
    ...before.slice(0, head),
    ...written.map((text, index) => ({ text, checked: isChecked(text, index) })),
    ...before.slice(before.length - tail),
  ];
}

/**
 * Definition of Done as `POST /api/tasks` and `PATCH /api/tasks/…` take it: blank criteria left
 * out, `- [x] text` for a criterion checked on the forge, so that its checked state is kept. Every
 * other one is written as an unchecked checkbox, so a text that looks like a checkbox is kept as
 * text.
 */
export function dodEntries(criteria: readonly DodCriterion[]): string[] {
  return nonBlank(criteria).map(({ text, checked }) => {
    const line = text.replace(/\s*[\r\n]+\s*/g, ' ').trim();
    return `- [${checked ? 'x' : ' '}] ${line}`;
  });
}

export function nonBlank(criteria: readonly DodCriterion[]): DodCriterion[] {
  return criteria.filter((criterion) => !isBlank(criterion.text));
}
