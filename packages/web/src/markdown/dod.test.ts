import { describe, expect, it } from 'vitest';
import { dodEntries, formatDod, isChecklist, parseDod } from './dod.js';

describe('Definition of Done helpers', () => {
  const criteria = [
    { text: 'Tested', checked: true },
    { text: '  ', checked: false },
    { text: '- [x] looks like a checkbox', checked: false },
    { text: 'Two\nlines', checked: false },
  ];

  it('writes every criterion as a checkbox, its checked state kept and blank ones left out', () => {
    expect(dodEntries(criteria)).toEqual([
      '- [x] Tested',
      '- [ ] - [x] looks like a checkbox',
      '- [ ] Two lines',
    ]);
  });

  it('formats a plain list, and reads the same texts back', () => {
    const texts = ['A', 'B', '[x] starts with a checkbox'];
    const list = formatDod(texts.map((text) => ({ text, checked: true })));
    expect(list).toBe('- A\n- B\n- [ ] [x] starts with a checkbox');
    expect(parseDod(list).map((item) => item.text)).toEqual(texts);
  });

  it('writes a criterion with line breaks on one line, in the list as for the API', () => {
    const criteria = [{ text: 'Two\n  lines', checked: false }];
    expect(formatDod(criteria)).toBe('- Two lines');
    expect(dodEntries(criteria)).toEqual(['- [ ] Two lines']);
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
