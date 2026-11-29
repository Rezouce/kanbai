import { describe, expect, it } from 'vitest';
import { rowState } from './backlog.js';

const ATTENTION = [{ code: 'missing-dod' as const, message: 'No Definition of Done.' }];
const base = {
  blocked: false,
  anomalies: [],
  status: 'todo' as const,
  ready: false,
  readyReasons: [],
};

describe('rowState', () => {
  it.each([
    [{ ...base, blocked: true, anomalies: ATTENTION, status: 'in-progress' as const }, 'blocked'],
    [{ ...base, anomalies: ATTENTION, status: 'in-progress' as const, ready: true }, 'attention'],
    [{ ...base, status: 'in-progress' as const, ready: true }, 'in-progress'],
    [{ ...base, ready: true }, 'ready'],
    [{ ...base, status: 'done' as const }, 'none'],
    // To do and not Ready: it needs attention too.
    [base, 'attention'],
  ])('shows the most urgent state: %o is %s', (item, state) => {
    expect(rowState(item).state).toBe(state);
  });

  it('names every state that applies, the anomalies included', () => {
    expect(
      rowState({ ...base, blocked: true, anomalies: ATTENTION, status: 'in-progress' }).label,
    ).toBe('Blocked · Needs attention: No Definition of Done. · In progress');
    expect(rowState(base).label).toBe('To do');
  });
});
