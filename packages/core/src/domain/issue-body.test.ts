import { describe, expect, it } from 'vitest';
import {
  formatIssueBody,
  isBlank,
  parseIssueBody,
  rewriteIssueBody,
  validateNewTaskBody,
  type IssueBodyInput,
} from './issue-body.js';

describe('formatIssueBody', () => {
  it('writes the template', () => {
    expect(
      formatIssueBody({
        description: 'Limit login attempts per IP.',
        definitionOfDone: ['Requests above 5/min get a 429', 'The limit is documented'],
      }),
    ).toBe(
      [
        '<!-- kanbai:task v1 -->',
        '## Description',
        '',
        'Limit login attempts per IP.',
        '',
        '## Definition of Done',
        '',
        '- [ ] Requests above 5/min get a 429',
        '- [ ] The limit is documented',
        '',
      ].join('\n'),
    );
  });

  it('writes an empty description as an empty section', () => {
    expect(formatIssueBody({ description: '  \n', definitionOfDone: ['Done'] })).toBe(
      '<!-- kanbai:task v1 -->\n## Description\n\n## Definition of Done\n\n- [ ] Done\n',
    );
  });

  it('keeps already formatted checkbox lines and leaves blank criteria out', () => {
    const body = formatIssueBody({
      description: '',
      definitionOfDone: ['- [x] Already done', '* [ ] Starred', ' ', '- [ ] \u200B', 'Plain'],
    });
    expect(body.split('\n').filter((line) => line.includes('['))).toEqual([
      '- [x] Already done',
      '* [ ] Starred',
      '- [ ] Plain',
    ]);
  });

  it('closes a code block left open in the description', () => {
    const input = { description: 'Run:\n\n````sh\npnpm test', definitionOfDone: ['Passes'] };
    const body = formatIssueBody(input);
    expect(body).toContain('pnpm test\n````\n\n## Definition of Done');
    expect(parseIssueBody(body).criteria).toEqual([{ text: 'Passes', checked: false }]);
    expect(validateNewTaskBody(input)).toEqual([]);
  });

  it('closes a code block left open in a list item with its indentation', () => {
    const body = formatIssueBody({
      description: 'Steps:\n\n- Run\n  ```sh\n  pnpm test',
      definitionOfDone: ['Passes'],
    });
    expect(body).toContain('  pnpm test\n  ```\n\n## Definition of Done');
  });

  it('adds no fence when the list item of an open code block has ended', () => {
    const description = 'Steps:\n\n- Run\n  ```sh\n  pnpm test\n\nThen deploy.';
    const body = formatIssueBody({ description, definitionOfDone: ['Passes'] });
    expect(body).toContain('Then deploy.\n\n## Definition of Done');
    expect(parseIssueBody(body)).toMatchObject({
      description,
      criteria: [{ text: 'Passes', checked: false }],
    });
  });

  it('closes an HTML comment left open in the description', () => {
    const input = { description: 'Context\n\n<!-- todo: fill in', definitionOfDone: ['Passes'] };
    const body = formatIssueBody(input);
    expect(body).toContain('<!-- todo: fill in\n-->\n\n## Definition of Done');
    expect(parseIssueBody(body)).toMatchObject({
      description: 'Context\n\n<!-- todo: fill in\n-->',
      criteria: [{ text: 'Passes', checked: false }],
    });
  });

  it('closes an HTML comment left open in a list item with its indentation', () => {
    const body = formatIssueBody({ description: '- item\n  <!-- x', definitionOfDone: ['Passes'] });
    expect(body).toContain('- item\n  <!-- x\n  -->\n\n## Definition of Done');
  });

  it('adds no closing when the list item of an open HTML comment has ended', () => {
    const description = '- item\n  <!-- x\n\nThen deploy.';
    const body = formatIssueBody({ description, definitionOfDone: ['Passes'] });
    expect(body).toContain('Then deploy.\n\n## Definition of Done');
    expect(parseIssueBody(body).criteria).toEqual([{ text: 'Passes', checked: false }]);
  });

  it('adds nothing after a closed HTML comment', () => {
    expect(
      formatIssueBody({ description: '<!-- hint -->\nText', definitionOfDone: ['Passes'] }),
    ).toContain('<!-- hint -->\nText\n\n## Definition of Done');
  });

  it('writes a criterion with line breaks on one line', () => {
    expect(formatIssueBody({ description: '', definitionOfDone: ['First\r\n  second'] })).toContain(
      '- [ ] First second\n',
    );
  });
});

describe('parseIssueBody round trip', () => {
  it.each<IssueBodyInput>([
    { description: 'Limit login attempts.', definitionOfDone: ['A 429 above 5/min'] },
    { description: '', definitionOfDone: ['Only criterion'] },
    {
      description: 'Multi-line\n\n- a list\n- [ ] a checkbox in the description\n\n### Sub heading',
      definitionOfDone: ['First', '- [x] Second, already done', 'Third with `code`'],
    },
    { description: 'Windows\r\nline endings', definitionOfDone: ['Done'] },
  ])('returns the same description and criteria for %j', (input) => {
    const parsed = parseIssueBody(formatIssueBody(input));
    expect(parsed.description).toBe(input.description.replace(/\r\n/g, '\n'));
    expect(parsed.criteria).toEqual(
      input.definitionOfDone.map((entry) => ({
        text: entry.replace(/^- \[[ x]\] /, ''),
        checked: entry.startsWith('- [x] '),
      })),
    );
    expect(parsed.hasMarker).toBe(true);
  });
});

describe('parseIssueBody', () => {
  it('reads a body edited on GitHub: CRLF, an extra section, ticked boxes', () => {
    const body = [
      '<!-- kanbai:task v1 -->',
      '## Description',
      '',
      'Limit login attempts.',
      '',
      '## Notes',
      '',
      '- [ ] not a criterion',
      '',
      '## Definition of Done',
      '',
      '- [x] A 429 above 5/min',
      '- [X] Logged',
      '- [ ] Documented',
      '',
    ].join('\r\n');
    expect(parseIssueBody(body)).toEqual({
      description: 'Limit login attempts.',
      definitionOfDone: '- [x] A 429 above 5/min\n- [X] Logged\n- [ ] Documented',
      criteria: [
        { text: 'A 429 above 5/min', checked: true },
        { text: 'Logged', checked: true },
        { text: 'Documented', checked: false },
      ],
      hasMarker: true,
    });
  });

  it('matches headings case-insensitively once trimmed', () => {
    const parsed = parseIssueBody('##   DESCRIPTION  \nText\n## definition of DONE\t\n- [ ] One');
    expect(parsed.description).toBe('Text');
    expect(parsed.criteria).toEqual([{ text: 'One', checked: false }]);
  });

  it('reads headings indented up to 3 spaces or with a closing sequence', () => {
    for (const heading of [
      '   ## Definition of Done',
      '## Definition of Done ##',
      '## Definition of Done #',
    ]) {
      expect(parseIssueBody(`${heading}\n- [ ] One`).criteria, heading).toEqual([
        { text: 'One', checked: false },
      ]);
    }
    expect(parseIssueBody('## C#\nText').definitionOfDone).toBeNull();
    expect(parseIssueBody('    ## Definition of Done\n- [ ] One').definitionOfDone).toBeNull();
  });

  it('ignores headings and checkboxes inside HTML comments', () => {
    const parsed = parseIssueBody(
      [
        '<!-- kanbai:task v1 -->',
        '## Description',
        '<!--',
        '## Definition of Done',
        '- [ ] hidden',
        '-->',
        '## Definition of Done',
        '- [ ] Shown',
        '<!-- - [ ] hidden too -->',
      ].join('\n'),
    );
    expect(parsed.hasMarker).toBe(true);
    expect(parsed.description).toBe('<!--\n## Definition of Done\n- [ ] hidden\n-->');
    expect(parsed.criteria).toEqual([{ text: 'Shown', checked: false }]);
    expect(parseIssueBody('<!-- open\n## Definition of Done\n- [ ] x').definitionOfDone).toBeNull();
  });

  it('ends an HTML comment of a list item when the item ends', () => {
    const parsed = parseIssueBody('- item\n  <!-- x\n\n## Definition of Done\n\n- [ ] a');
    expect(parsed.definitionOfDone).toBe('- [ ] a');
    expect(parsed.criteria).toEqual([{ text: 'a', checked: false }]);
  });

  it('ends a section at the next level 2 heading only', () => {
    const parsed = parseIssueBody(
      '## Description\nIntro\n### Details\nMore\n#### Deeper\n## Definition of Done\n- [ ] One\n## After\n- [ ] Not a criterion',
    );
    expect(parsed.description).toBe('Intro\n### Details\nMore\n#### Deeper');
    expect(parsed.definitionOfDone).toBe('- [ ] One');
    expect(parsed.criteria).toHaveLength(1);
  });

  it('reads a body without marker', () => {
    const parsed = parseIssueBody('## Description\n\nText\n\n## Definition of Done\n\n- [ ] One');
    expect(parsed.hasMarker).toBe(false);
    expect(parsed.criteria).toEqual([{ text: 'One', checked: false }]);
  });

  it('returns a null Definition of Done when the section is missing', () => {
    const parsed = parseIssueBody('<!-- kanbai:task v1 -->\n## Description\n\nText');
    expect(parsed).toEqual({
      description: 'Text',
      definitionOfDone: null,
      criteria: [],
      hasMarker: true,
    });
  });

  it('returns an empty description when the section is empty', () => {
    const parsed = parseIssueBody(
      '<!-- kanbai:task v1 -->\r\n## Description\r\n\r\n## Definition of Done\r\n\r\n- [ ] One\r\n',
    );
    expect(parsed.description).toBe('');
    expect(parsed.definitionOfDone).toBe('- [ ] One');
  });

  it('uses the text before the first heading as description when the section is missing', () => {
    const parsed = parseIssueBody(
      '<!-- kanbai:task v1 -->\nWritten on the forge.\n\n## Definition of Done\n- [ ] One',
    );
    expect(parsed.description).toBe('Written on the forge.');
    expect(parsed.hasMarker).toBe(true);
  });

  it('keeps the sections of an issue written on the forge in its description', () => {
    const parsed = parseIssueBody(
      [
        '## Context',
        'Every beast has its own model.',
        '',
        '## Definition of Done',
        '- [ ] One',
        '## Proposal',
        'A pool of models.',
      ].join('\r\n'),
    );
    expect(parsed.description).toBe(
      '## Context\nEvery beast has its own model.\n\n## Proposal\nA pool of models.',
    );
    expect(parsed.criteria).toEqual([{ text: 'One', checked: false }]);
    expect(parseIssueBody('## Context\nText.').description).toBe('## Context\nText.');
  });

  it('reads an empty body', () => {
    expect(parseIssueBody('')).toEqual({
      description: '',
      definitionOfDone: null,
      criteria: [],
      hasMarker: false,
    });
  });

  it('keeps an empty section and reads other list styles', () => {
    expect(parseIssueBody('## Definition of Done\n').definitionOfDone).toBe('');
    expect(
      parseIssueBody(
        '## Definition of Done\n* [ ] Star\n+ [x] Plus\n1. [ ] Ordered\n  - [ ] Nested\n- [ ]\n- [] no\n- plain',
      ).criteria,
    ).toEqual([
      { text: 'Star', checked: false },
      { text: 'Plus', checked: true },
      { text: 'Ordered', checked: false },
      { text: 'Nested', checked: false },
      { text: '', checked: false },
    ]);
  });

  it('ignores headings inside fenced code blocks', () => {
    const parsed = parseIssueBody(
      '## Description\n```md\n## Definition of Done\n- [ ] fake\n```\n## Definition of Done\n- [ ] Real',
    );
    expect(parsed.description).toBe('```md\n## Definition of Done\n- [ ] fake\n```');
    expect(parsed.criteria).toEqual([{ text: 'Real', checked: false }]);
  });

  it('does not take inline triple backticks for a code block', () => {
    const parsed = parseIssueBody(
      '## Description\n```npm ci``` fails on Windows.\n## Definition of Done\n- [ ] Fixed',
    );
    expect(parsed.description).toBe('```npm ci``` fails on Windows.');
    expect(parsed.criteria).toEqual([{ text: 'Fixed', checked: false }]);
  });

  it('closes a code block only with a fence of the same character, as long, alone on its line', () => {
    const parsed = parseIssueBody(
      [
        '## Description',
        '````',
        '```',
        '~~~~',
        '```` not closing',
        '## Not a heading',
        '````',
        '## Definition of Done',
        '- [ ] Real',
      ].join('\n'),
    );
    expect(parsed.description).toBe('````\n```\n~~~~\n```` not closing\n## Not a heading\n````');
    expect(parsed.criteria).toEqual([{ text: 'Real', checked: false }]);
  });

  it('ends a code block of a list item at the first line indented less than its fence', () => {
    const parsed = parseIssueBody(
      '## Description\n- Run\n  ```sh\n  pnpm test\n\nBack at column 0\n## Definition of Done\n- [ ] Real',
    );
    expect(parsed.criteria).toEqual([{ text: 'Real', checked: false }]);
  });

  it('keeps dedented lines in an indented code block outside a list', () => {
    const parsed = parseIssueBody(
      '## Description\nIntro\n  ```\nback at column 0\n## Not a heading\n  ```\n## Definition of Done\n- [ ] Real',
    );
    expect(parsed.description).toBe('Intro\n  ```\nback at column 0\n## Not a heading\n  ```');
    expect(parsed.criteria).toEqual([{ text: 'Real', checked: false }]);
  });

  it('ignores checkboxes inside a code block of the Definition of Done', () => {
    const parsed = parseIssueBody(
      '## Definition of Done\n- [ ] Real\n~~~md\n- [ ] example only\n~~~\n- [x] Also real',
    );
    expect(parsed.criteria).toEqual([
      { text: 'Real', checked: false },
      { text: 'Also real', checked: true },
    ]);
    expect(parsed.definitionOfDone).toContain('example only');
  });

  it('uses the first section when a heading appears twice', () => {
    const parsed = parseIssueBody(
      '## Definition of Done\n- [ ] First\n## Definition of Done\n- [ ] Second',
    );
    expect(parsed.criteria).toEqual([{ text: 'First', checked: false }]);
  });
});

describe('isBlank', () => {
  it.each([
    ['empty', ''],
    ['spaces', '   '],
    ['tabs and newlines', '\t\n\r\n\t'],
    ['no-break space', '\u00A0'],
    ['ideographic space', '\u3000'],
    ['line separator', '\u2028'],
    ['zero-width space', '\u200B'],
    ['zero-width non-joiner and joiner', '\u200C\u200D'],
    ['word joiner', '\u2060'],
    ['byte order mark', '\uFEFF'],
    ['a mix', ' \u200B\t\uFEFF\u00A0'],
  ])('is true for %s', (_name, text) => {
    expect(isBlank(text)).toBe(true);
  });

  it.each([['a'], [' x '], ['\u200Bx'], ['-'], ['é']])('is false for %j', (text) => {
    expect(isBlank(text)).toBe(false);
  });
});

describe('validateNewTaskBody', () => {
  it('accepts a Definition of Done with one criterion', () => {
    expect(validateNewTaskBody({ description: '', definitionOfDone: ['', 'Done'] })).toEqual([]);
  });

  it('accepts an already formatted criterion', () => {
    expect(validateNewTaskBody({ description: '', definitionOfDone: ['- [ ] Done'] })).toEqual([]);
  });

  it.each([[[]], [['']], [[' \u200B', '\t']], [['- [ ] \uFEFF', '- [x]']]])(
    'refuses %j',
    (definitionOfDone) => {
      const errors = validateNewTaskBody({ description: 'Text', definitionOfDone });
      expect(errors.map((error) => error.code)).toEqual(['dod-required']);
      expect(errors[0]?.message).toContain('Definition of Done');
    },
  );
});

describe('rewriteIssueBody', () => {
  const body = formatIssueBody({
    description: 'Old.',
    definitionOfDone: ['- [x] First', 'Second'],
  });

  it('gives the template output when the body has nothing else', () => {
    expect(rewriteIssueBody(body, { description: 'New.' })).toBe(
      formatIssueBody({ description: 'New.', definitionOfDone: ['- [x] First', 'Second'] }),
    );
    expect(rewriteIssueBody(body, { definitionOfDone: ['Only'] })).toBe(
      formatIssueBody({ description: 'Old.', definitionOfDone: ['Only'] }),
    );
  });

  it('writes a body without Description section back with its own headings', () => {
    const edited =
      '## Context\nOld context.\n\n## Definition of Done\n- [x] First\n## Proposal\nA.';
    expect(rewriteIssueBody(edited, { definitionOfDone: ['Only'] })).toBe(
      [
        '<!-- kanbai:task v1 -->',
        '## Context',
        'Old context.',
        '',
        '## Proposal',
        'A.',
        '',
        '## Definition of Done',
        '',
        '- [ ] Only',
        '',
      ].join('\n'),
    );
    const description = '## Context\nNew.\n\n## Definition of Done\nNot the real one.';
    const rewritten = rewriteIssueBody(edited, { description });
    expect(rewritten).toBe(
      [
        '<!-- kanbai:task v1 -->',
        '## Context',
        'New.',
        '',
        '### Definition of Done',
        'Not the real one.',
        '',
        '## Definition of Done',
        '',
        '- [x] First',
        '',
      ].join('\n'),
    );
    expect(parseIssueBody(rewritten).description).toBe(
      '## Context\nNew.\n\n### Definition of Done\nNot the real one.',
    );
    expect(rewriteIssueBody('## Context\nText.', { description: 'Other.' })).toBe(
      '<!-- kanbai:task v1 -->\n## Description\n\nOther.\n',
    );
  });

  it('keeps the whole description when an edit adds a Description heading to a headless body', () => {
    const edited = [
      'Introduction.',
      '',
      '## Context',
      'Some context.',
      '',
      '## Definition of Done',
      '- [x] First',
    ].join('\n');
    const description = `${parseIssueBody(edited).description}\n\n## Description\nAppendix.`;
    const rewritten = rewriteIssueBody(edited, { description });

    expect(rewritten).toBe(
      [
        '<!-- kanbai:task v1 -->',
        'Introduction.',
        '',
        '## Context',
        'Some context.',
        '',
        '### Description',
        'Appendix.',
        '',
        '## Definition of Done',
        '',
        '- [x] First',
        '',
      ].join('\n'),
    );
    const parsed = parseIssueBody(rewritten);
    expect(parsed.description).toBe(
      'Introduction.\n\n## Context\nSome context.\n\n### Description\nAppendix.',
    );
    expect(parsed.definitionOfDone).toBe('- [x] First');
    expect(parsed.criteria).toEqual([{ text: 'First', checked: true }]);
    expect(rewriteIssueBody(rewritten, {})).toBe(rewritten);
  });

  it('keeps extra sections, in order, after the Definition of Done', () => {
    const edited = [
      '<!-- kanbai:task v1 -->',
      'Context written on the forge.',
      '## Notes',
      'A note.',
      '## description',
      'Old.',
      '## Links',
      '',
      '## Definition of Done',
      '- [ ] First',
    ].join('\r\n');
    expect(rewriteIssueBody(edited, { description: 'New.' })).toBe(
      [
        '<!-- kanbai:task v1 -->',
        'Context written on the forge.',
        '',
        '## Description',
        '',
        'New.',
        '',
        '## Definition of Done',
        '',
        '- [ ] First',
        '',
        '## Notes',
        '',
        'A note.',
        '',
        '## Links',
        '',
      ].join('\n'),
    );
  });

  it('ignores headings inside code blocks and closes a block left open in a kept section', () => {
    const edited = `${body}\n## Notes\n\n\`\`\`md\n## Not a heading\n`;
    const rewritten = rewriteIssueBody(edited, { description: 'New.' });
    expect(rewritten.endsWith('## Notes\n\n```md\n## Not a heading\n```\n')).toBe(true);
    expect(parseIssueBody(rewritten).description).toBe('New.');
  });

  it('keeps the Definition of Done when the new description shows its heading in a code block', () => {
    const description = [
      'Example:',
      '',
      '```md',
      '## Definition of Done',
      '```',
      '',
      'End of the description.',
    ].join('\n');
    const rewritten = rewriteIssueBody(body, { description });
    expect(rewritten).toBe(
      formatIssueBody({ description, definitionOfDone: ['- [x] First', 'Second'] }),
    );
    const parsed = parseIssueBody(rewritten);
    expect(parsed.description).toBe(description);
    expect(parsed.criteria).toEqual([
      { text: 'First', checked: true },
      { text: 'Second', checked: false },
    ]);
  });

  it('demotes level 2 headings of a new description, so that it reads back whole', () => {
    const description = '## Context\n\nWhy.\n\n  ## Steps ##\nRun.\n\n```md\n## Kept in code\n```';
    const rewritten = rewriteIssueBody(body, { description });
    expect(parseIssueBody(rewritten).description).toBe(
      '### Context\n\nWhy.\n\n  ### Steps ##\nRun.\n\n```md\n## Kept in code\n```',
    );
    expect(formatIssueBody({ description, definitionOfDone: ['Done'] })).toContain('### Context');
  });

  it('turns a body without sections into the template, its text as the description', () => {
    expect(rewriteIssueBody('Written by hand.', { definitionOfDone: ['Done'] })).toBe(
      formatIssueBody({ description: 'Written by hand.', definitionOfDone: ['Done'] }),
    );
    expect(rewriteIssueBody('Written by hand.', { description: 'New.' })).toBe(
      '<!-- kanbai:task v1 -->\n## Description\n\nNew.\n',
    );
  });
});
