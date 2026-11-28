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
/** A level 2 ATX heading: up to 3 spaces of indentation, an optional closing sequence of `#`s. */
const HEADING_LINE = /^ {0,3}##[ \t]+(.*?)(?:[ \t]+#+)?[ \t]*$/;
/** CommonMark fences: a backtick fence's info string has no backtick, a closing fence has nothing after it. */
const OPENING_FENCE = /^( {0,3})(?:(`{3,})[^`]*|(~{3,}).*)$/;
const CLOSING_FENCE = /^ {0,3}(`{3,}|~{3,})[ \t]*$/;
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

/** What a line of the body is: Markdown text, part of a fenced code block, or part of an HTML comment block. */
type LineKind = 'text' | 'code' | 'comment';

interface BlockScan {
  /** Kind of each line. Fence lines are `code`, the lines that open and close a comment are `comment`. */
  readonly kinds: readonly LineKind[];
  /**
   * Line that closes the block left open at the end, so that it does not hide what follows: the
   * fence with its indentation (a block inside a list item closes in that item), or `-->`. Null
   * when every block is closed.
   */
  readonly closingLine: string | null;
}

const LIST_ITEM_LINE = /^[ \t]*(?:[-*+]|\d+[.)])(?:[ \t]|$)/;
/** A CommonMark HTML block of type 2: starts with `<!--`, ends at the first line containing `-->`. */
const OPENING_COMMENT = /^ {0,3}<!--/;
const COMMENT_END = '-->';
const indentation = (line: string): number => /^ */.exec(line)?.[0].length ?? 0;

/**
 * Finds the fenced code blocks and the HTML comment blocks, line by line. An approximation of
 * CommonMark that covers what matters here: fence characters and lengths, a fence opened indented
 * inside a list item, which ends at the first non-blank line indented less than its fence (that
 * line leaves the item), and comments, which run until `-->`, past the end of the body if needed.
 */
function scanBlocks(lines: readonly string[]): BlockScan {
  const kinds: LineKind[] = [];
  let fence: string | null = null;
  let indent = '';
  let inComment = false;
  let inListItem = false;
  let endsOnDedent = false;
  for (const line of lines) {
    if (inComment) {
      kinds.push('comment');
      inComment = !line.includes(COMMENT_END);
      continue;
    }
    const leavesListItem = endsOnDedent && !isBlank(line) && indentation(line) < indent.length;
    if (fence !== null && !leavesListItem) {
      kinds.push('code');
      const closing = CLOSING_FENCE.exec(line)?.[1];
      if (closing !== undefined && closing[0] === fence[0] && closing.length >= fence.length) {
        fence = null;
      }
      continue;
    }
    const opening = OPENING_FENCE.exec(line);
    fence = opening?.[2] ?? opening?.[3] ?? null;
    indent = opening?.[1] ?? '';
    endsOnDedent = fence !== null && inListItem && indent.length > 0;
    if (fence !== null) {
      kinds.push('code');
    } else if (OPENING_COMMENT.test(line)) {
      kinds.push('comment');
      inComment = !line.slice(line.indexOf('<!--') + 4).includes(COMMENT_END);
    } else {
      kinds.push('text');
    }
    if (LIST_ITEM_LINE.test(line)) {
      inListItem = true;
    } else if (!isBlank(line) && indentation(line) === 0) {
      inListItem = false;
    }
  }
  const closingLine = inComment ? COMMENT_END : fence === null ? null : indent + fence;
  return { kinds, closingLine };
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
 * criteria are left out. A code block or HTML comment left open in the description is closed, so
 * that it does not hide the Definition of Done. Check the input with `validateNewTaskBody` first.
 */
export function formatIssueBody(input: IssueBodyInput): string {
  const descriptionLines = input.description.replace(/\r\n?/g, '\n').split('\n');
  const { closingLine } = scanBlocks(descriptionLines);
  const description = sectionText(
    closingLine === null ? descriptionLines : [...descriptionLines, closingLine],
  );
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
  /** Lines of the section outside code blocks and HTML comments. */
  readonly textLines: string[];
}

/**
 * Reads a body back, as KanbAI wrote it or as edited on the forge: CRLF line endings, extra
 * sections, missing marker or sections. Sections are found by their `## ` heading (indented up to
 * 3 spaces, optional closing `#`s), compared case-insensitively once trimmed, and run until the
 * next `## ` heading. Headings and checkboxes inside fenced code blocks and HTML comments are
 * ignored, since the forge does not show them. When a section appears twice, the first one is used.
 */
export function parseIssueBody(body: string): ParsedIssueBody {
  const lines = body.replace(/\r\n?/g, '\n').split('\n');
  const preamble: string[] = [];
  const sections: Section[] = [];
  const { kinds } = scanBlocks(lines);
  let hasMarker = false;

  for (const [index, line] of lines.entries()) {
    const kind = kinds[index] ?? 'text';
    const heading = kind === 'text' ? HEADING_LINE.exec(line) : null;
    if (heading !== null) {
      sections.push({ heading: (heading[1] ?? '').toLowerCase(), lines: [], textLines: [] });
      continue;
    }
    if (kind !== 'code' && MARKER_PATTERN.test(line)) {
      hasMarker = true;
      const rest = line.replace(MARKER_PATTERN, '');
      if (isBlank(rest)) {
        continue;
      }
    }
    const current = sections.at(-1);
    (current?.lines ?? preamble).push(line);
    if (kind === 'text') {
      current?.textLines.push(line);
    }
  }

  const section = (heading: string): Section | undefined =>
    sections.find((candidate) => candidate.heading === heading.slice(3).toLowerCase());
  const description = section(DESCRIPTION_HEADING);
  const definitionOfDone = section(DEFINITION_OF_DONE_HEADING);

  return {
    description: sectionText(description?.lines ?? preamble),
    definitionOfDone: definitionOfDone === undefined ? null : sectionText(definitionOfDone.lines),
    criteria: definitionOfDone?.textLines.flatMap((line) => parseCheckbox(line) ?? []) ?? [],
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
