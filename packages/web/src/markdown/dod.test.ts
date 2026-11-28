import { describe, expect, it } from 'vitest';
import { dodForCreation, dodForEdit, formatDod, isChecklist, parseDod } from './dod.js';

describe('Definition of Done helpers', () => {
  const criteria = [
    { text: 'Tested', checked: true },
    { text: '  ', checked: false },
    { text: '- [x] looks like a checkbox', checked: false },
    { text: 'Two\nlines', checked: false },
  ];

  it('writes every criterion of a new task as an unchecked checkbox, blank ones left out', () => {
    expect(dodForCreation(criteria)).toEqual([
      '- [ ] Tested',
      '- [ ] - [x] looks like a checkbox',
      '- [ ] Two lines',
    ]);
  });

  it('keeps the checked state of an edit', () => {
    expect(dodForEdit(criteria)).toEqual([
      '- [x] Tested',
      '- [ ] - [x] looks like a checkbox',
      '- [ ] Two lines',
    ]);
  });

  it('reads back what it formats', () => {
    const items = [
      { text: 'A', checked: true },
      { text: 'B', checked: false },
    ];
    expect(parseDod(formatDod(items))).toEqual(items);
  });

  it('reads list items written on the forge', () => {
    expect(
      parseDod('1. [X] Numbered\r\n+ Plain item\n  * [ ] Nested\nNo marker\n\u200B\n-'),
    ).toEqual([
      { text: 'Numbered', checked: true },
      { text: 'Plain item', checked: false },
      { text: 'Nested', checked: false },
      { text: 'No marker', checked: false },
    ]);
  });

  it('tells a checkbox list in any list syntax from a section with other content', () => {
    expect(isChecklist('- [ ] a\n\n* [X] b\n+ [x] c\n1. [ ] d\n2) [ ] e')).toBe(true);
    expect(isChecklist('')).toBe(true);
    expect(isChecklist('Works in production.\n- [x] Tested')).toBe(false);
    expect(isChecklist('- [ ] a\n  - [ ] nested')).toBe(false);
    expect(isChecklist('- [ ] a\n- b')).toBe(false);
    expect(isChecklist('- [ ] ')).toBe(false);
  });
});
