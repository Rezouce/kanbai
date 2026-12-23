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

/**
 * Reads back a `formatDod` list edited as text. The list does not show which criteria are checked
 * on the forge, so each one gets that state from the criterion of `before`, the list as it was
 * opened, that it is the same as or a new wording of. Any other one is new, and not checked.
 */
export function parseEditedDod(markdown: string, before: readonly DodCriterion[]): DodCriterion[] {
  const edited = parseDod(markdown);
  const opened = nonBlank(before).map(({ text, checked }) => ({ text: text.trim(), checked }));
  const sources = new Map<number, number>();
  const taken = new Set<number>();
  const pair = (index: number, place: number): void => {
    if (sources.has(index) || taken.has(place)) return;
    sources.set(index, place);
    taken.add(place);
  };
  const isSame = (index: number, place: number): boolean =>
    edited[index] !== undefined && edited[index].text === opened[place]?.text;

  const pairUnchangedEnds = (): void => {
    for (let i = 0; isSame(i, i); i++) pair(i, i);
    for (let i = 1; isSame(edited.length - i, opened.length - i); i++) {
      pair(edited.length - i, opened.length - i);
    }
  };

  pairUnchangedEnds();
  edited
    .flatMap(({ text }, index) =>
      opened.map((source, place) => ({ index, place, closeness: closeness(text, source.text) })),
    )
    .filter((candidate) => candidate.closeness > 0)
    .sort((a, b) => b.closeness - a.closeness)
    .forEach(({ index, place }) => pair(index, place));

  return edited.map(({ text }, index) => ({
    text,
    checked: opened[sources.get(index) ?? -1]?.checked ?? false,
  }));
}

/**
 * How close two wordings of a criterion are, 0 for two different criteria: those that share less
 * than half of the words of the shorter one. Words added to a criterion do not make it another one.
 */
function closeness(a: string, b: string): number {
  if (a === b) return Number.MAX_VALUE;
  const [shorter, longer] = [words(a), words(b)].sort((x, y) => x.length - y.length);
  if (shorter === undefined || longer === undefined || shorter.length === 0) return 0;
  const shared = shorter.filter((word) => longer.some((other) => isSameWord(word, other))).length;
  return shared * 2 < shorter.length ? 0 : shared / shorter.length + similarity(a, b);
}

function words(text: string): string[] {
  return [...new Set(text.toLowerCase().match(/[\p{L}\p{N}]+/gu) ?? [])];
}

/** The same word, or one with a typo fixed or another ending. */
function isSameWord(a: string, b: string): boolean {
  return a === b || similarity(a, b) > 0.6;
}

/** Share of the pairs of letters two texts have in common (Dice coefficient), case ignored. */
function similarity(a: string, b: string): number {
  const left = letterPairs(a);
  const right = letterPairs(b);
  const common = [...left].filter((pair) => right.has(pair)).length;
  return left.size + right.size === 0 ? 0 : (2 * common) / (left.size + right.size);
}

function letterPairs(text: string): Set<string> {
  const letters = [...text.toLowerCase()];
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
