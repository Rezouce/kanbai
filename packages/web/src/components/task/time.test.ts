import { describe, expect, it } from 'vitest';
import { hoursText, parseHoursInput, spreadWorkedHours, trackedHours, workingMs } from './time.js';

const HOUR = 3_600_000;
/** Local time; 2026-11-02 is a Monday. */
const at = (day: number, hour: number) => new Date(2026, 10, day, hour).getTime();

describe('workingMs', () => {
  it('counts 09:00 to 17:00, Monday to Friday, in local time', () => {
    expect(workingMs(at(2, 6), at(2, 20))).toBe(8 * HOUR);
    // Friday 16:00 to Monday 10:00: the weekend and the nights do not count.
    expect(workingMs(at(6, 16), at(9, 10))).toBe(2 * HOUR);
    expect(workingMs(at(2, 12), at(2, 11))).toBe(0);
  });

  it('gives the working hours of tracked periods, a running one up to now', () => {
    const periods = [
      { from: new Date(at(2, 10)).toISOString(), to: new Date(at(3, 10)).toISOString() },
      { from: new Date(at(3, 15)).toISOString(), to: null },
    ];
    expect(trackedHours(periods, at(3, 16))).toBe(9);
  });
});

describe('hours typed and written', () => {
  it('reads decimal hours with a dot or a comma', () => {
    expect(parseHoursInput(' 7,5 ')).toBe(7.5);
    expect(parseHoursInput('')).toBeNull();
    expect(parseHoursInput('2h')).toBeNaN();
    expect(hoursText(6.499999)).toBe('6.5');
  });
});

describe('spreadWorkedHours', () => {
  const API = { host: 'github.com', path: 'acme/api' };
  it('gives each task its share of its assignee’s worked hours, summed per repository and type', () => {
    const groups = spreadWorkedHours(
      [
        { repo: API, type: 'X', assignee: 'Robert', trackedHours: 20 },
        { repo: API, type: 'X', assignee: 'benoit', trackedHours: 30 },
        { repo: API, type: 'Y', assignee: 'robert', trackedHours: 30 },
        { repo: API, type: 'Y', assignee: null, trackedHours: 5 },
      ],
      new Map([['robert', 30]]),
    );
    expect(groups.map((group) => [group.type, group.trackedHours, group.effectiveHours])).toEqual([
      ['X', 50, 12],
      ['Y', 35, 18],
    ]);
  });
});
