import { describe, expect, it } from 'vitest';
import {
  approvalsLabel,
  hideApprovedFromQuery,
  hideApprovedToQuery,
  requestNumber,
  timeAgo,
} from './reviews.js';

describe('reviews helpers', () => {
  it('reads and writes the hide toggle in the URL query', () => {
    expect(hideApprovedFromQuery({})).toBe(false);
    expect(hideApprovedFromQuery({ hideApproved: 'true' })).toBe(true);
    expect(hideApprovedFromQuery({ hideApproved: ['true', 'false'] })).toBe(false);
    expect(hideApprovedToQuery(true)).toEqual({ hideApproved: 'true' });
    expect(hideApprovedToQuery(false)).toEqual({});
  });

  it('numbers merge requests with ! and pull requests with #', () => {
    expect(
      requestNumber({ repo: { forge: 'gitlab', host: 'gitlab.com', path: 'g/w' }, number: 3 }),
    ).toBe('!3');
    expect(
      requestNumber({ repo: { forge: 'github', host: 'github.com', path: 'a/b' }, number: 3 }),
    ).toBe('#3');
  });

  it('says how many approvals a request has, and when the forge says it has enough', () => {
    expect(approvalsLabel({ approvedBy: [], approved: false })).toEqual({
      text: '0 approvals',
      title: 'No approval yet.',
    });
    expect(approvalsLabel({ approvedBy: ['alice'], approved: false }).text).toBe('1 approval');
    expect(approvalsLabel({ approvedBy: ['alice', 'bob'], approved: true })).toEqual({
      text: 'Enough approvals',
      title: 'Approved by alice, bob. The forge says it can be merged.',
    });
  });

  it('tells how long ago a request was opened', () => {
    const now = Date.parse('2026-11-10T12:00:00Z');
    expect(timeAgo('2026-11-10T11:59:30Z', now)).toBe('just now');
    expect(timeAgo('2026-11-10T09:00:00Z', now)).toBe('3 hours ago');
    expect(timeAgo('2026-11-09T09:00:00Z', now)).toBe('yesterday');
    expect(timeAgo('2026-11-01T09:00:00Z', now)).toBe('last week');
  });
});
