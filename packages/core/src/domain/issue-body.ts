/** First line of every body KanbAI writes. */
export const ISSUE_BODY_MARKER = '<!-- kanbai:task v1 -->';

export const DESCRIPTION_HEADING = '## Description';
export const DEFINITION_OF_DONE_HEADING = '## Definition of Done';

/** What `formatIssueBody` writes. */
export interface IssueBodyInput {
  /** Free Markdown, may be empty. */
  readonly description: string;
  /** One entry per criterion: plain text, or a line already written `- [ ] text` / `- [x] text`. */
  readonly definitionOfDone: readonly string[];
}

export interface Criterion {
  readonly text: string;
  readonly checked: boolean;
}

/** What `parseIssueBody` reads back from a body, whoever wrote it. */
export interface ParsedIssueBody {
  /**
   * Content of the `## Description` section, without surrounding blank lines. When the body has
   * no such section: the text before the first `## ` heading, without the marker.
   */
  readonly description: string;
  /** Content of the `## Definition of Done` section, without surrounding blank lines. Null when the section is absent. */
  readonly definitionOfDone: string | null;
  /** Checkbox items of the Definition of Done section, in order. */
  readonly criteria: readonly Criterion[];
  /** Whether the body contains the KanbAI marker comment. */
  readonly hasMarker: boolean;
}

export type IssueBodyErrorCode = 'dod-required';

export interface IssueBodyError {
  readonly code: IssueBodyErrorCode;
  /** English explanation, shown in the UI and the CLI. */
  readonly message: string;
}

/** Whitespace (category Z and the ASCII controls such as tab and newline) and zero-width characters. */
const BLANK = /^[\p{Z}\s\u200B-\u200D\u2060\uFEFF]*$/u;

/** True when `text` holds only Unicode whitespace or zero-width characters (U+200B, U+200C, U+200D, U+2060, U+FEFF). */
export function isBlank(text: string): boolean {
  return BLANK.test(text);
}

/** A list item with a task checkbox: `- [ ] text`, `* [x] text`, `1. [X] text`. */
const CHECKBOX_LINE = /^[ \t]*(?:[-*+]|\d+[.)])[ \t]+\[([ xX])\](?:[ \t]+(.*))?$/;
const HEADING_LINE = /^##[ \t]+(.*?)[ \t]*$/;
const FENCE_LINE = /^[ \t]{0,3}(`{3,}|~{3,})/;
const MARKER_PATTERN = /<!--[ \t]*kanbai:task[ \t]+v1[ \t]*-->/;

function parseCheckbox(line: string): Criterion | null {
  const match = CHECKBOX_LINE.exec(line);
  if (match === null) {
    return null;
  }
  return { checked: match[1] !== ' ', text: (match[2] ?? '').trim() };
}

/** Text of a criterion entry given to `formatIssueBody` or `validateNewTaskBody`, without its checkbox. */
function criterionText(entry: string): string {
  return parseCheckbox(entry)?.text ?? entry;
}

/** Joins lines and removes the blank lines around them. */
function sectionText(lines: readonly string[]): string {
  return lines
    .join('\n')
    .replace(/^(?:[ \t]*\n)+/, '')
    .trimEnd();
}

/**
 * Writes the body of a new issue: the marker, `## Description`, `## Definition of Done`. Each
 * criterion becomes `- [ ] <text>`; a line already written as a checkbox is kept as is. Blank
 * criteria are left out. Check the input with `validateNewTaskBody` first.
 */
export function formatIssueBody(input: IssueBodyInput): string {
  const description = sectionText(input.description.replace(/\r\n?/g, '\n').split('\n'));
  const criteria = input.definitionOfDone
    .map((entry) => entry.replace(/\s*[\r\n]+\s*/g, ' ').trim())
    .filter((entry) => !isBlank(criterionText(entry)))
    .map((entry) => (parseCheckbox(entry) === null ? `- [ ] ${entry}` : entry));
  return [
    ISSUE_BODY_MARKER,
    DESCRIPTION_HEADING,
    '',
    ...(description === '' ? [] : [description, '']),
    DEFINITION_OF_DONE_HEADING,
    '',
    ...criteria,
    '',
  ].join('\n');
}

interface Section {
  readonly heading: string;
  readonly lines: string[];
}

/**
 * Reads a body back, as KanbAI wrote it or as edited on the forge: CRLF line endings, extra
 * sections, missing marker or sections. Sections are found by their `## ` heading, compared
 * case-insensitively once trimmed, and run until the next `## ` heading. Headings inside fenced
 * code blocks are ignored. When a section appears twice, the first one is used.
 */
export function parseIssueBody(body: string): ParsedIssueBody {
  const lines = body.replace(/\r\n?/g, '\n').split('\n');
  const preamble: string[] = [];
  const sections: Section[] = [];
  let fence: string | null = null;
  let hasMarker = false;

  for (const line of lines) {
    const fenceMatch = FENCE_LINE.exec(line);
    if (fenceMatch?.[1] !== undefined) {
      const delimiter = fenceMatch[1];
      if (fence === null) {
        fence = delimiter;
      } else if (delimiter[0] === fence[0] && delimiter.length >= fence.length) {
        fence = null;
      }
    }
    const heading = fence === null ? HEADING_LINE.exec(line) : null;
    if (heading !== null) {
      sections.push({ heading: (heading[1] ?? '').toLowerCase(), lines: [] });
      continue;
    }
    if (fence === null && MARKER_PATTERN.test(line)) {
      hasMarker = true;
      const rest = line.replace(MARKER_PATTERN, '');
      if (isBlank(rest)) {
        continue;
      }
    }
    (sections.at(-1)?.lines ?? preamble).push(line);
  }

  const section = (heading: string): Section | undefined =>
    sections.find((candidate) => candidate.heading === heading.slice(3).toLowerCase());
  const description = section(DESCRIPTION_HEADING);
  const definitionOfDone = section(DEFINITION_OF_DONE_HEADING);

  return {
    description: sectionText(description?.lines ?? preamble),
    definitionOfDone: definitionOfDone === undefined ? null : sectionText(definitionOfDone.lines),
    criteria: definitionOfDone?.lines.flatMap((line) => parseCheckbox(line) ?? []) ?? [],
    hasMarker,
  };
}

/** Checks the body of a new task: the Definition of Done needs at least one criterion with non-blank text. */
export function validateNewTaskBody(input: IssueBodyInput): readonly IssueBodyError[] {
  const errors: IssueBodyError[] = [];
  if (input.definitionOfDone.every((entry) => isBlank(criterionText(entry)))) {
    errors.push({
      code: 'dod-required',
      message: 'The Definition of Done needs at least one criterion with text.',
    });
  }
  return errors;
}
