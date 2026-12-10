import { describe, expect, it } from 'vitest';
import {
  formatAddedComment,
  formatClosingComment,
  formatRemovedComment,
  formatStartComment,
} from '../domain/sprint-records.js';
import { sprintRecordsByName, sprintRecordsOf, startValuesOf } from './sprint-history.js';

const start = (sprint: number, estimatedSp: number | null, team: string | null = null) =>
  formatStartComment({ sprint, team, statusAtStart: 'todo', estimatedSp, plannedSp: 3 });
const added = (sprint: number, estimatedSp: number | null, team: string | null = null) =>
  formatAddedComment({ sprint, team, statusAtEntry: 'in-progress', estimatedSp });
const closing = (sprint: number, doneSp: number, team: string | null = null) =>
  formatClosingComment({
    sprint,
    team,
    statusAtStart: 'todo',
    statusAtEnd: 'done',
    estimatedSpAtStart: 5,
    plannedSp: 3,
    doneSp,
    remainingSp: 0,
    revisedTotal: doneSp,
    comment: 'Shipped.',
  });
const removed = (sprint: number, team: string | null = null) =>
  formatRemovedComment({ sprint, team, statusAtRemoval: 'todo' });
// An intact header whose content cannot be read.
const unreadable = (body: string) => `${body}\n\nEdited by hand.`;
const unreadableClosing = (body: string) => body.replace('Comment:', 'Note:');

let minute = 0;
const comments = (...bodies: string[]) =>
  bodies.map((body) => ({
    body,
    createdAt: new Date(Date.UTC(2026, 0, 1, 0, ++minute)).toISOString(),
  }));

describe('sprintRecordsOf', () => {
  it('reads a planned task: a start comment alone', () => {
    const records = sprintRecordsOf(comments(start(12, 5), 'A human comment'), 12, null);
    expect(records).toMatchObject({
      sprint: 12,
      team: null,
      start: { kind: 'start', estimatedSp: 5 },
      added: null,
      closing: null,
      closingAt: null,
      corrupted: [],
      startCorrupted: false,
      closingCorrupted: false,
      planned: true,
    });
  });

  it('reads no record when no comment is about the sprint', () => {
    const records = sprintRecordsOf(
      comments(start(11, 5), start(12, 5, 'web'), 'Sprint 12 went well'),
      12,
      null,
    );
    expect(records).toMatchObject({ start: null, added: null, closing: null, planned: false });
  });

  it('keeps the last comment of each kind', () => {
    const list = comments(start(12, 5), start(12, 8), closing(12, 2), closing(12, 3));
    const records = sprintRecordsOf(list, 12, null);
    expect(records.start?.estimatedSp).toBe(8);
    expect(records.closing?.doneSp).toBe(3);
    expect(records.closingAt).toBe(list[3]?.createdAt);
  });

  it('makes a task with an added comment Not planned, even with a start comment', () => {
    const records = sprintRecordsOf(comments(start(12, 5), added(12, 2)), 12, null);
    expect(records.planned).toBe(false);
  });

  it('reads a task removed from the sprint as removed, keeping its Planned state', () => {
    const records = sprintRecordsOf(comments(start(12, 5), removed(12)), 12, null);
    expect(records).toMatchObject({ removed: { kind: 'removed', statusAtRemoval: 'todo' } });
    expect(records.planned).toBe(true);
    expect(sprintRecordsOf(comments(added(12, 5), removed(12)), 12, null).planned).toBe(false);
  });

  it('forgets a removal followed by a start or added comment of the same sprint', () => {
    expect(
      sprintRecordsOf(comments(start(12, 5), removed(12), added(12, 5)), 12, null),
    ).toMatchObject({ removed: null, planned: false });
    expect(sprintRecordsOf(comments(removed(12), start(12, 5)), 12, null)).toMatchObject({
      removed: null,
      planned: true,
    });
    expect(sprintRecordsOf(comments(start(12, 5), removed(11)), 12, null).removed).toBeNull();
  });

  it('forgets a removal followed by a closing comment: the task was put back before the closing', () => {
    expect(
      sprintRecordsOf(comments(start(12, 5), removed(12), closing(12, 5)), 12, null),
    ).toMatchObject({ removed: null, planned: true });
  });

  it('makes a task with an unreadable start or added comment Not planned', () => {
    for (const body of [unreadable(start(12, 5)), unreadable(added(12, 2))]) {
      const records = sprintRecordsOf(comments(start(12, 5), body), 12, null);
      expect(records).toMatchObject({ startCorrupted: true, closingCorrupted: false });
      expect(records.planned).toBe(false);
      expect(records.corrupted).toHaveLength(1);
    }
  });

  it('keeps a task Planned when only its closing comment cannot be read', () => {
    const records = sprintRecordsOf(
      comments(start(12, 5), unreadableClosing(closing(12, 5))),
      12,
      null,
    );
    expect(records).toMatchObject({
      planned: true,
      startCorrupted: false,
      closingCorrupted: true,
      closing: null,
    });
  });

  it('lets a readable closing comment replace an unreadable one, in any order', () => {
    for (const bodies of [
      [unreadableClosing(closing(12, 5)), closing(12, 4)],
      [closing(12, 4), unreadableClosing(closing(12, 5))],
    ]) {
      const records = sprintRecordsOf(comments(start(12, 5), ...bodies), 12, null);
      expect(records.closingCorrupted).toBe(false);
      expect(records.closing?.doneSp).toBe(4);
    }
  });

  it('reads the sprint of a team apart from the same number without team', () => {
    const list = comments(start(12, 5), added(12, 2, 'web'));
    expect(sprintRecordsOf(list, 12, null).planned).toBe(true);
    expect(sprintRecordsOf(list, 12, 'web')).toMatchObject({ planned: false, team: 'web' });
  });
});

describe('sprintRecordsByName', () => {
  it('reads every sprint the comments mention, sorted, plus the extra ones', () => {
    const byName = sprintRecordsByName(
      comments(start(13, 5, 'web'), start(12, 5), closing(12, 5), added(13, 2)),
      [{ sprint: 14, team: null }],
    );
    expect([...byName.keys()]).toEqual(['Sprint 12', 'Sprint 13', 'Sprint 13 · web', 'Sprint 14']);
    expect(byName.get('Sprint 12')).toMatchObject({ planned: true, closing: { doneSp: 5 } });
    expect(byName.get('Sprint 13')?.planned).toBe(false);
    expect(byName.get('Sprint 13 · web')?.planned).toBe(true);
    expect(byName.get('Sprint 14')).toMatchObject({ start: null, planned: false });
  });

  it('applies the same rules as sprintRecordsOf', () => {
    const list = comments(
      start(12, 5),
      unreadable(added(12, 1)),
      start(13, 3),
      unreadableClosing(closing(13, 3)),
    );
    const byName = sprintRecordsByName(list);
    expect(byName.get('Sprint 12')).toEqual(sprintRecordsOf(list, 12, null));
    expect(byName.get('Sprint 13')).toEqual(sprintRecordsOf(list, 13, null));
  });
});

describe('startValuesOf', () => {
  it('takes the start comment values of a planned task', () => {
    const records = sprintRecordsOf(comments(start(12, 5)), 12, null);
    expect(startValuesOf(records, 8)).toEqual({
      planned: true,
      statusAtStart: 'todo',
      estimateAtStart: 5,
      plannedSp: 3,
    });
  });

  it('takes the added comment estimate of a task added during the sprint', () => {
    const records = sprintRecordsOf(comments(start(12, 5), added(12, 2)), 12, null);
    expect(startValuesOf(records, 8)).toEqual({
      planned: false,
      statusAtStart: 'not-planned',
      estimateAtStart: 2,
      plannedSp: null,
    });
  });

  it('takes the start comment estimate when a start comment cannot be read', () => {
    const records = sprintRecordsOf(comments(start(12, 5), unreadable(start(12, 6))), 12, null);
    expect(startValuesOf(records, 8)).toMatchObject({ planned: false, estimateAtStart: 5 });
  });

  it('keeps a recorded missing estimate, and takes the current one without any comment', () => {
    expect(startValuesOf(sprintRecordsOf(comments(added(12, null)), 12, null), 8)).toMatchObject({
      estimateAtStart: null,
    });
    expect(startValuesOf(sprintRecordsOf([], 12, null), 8)).toMatchObject({
      planned: false,
      estimateAtStart: 8,
    });
  });
});
