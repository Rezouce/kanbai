import { describe, expect, it } from 'vitest';
import { parseStoryPoints } from './components/backlog/backlog.js';
import { parsePlanned } from './components/sprint/sprint.js';
import { parseSp } from './components/sprints/closing.js';

const NOT_DECIMAL = [
  '0x10',
  '1e2',
  '0b11',
  '0o7',
  'Infinity',
  '-Infinity',
  '3.',
  '.5',
  'abc',
  '1'.repeat(400),
];

describe('story points typed by the user', () => {
  it('reads plain decimal numbers, `.` or `,` as separator', () => {
    for (const parse of [parseStoryPoints, parsePlanned, parseSp]) {
      expect(parse(' 3 ')).toBe(3);
      expect(parse('0.5')).toBe(0.5);
      expect(parse('0,5')).toBe(0.5);
    }
    // Negative values reach the server, which explains the refusal (not the backlog fields).
    expect(parsePlanned('-1')).toBe(-1);
    expect(parseSp('-1')).toBe(-1);
    expect(parseStoryPoints('-1')).toBeNull();
  });

  it('refuses hexadecimal, binary, exponent and infinite values, and digits too many to be finite', () => {
    for (const text of NOT_DECIMAL) {
      expect(parseStoryPoints(text), text).toBeNull();
      expect(parsePlanned(text), text).toBeUndefined();
      expect(parseSp(text), text).toBeUndefined();
    }
  });

  it('keeps empty text apart', () => {
    expect(parseStoryPoints('  ')).toBeUndefined();
    expect(parsePlanned('  ')).toBeNull();
    expect(parseSp('  ')).toBeNull();
  });
});
