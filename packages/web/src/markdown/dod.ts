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
    .map(({ text }) => oneLine(text))
    .map((text) => `- ${LEADING_CHECKBOX.test(text) ? '[ ] ' : ''}${text}`)
    .join('\n');
}

/**
 * Reads criteria back from Markdown: one criterion per line. A list marker and a checkbox are
 * taken off the text; a line without a checkbox is an unchecked criterion. Blank lines and items
 * are left out.
 */
export function parseDod(markdown: string): DodCriterion[] {
  const lines = markdown.split(/\r\n?|\n/).map((line) => {
    const match = LIST_LINE.exec(line);
    if (match === null) {
      return { text: line.trim(), checked: false };
    }
    return { text: (match[2] ?? '').trim(), checked: match[1] !== undefined && match[1] !== ' ' };
  });
  return nonBlank(lines);
}

/**
 * Reads back a `formatDod` list edited as text. The list does not show which criteria are checked
 * on the forge, so each line gets that state from the criterion of `before`, the list as it was
 * opened, that has the same text. Lines are paired in order first, the longest run of unchanged
 * lines (a line diff), so that among criteria with the same text each keeps its own state; a line
 * moved out of that order is then paired with an unpaired criterion of the same text. Any other
 * line, a reworded criterion included, is new and not checked.
 */
export function parseEditedDod(markdown: string, before: readonly DodCriterion[]): DodCriterion[] {
  const edited = parseDod(markdown).map(({ text }) => text);
  const opened = nonBlank(before).map(({ text, checked }) => ({ text: text.trim(), checked }));
  const sources = pairUnchangedLines(
    edited,
    opened.map(({ text }) => text),
  );
  const taken = new Set(sources.values());
  edited.forEach((text, index) => {
    if (sources.has(index)) return;
    const place = opened.findIndex((source, at) => !taken.has(at) && source.text === text);
    if (place < 0) return;
    sources.set(index, place);
    taken.add(place);
  });

  return edited.map((text, index) => ({
    text,
    checked: opened[sources.get(index) ?? -1]?.checked ?? false,
  }));
}

/**
 * Pairs the lines of `after` with those of `before` that a line diff keeps unchanged: the most
 * lines with the same text, in the same order. Maps the index of each paired line of `after` to
 * the index of its line in `before`.
 */
function pairUnchangedLines(
  after: readonly string[],
  before: readonly string[],
): Map<number, number> {
  // common[i * width + j]: how many lines `after` from i and `before` from j keep, in order.
  const width = before.length + 1;
  const common = new Array<number>((after.length + 1) * width).fill(0);
  const kept = (i: number, j: number): number => common[i * width + j] ?? 0;
  for (let i = after.length - 1; i >= 0; i--) {
    for (let j = before.length - 1; j >= 0; j--) {
      common[i * width + j] =
        after[i] === before[j] ? kept(i + 1, j + 1) + 1 : Math.max(kept(i + 1, j), kept(i, j + 1));
    }
  }
  const pairs = new Map<number, number>();
  for (let i = 0, j = 0; i < after.length && j < before.length;) {
    if (after[i] === before[j]) pairs.set(i++, j++);
    else if (kept(i + 1, j) > kept(i, j + 1)) i++;
    // On a tie, the line of `before` is the one changed: the line of `after` may still match the next.
    else j++;
  }
  return pairs;
}

/**
 * Definition of Done as `POST /api/tasks` and `PATCH /api/tasks/…` take it: blank criteria left
 * out, `- [x] text` for a criterion checked on the forge, so that its checked state is kept. Every
 * other one is written as an unchecked checkbox, so a text that looks like a checkbox is kept as
 * text.
 */
export function dodEntries(criteria: readonly DodCriterion[]): string[] {
  return nonBlank(criteria).map(({ text, checked }) => {
    return `- [${checked ? 'x' : ' '}] ${oneLine(text)}`;
  });
}

/** A criterion's text on one line, as both the forge and the Markdown mode write a criterion. */
function oneLine(text: string): string {
  return text.replace(/\s*[\r\n]+\s*/g, ' ').trim();
}

function nonBlank(criteria: readonly DodCriterion[]): DodCriterion[] {
  return criteria.filter((criterion) => !isBlank(criterion.text));
}
