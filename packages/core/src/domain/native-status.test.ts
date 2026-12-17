import { describe, expect, it } from 'vitest';
import { pickNativeStatus, usesNativeStatus } from './native-status.js';
import type { NativeStatus } from './types.js';

const status = (name: string, category: NativeStatus['category']): NativeStatus => ({
  id: `id:${name}`,
  name,
  category,
});

const DEFAULTS = [
  status('To do', 'to-do'),
  status('In progress', 'in-progress'),
  status('Done', 'done'),
  status("Won't do", 'canceled'),
  status('Duplicate', 'canceled'),
];

describe('usesNativeStatus', () => {
  it('needs a status in the In progress category', () => {
    expect(usesNativeStatus(DEFAULTS)).toBe(true);
    expect(usesNativeStatus([status('Open', 'to-do'), status('Closed', 'done')])).toBe(false);
    expect(usesNativeStatus([])).toBe(false);
    expect(usesNativeStatus(null)).toBe(false);
  });
});

describe('pickNativeStatus', () => {
  it('prefers the default name of the category, case ignored', () => {
    const statuses = [status('Waiting', 'canceled'), status("WON'T DO", 'canceled')];
    expect(pickNativeStatus(statuses, ['canceled'])?.name).toBe("WON'T DO");
    expect(pickNativeStatus(DEFAULTS, ['in-progress'])?.name).toBe('In progress');
  });

  it('takes the first status of the category in the forge order without that name', () => {
    const custom = [status('Design', 'in-progress'), status('In dev', 'in-progress')];
    expect(pickNativeStatus(custom, ['in-progress'])?.name).toBe('Design');
  });

  it('goes to the next category when the first has none, and gives null when none has', () => {
    const triageOnly = [status('New', 'triage'), status('In dev', 'in-progress')];
    expect(pickNativeStatus(triageOnly, ['to-do', 'triage'])?.name).toBe('New');
    expect(pickNativeStatus(triageOnly, ['done'])).toBeNull();
  });

  it('never picks a status of an unknown category', () => {
    expect(pickNativeStatus([status('Odd', null)], ['to-do'])).toBeNull();
  });
});
