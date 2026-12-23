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
  const lines = markdown.split(/\r\n?|\n/).map((line) => {
    const match = LIST_LINE.exec(line);
    if (match === null) {
      return { text: line.trim(), checked: false };
    }
    return { text: (match[2] ?? '').trim(), checked: match[1] !== undefined && match[1] !== ' ' };
  });
  return nonBlank(lines);
}

const REWORDING_THRESHOLD = 0.5;

/**
 * Reads back a `formatDod` list edited as text. The list does not show which criteria are checked
 * on the forge, so each one gets that state from the criterion of `opened`, the list before the
 * edit, that has the same text or the closest wording. Any other one is new, and not checked.
 */
export function parseEditedDod(markdown: string, opened: readonly DodCriterion[]): DodCriterion[] {
  const edited = parseDod(markdown);
  const pairs = edited
    .flatMap(({ text }, index) =>
      opened.map((source, place) => ({
        index,
        source,
        closeness: text === source.text.trim() ? Infinity : similarity(text, source.text),
        distance: Math.abs(index - place),
      })),
    )
    .filter(({ closeness }) => closeness > REWORDING_THRESHOLD)
    .sort((a, b) =>
      a.closeness === b.closeness ? a.distance - b.distance : b.closeness - a.closeness,
    );

  const sources = new Map<number, DodCriterion>();
  const taken = new Set<DodCriterion>();
  for (const { index, source } of pairs) {
    if (sources.has(index) || taken.has(source)) continue;
    sources.set(index, source);
    taken.add(source);
  }
  return edited.map(({ text }, index) => ({ text, checked: sources.get(index)?.checked ?? false }));
}

/** Share of the pairs of letters two texts have in common (Dice coefficient), case ignored. */
function similarity(a: string, b: string): number {
  const left = letterPairs(a);
  const right = letterPairs(b);
  const common = [...left].filter((pair) => right.has(pair)).length;
  return left.size + right.size === 0 ? 0 : (2 * common) / (left.size + right.size);
}

function letterPairs(text: string): Set<string> {
  const letters = [...text.trim().toLowerCase()];
  return new Set(letters.slice(1).map((letter, index) => `${letters[index]}${letter}`));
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

function nonBlank(criteria: readonly DodCriterion[]): DodCriterion[] {
  return criteria.filter((criterion) => !isBlank(criterion.text));
}
