import { describe, expect, it, vi } from 'vitest';
import type { RepoRules } from '../config/repo-rules.js';
import { formatIssueBody } from '../domain/issue-body.js';
import {
  formatApprovalsResetComment,
  formatEstimateCarriedOverComment,
} from '../domain/sprint-records.js';
import { deriveTask } from '../domain/task.js';
import type { IssueSnapshot } from '../domain/types.js';
import { createFakeForge, type FakeForge } from '../forge/fake-forge.js';
import type { ForgeClient } from '../forge/forge-client.js';
import {
  computeApprovals,
  computeContentChangedAt,
  computeReady,
  localDate,
  readContentChangedAt,
  readReadiness,
  syncReadiness,
  type ReadyBlockerCode,
} from './readiness.js';

const RULES: RepoRules = {
  version: 1,
  types: {
    bugfix: { approvals: 2, storyPoints: 'required' },
    documentation: { approvals: 0, storyPoints: 'optional' },
  },
};
const KNOWN_TYPES = Object.keys(RULES.types);

const HOUR = 3_600_000;
const DAY = 24 * HOUR;
// Midday UTC: the same calendar date in every time zone from UTC-11 to UTC+11.
const START = '2026-11-02T12:00:00.000Z';
const REPO = 'acme/api';
const BODY = formatIssueBody({ description: '', definitionOfDone: ['Requests are limited'] });

function snapshot(overrides: Partial<IssueSnapshot> = {}): IssueSnapshot {
  return {
    number: 12,
    title: 'Add login rate limit',
    body: BODY,
    state: 'open',
    labels: ['type:bugfix', 'sp:3'],
    assignees: [],
    authorLogin: 'carol',
    createdAt: START,
    updatedAt: START,
    milestone: null,
    webUrl: 'https://github.com/acme/api/issues/12',
    uploadsUrl: null,
    approvalReactionCount: null,
    ...overrides,
  };
}

function readiness(overrides: Partial<IssueSnapshot>, validApprovals: number) {
  return computeReady({
    facts: deriveTask(snapshot(overrides), KNOWN_TYPES),
    rules: RULES,
    validApprovals,
  });
}

const codes = (result: { reasons: readonly { code: ReadyBlockerCode }[] }): ReadyBlockerCode[] =>
  result.reasons.map((reason) => reason.code);

describe('computeApprovals', () => {
  const contentChangedAt = '2026-11-03T12:00:00.000Z';

  it("counts the author's own 👍 like anyone's", () => {
    const own = { user: 'carol', createdAt: '2026-11-04T12:00:00.000Z' };
    expect(computeApprovals({ contentChangedAt, reactions: [own] })).toEqual({
      valid: [own],
      stale: [],
    });
  });

  it('counts only 👍 created strictly after the content change', () => {
    const before = { user: 'alice', createdAt: '2026-11-02T12:00:00.000Z' };
    const same = { user: 'bob', createdAt: contentChangedAt };
    const after = { user: 'dave', createdAt: '2026-11-03T12:00:00.001Z' };
    const result = computeApprovals({
      contentChangedAt,
      reactions: [after, before, same],
    });
    expect(result.valid).toEqual([after]);
    expect(result.stale).toEqual([before, same]);
  });
});

describe('computeContentChangedAt', () => {
  const textChangedAt = '2026-11-03T12:00:00.000Z';
  const event = (label: string, action: 'added' | 'removed', createdAt: string) => ({
    label,
    action,
    actor: 'bob',
    createdAt,
  });

  it('is the text change when no sp:* label moved after it', () => {
    const labelEvents = [
      event('sp:3', 'added', '2026-11-02T12:00:00.000Z'),
      event('blocked', 'added', '2026-11-05T12:00:00.000Z'),
      event('priority:high', 'removed', '2026-11-06T12:00:00.000Z'),
    ];
    expect(computeContentChangedAt({ textChangedAt, labelEvents })).toBe(textChangedAt);
    expect(computeContentChangedAt({ textChangedAt, labelEvents: [] })).toBe(textChangedAt);
  });

  it('is the last sp:* label added or removed after the text change', () => {
    const labelEvents = [
      event('sp:3', 'removed', '2026-11-04T12:00:00.000Z'),
      event('sp:5', 'added', '2026-11-05T12:00:00.000Z'),
      event('blocked', 'added', '2026-11-06T12:00:00.000Z'),
    ];
    expect(computeContentChangedAt({ textChangedAt, labelEvents })).toBe(
      '2026-11-05T12:00:00.000Z',
    );
  });

  it('leaves out the sp:* label events it is told to ignore', () => {
    const carried = event('sp:5', 'added', '2026-11-05T12:00:00.000Z');
    const labelEvents = [event('sp:3', 'removed', '2026-11-04T12:00:00.000Z'), carried];
    expect(computeContentChangedAt({ textChangedAt, labelEvents }, new Set([carried]))).toBe(
      '2026-11-04T12:00:00.000Z',
    );
  });
});

describe('computeReady', () => {
  it('is not ready without a Definition of Done section', () => {
    expect(codes(readiness({ body: 'No template.' }, 5))).toEqual(['missing-dod']);
  });

  it('is ready once the valid approvals reach what the type requires', () => {
    expect(readiness({}, 1)).toEqual({
      ready: false,
      reasons: [
        {
          code: 'missing-approvals',
          have: 1,
          need: 2,
          message: '1 of 2 required approvals.',
        },
      ],
    });
    expect(readiness({}, 2)).toEqual({ ready: true, reasons: [] });
    expect(readiness({}, 3).ready).toBe(true);
  });

  it('is ready without approvals when the type requires none', () => {
    expect(readiness({ labels: ['type:documentation'] }, 0)).toEqual({ ready: true, reasons: [] });
  });

  it('is never ready while blocked, whatever the approvals', () => {
    const result = readiness({ labels: ['type:documentation', 'blocked'] }, 5);
    expect(result.ready).toBe(false);
    expect(codes(result)).toEqual(['blocked']);
  });

  it('is never ready when closed, done or abandoned', () => {
    expect(codes(readiness({ state: 'closed' }, 2))).toEqual(['closed']);
    expect(codes(readiness({ state: 'closed', labels: ['type:bugfix', 'abandoned'] }, 2))).toEqual([
      'closed',
    ]);
  });

  it('is never ready with an unknown type, whatever the approvals', () => {
    const result = readiness({ labels: ['type:spike'] }, 5);
    expect(result).toEqual({
      ready: false,
      reasons: [
        {
          code: 'unknown-type',
          type: 'spike',
          message: 'The type "spike" is not defined in .kanbai.yaml.',
        },
      ],
    });
  });

  it('is never ready without exactly one type label', () => {
    expect(codes(readiness({ labels: [] }, 5))).toEqual(['missing-type']);
    expect(codes(readiness({ labels: ['type:bugfix', 'type:documentation'] }, 5))).toEqual([
      'multiple-types',
    ]);
  });

  it('lists every reason at once', () => {
    expect(codes(readiness({ state: 'closed', labels: ['blocked', 'type:bugfix'] }, 0))).toEqual([
      'closed',
      'blocked',
      'missing-approvals',
    ]);
  });

  it('follows the current rules', () => {
    const facts = deriveTask(snapshot(), KNOWN_TYPES);
    const relaxed: RepoRules = {
      ...RULES,
      types: { ...RULES.types, bugfix: { approvals: 1, storyPoints: 'required' } },
    };
    expect(computeReady({ facts, rules: RULES, validApprovals: 1 }).ready).toBe(false);
    expect(computeReady({ facts, rules: relaxed, validApprovals: 1 }).ready).toBe(true);
  });
});

describe('localDate', () => {
  it('writes the calendar date of the time zone', () => {
    expect(localDate('2026-11-28T23:30:00.000Z', 'UTC')).toBe('2026-11-28');
    expect(localDate('2026-11-28T23:30:00.000Z', 'Europe/Paris')).toBe('2026-11-29');
    expect(localDate('2026-11-28T03:30:00.000Z', 'America/New_York')).toBe('2026-11-27');
  });

  it('rejects an invalid timestamp', () => {
    expect(() => localDate('yesterday')).toThrow(RangeError);
  });
});

const WRITE_METHODS = [
  'createIssue',
  'updateIssue',
  'addLabels',
  'removeLabels',
  'createLabel',
  'createComment',
  'updateComment',
  'createMilestone',
  'updateMilestone',
] as const satisfies readonly (keyof ForgeClient)[];

function forgeWithIssue(labels: readonly string[] = ['type:bugfix', 'sp:3']): FakeForge {
  return createFakeForge(
    {
      currentUser: { login: 'me', name: 'Me', avatarUrl: 'https://avatars.example/me' },
      repos: [
        {
          path: REPO,
          issues: [
            { number: 12, title: 'Add login rate limit', author: 'carol', body: BODY, labels },
          ],
        },
      ],
    },
    { now: START },
  );
}

/** Spies on every write method of the forge. */
function spyWrites(forge: ForgeClient) {
  return WRITE_METHODS.map((method) => vi.spyOn(forge, method));
}

async function sync(forge: FakeForge, rules: RepoRules = RULES) {
  return syncReadiness(forge, REPO, await forge.getIssue(REPO, 12), rules, { timeZone: 'UTC' });
}

async function resetComments(forge: FakeForge): Promise<string[]> {
  return (await forge.listComments(REPO, 12))
    .map((comment) => comment.body)
    .filter((body) => body.includes('Approvals reset'));
}

describe('syncReadiness', () => {
  it('adds `ready` once approved, removes it after a body edit by someone else', async () => {
    const forge = forgeWithIssue();
    forge.advance(HOUR);
    await forge.react(REPO, 12, 'alice');
    expect(await sync(forge)).toMatchObject({
      ready: false,
      reasons: [{ code: 'missing-approvals', have: 1, need: 2 }],
    });

    await forge.react(REPO, 12, 'bob');
    const ready = await sync(forge);
    expect(ready).toEqual({
      ready: true,
      approvals: {
        valid: [
          { user: 'alice', createdAt: '2026-11-02T13:00:00.000Z' },
          { user: 'bob', createdAt: '2026-11-02T13:00:00.000Z' },
        ],
        stale: [],
        required: 2,
      },
      reasons: [],
    });
    expect((await forge.getIssue(REPO, 12)).labels).toContain('ready');

    forge.advance(DAY);
    await forge.editAsUser(REPO, 12, 'dave', { body: `${BODY}\n- [ ] Logged` });
    const reset = await sync(forge);
    expect(reset).toMatchObject({
      ready: false,
      approvals: { valid: [], stale: [{ user: 'alice' }, { user: 'bob' }], required: 2 },
      reasons: [{ code: 'missing-approvals', have: 0, need: 2 }],
    });
    expect((await forge.getIssue(REPO, 12)).labels).not.toContain('ready');
    expect(await resetComments(forge)).toEqual([formatApprovalsResetComment('2026-11-03')]);
  });

  it('posts the reset comment once, not again on a second sync', async () => {
    const forge = forgeWithIssue();
    forge.advance(HOUR);
    await forge.react(REPO, 12, 'alice');
    forge.advance(HOUR);
    await forge.editAsUser(REPO, 12, 'carol', { title: 'Rate limit the login' });

    await sync(forge);
    const writes = spyWrites(forge);
    await sync(forge);

    expect(await resetComments(forge)).toEqual([formatApprovalsResetComment('2026-11-02')]);
    for (const write of writes) expect(write).not.toHaveBeenCalled();
  });

  it('writes nothing when the forge is already in line', async () => {
    const forge = forgeWithIssue();
    forge.advance(HOUR);
    await forge.react(REPO, 12, 'alice');
    const writes = spyWrites(forge);

    expect((await sync(forge)).ready).toBe(false);
    for (const write of writes) expect(write).not.toHaveBeenCalled();

    await forge.react(REPO, 12, 'bob');
    expect((await sync(forge)).ready).toBe(true);
    for (const write of writes) write.mockClear();
    expect((await sync(forge)).ready).toBe(true);
    for (const write of writes) expect(write).not.toHaveBeenCalled();
  });

  it('treats `Ready` as the ready label on GitHub: no write on two reads, removed when not Ready', async () => {
    const forge = forgeWithIssue(['type:documentation', 'Ready']);
    const writes = spyWrites(forge);

    expect((await sync(forge)).ready).toBe(true);
    expect((await sync(forge)).ready).toBe(true);
    for (const write of writes) expect(write).not.toHaveBeenCalled();

    await forge.removeLabels(REPO, 12, ['type:documentation']);
    expect((await sync(forge)).ready).toBe(false);
    expect((await forge.getIssue(REPO, 12)).labels).not.toContain('Ready');
  });

  it('posts a second reset comment with the new date after a later content change', async () => {
    const forge = forgeWithIssue();
    forge.advance(HOUR);
    await forge.react(REPO, 12, 'alice');
    forge.advance(HOUR);
    await forge.editAsUser(REPO, 12, 'dave', { body: `${BODY}\n- [ ] Logged` });
    await sync(forge);

    forge.advance(HOUR);
    await forge.unreact(REPO, 12, 'alice');
    await forge.react(REPO, 12, 'alice');
    forge.advance(3 * DAY);
    // An `sp:*` label change is a content change too.
    await forge.editAsUser(REPO, 12, 'dave', { addLabels: ['sp:5'], removeLabels: ['sp:3'] });
    await sync(forge);
    await sync(forge);

    expect(await resetComments(forge)).toEqual([
      formatApprovalsResetComment('2026-11-02'),
      formatApprovalsResetComment('2026-11-05'),
    ]);
  });

  it('posts no reset comment on a closed issue, but removes its ready label', async () => {
    const forge = forgeWithIssue(['type:bugfix', 'sp:3', 'ready']);
    forge.advance(HOUR);
    await forge.react(REPO, 12, 'alice');
    forge.advance(HOUR);
    // Ticking a Definition of Done checkbox after the task is done is a content change.
    await forge.editAsUser(REPO, 12, 'dave', { state: 'closed', body: BODY.replace('[ ]', '[x]') });

    expect(await sync(forge)).toMatchObject({
      ready: false,
      approvals: { valid: [], stale: [{ user: 'alice' }] },
    });
    expect(await resetComments(forge)).toEqual([]);
    expect((await forge.getIssue(REPO, 12)).labels).not.toContain('ready');
  });

  it('readReadiness computes the same result without writing', async () => {
    const forge = forgeWithIssue();
    forge.advance(HOUR);
    await forge.react(REPO, 12, 'alice');
    forge.advance(HOUR);
    await forge.editAsUser(REPO, 12, 'dave', { title: 'Rate limit the login' });
    const writes = spyWrites(forge);

    const { contentChangedAt, ...result } = await readReadiness(
      forge,
      REPO,
      await forge.getIssue(REPO, 12),
      RULES,
    );
    for (const write of writes) expect(write).not.toHaveBeenCalled();
    expect(contentChangedAt).toBe(await forge.getTextChangedAt(REPO, 12));
    expect(result).toEqual(await sync(forge));
  });

  it('reads no 👍 and no content change for an issue listed without 👍', async () => {
    const forge = forgeWithIssue(['type:documentation', 'ready']);
    const reactions = vi.spyOn(forge, 'listApprovalReactions');
    const textChanges = vi.spyOn(forge, 'getTextChangedAt');
    const labelEvents = vi.spyOn(forge, 'listLabelEvents');
    const issue = await forge.getIssue(REPO, 12);
    expect(issue.approvalReactionCount).toBe(0);

    expect(await readReadiness(forge, REPO, issue, RULES)).toEqual({
      ready: true,
      approvals: { valid: [], stale: [], required: 0 },
      reasons: [],
      contentChangedAt: null,
    });
    expect(await sync(forge)).toMatchObject({ ready: true });
    expect(reactions).not.toHaveBeenCalled();
    expect(textChanges).not.toHaveBeenCalled();
    expect(labelEvents).not.toHaveBeenCalled();
  });

  it('reads the 👍 when the forge did not list their count', async () => {
    const forge = forgeWithIssue();
    forge.advance(HOUR);
    await forge.react(REPO, 12, 'alice');
    await forge.react(REPO, 12, 'bob');
    const issue = { ...(await forge.getIssue(REPO, 12)), approvalReactionCount: null };

    expect(await readReadiness(forge, REPO, issue, RULES)).toMatchObject({
      ready: true,
      approvals: { valid: [{ user: 'alice' }, { user: 'bob' }], stale: [] },
    });
  });

  it('reads the 👍 and the content change at the same time', async () => {
    const forge = forgeWithIssue();
    forge.advance(HOUR);
    await forge.react(REPO, 12, 'alice');
    const issue = await forge.getIssue(REPO, 12);
    const started: string[] = [];
    let release = (): void => undefined;
    const gate = new Promise<void>((resolve) => (release = resolve));
    const listApprovalReactions = forge.listApprovalReactions.bind(forge);
    const getTextChangedAt = forge.getTextChangedAt.bind(forge);
    const listLabelEvents = forge.listLabelEvents.bind(forge);
    vi.spyOn(forge, 'listApprovalReactions').mockImplementation(async (...args) => {
      started.push('reactions');
      await gate;
      return listApprovalReactions(...args);
    });
    vi.spyOn(forge, 'getTextChangedAt').mockImplementation(async (...args) => {
      started.push('text change');
      await gate;
      return getTextChangedAt(...args);
    });
    vi.spyOn(forge, 'listLabelEvents').mockImplementation(async (...args) => {
      started.push('label events');
      await gate;
      return listLabelEvents(...args);
    });

    const read = readReadiness(forge, REPO, issue, RULES);
    await vi.waitFor(() => expect(started).toHaveLength(3));
    release();
    expect(await read).toMatchObject({ approvals: { valid: [{ user: 'alice' }] } });
  });

  it('dates the reset comment with the local date of the content change', async () => {
    const forge = forgeWithIssue();
    forge.advance(HOUR);
    await forge.react(REPO, 12, 'alice');
    // 2026-11-02T23:30Z is already 2026-11-03 in Paris.
    forge.advance(10.5 * HOUR);
    await forge.editAsUser(REPO, 12, 'dave', { title: 'Rate limit the login' });
    await syncReadiness(forge, REPO, await forge.getIssue(REPO, 12), RULES, {
      timeZone: 'Europe/Paris',
    });
    expect(await resetComments(forge)).toEqual([formatApprovalsResetComment('2026-11-03')]);
  });

  it('posts one reset comment when teammates in different time zones sync', async () => {
    const forge = forgeWithIssue();
    forge.advance(HOUR);
    await forge.react(REPO, 12, 'alice');
    // 2026-11-02T23:30Z: 2026-11-03 in Paris, still 2026-11-02 in New York.
    forge.advance(10.5 * HOUR);
    await forge.editAsUser(REPO, 12, 'dave', { title: 'Rate limit the login' });
    for (const timeZone of ['Europe/Paris', 'America/New_York']) {
      forge.advance(HOUR);
      await syncReadiness(forge, REPO, await forge.getIssue(REPO, 12), RULES, { timeZone });
    }
    expect(await resetComments(forge)).toEqual([formatApprovalsResetComment('2026-11-03')]);
  });

  it('applies a rule change on the next sync', async () => {
    const forge = forgeWithIssue();
    forge.advance(HOUR);
    await forge.react(REPO, 12, 'alice');
    expect((await sync(forge)).ready).toBe(false);

    const relaxed: RepoRules = {
      ...RULES,
      types: { ...RULES.types, bugfix: { approvals: 1, storyPoints: 'required' } },
    };
    expect(await sync(forge, relaxed)).toMatchObject({
      ready: true,
      approvals: { required: 1 },
    });
    expect((await forge.getIssue(REPO, 12)).labels).toContain('ready');
  });

  it('removes `ready` from a task that becomes blocked, and reports no requirement for an unknown type', async () => {
    const forge = forgeWithIssue(['type:documentation', 'ready']);
    expect((await sync(forge)).ready).toBe(true);

    await forge.editAsUser(REPO, 12, 'dave', { addLabels: ['blocked'] });
    expect(await sync(forge)).toMatchObject({ ready: false, reasons: [{ code: 'blocked' }] });
    expect((await forge.getIssue(REPO, 12)).labels).not.toContain('ready');

    await forge.editAsUser(REPO, 12, 'dave', {
      removeLabels: ['blocked', 'type:documentation'],
      addLabels: ['type:spike'],
    });
    expect(await sync(forge)).toMatchObject({
      ready: false,
      approvals: { required: null },
      reasons: [{ code: 'unknown-type', type: 'spike' }],
    });
  });
});

describe('readContentChangedAt', () => {
  // What a sprint closing does (`carryRemaining`): record the change before, swap the label.
  async function carryOver(forge: FakeForge, estimate: number) {
    const issue = await forge.getIssue(REPO, 12);
    const before = await readContentChangedAt(forge, REPO, issue);
    const current = issue.labels.filter((label) => label.startsWith('sp:'));
    forge.advance(HOUR);
    await forge.createComment(
      REPO,
      12,
      formatEstimateCarriedOverComment({
        sprint: 4,
        estimate,
        previous: 3,
        contentChangedBefore: before,
      }),
    );
    forge.advance(1000);
    await forge.removeLabels(REPO, 12, current);
    await forge.addLabels(REPO, 12, [`sp:${String(estimate)}`]);
  }

  it('keeps the approvals when a sprint closing carried the estimate over', async () => {
    const forge = forgeWithIssue();
    forge.advance(HOUR);
    await forge.react(REPO, 12, 'alice');
    await carryOver(forge, 2);

    const read = await readReadiness(forge, REPO, await forge.getIssue(REPO, 12), RULES);
    expect(read.approvals.valid.map((reaction) => reaction.user)).toEqual(['alice']);
    expect(read.approvals.stale).toEqual([]);
  });

  it('keeps them through two carry-overs in a row', async () => {
    const forge = forgeWithIssue();
    forge.advance(HOUR);
    await forge.react(REPO, 12, 'alice');
    await carryOver(forge, 2);
    forge.advance(HOUR);
    await carryOver(forge, 1);

    const read = await readReadiness(forge, REPO, await forge.getIssue(REPO, 12), RULES);
    expect(read.approvals.valid.map((reaction) => reaction.user)).toEqual(['alice']);
  });

  it('resets them again on a content change made after the carry-over', async () => {
    const forge = forgeWithIssue();
    forge.advance(HOUR);
    await forge.react(REPO, 12, 'alice');
    await carryOver(forge, 2);
    forge.advance(HOUR);
    await forge.editAsUser(REPO, 12, 'dave', { title: 'Renamed' });

    const read = await readReadiness(forge, REPO, await forge.getIssue(REPO, 12), RULES);
    expect(read.approvals.stale.map((reaction) => reaction.user)).toEqual(['alice']);
  });

  // Anyone who can comment can post the comment of a carry-over, with any date.
  async function forgedCarryOver(forge: FakeForge, contentChangedBefore: string) {
    await forge.commentAsUser(
      REPO,
      12,
      'mallory',
      formatEstimateCarriedOverComment({
        sprint: 4,
        estimate: 2,
        previous: 3,
        contentChangedBefore,
      }),
    );
    forge.advance(1000);
    await forge.editAsUser(REPO, 12, 'mallory', { removeLabels: ['sp:3'], addLabels: ['sp:2'] });
  }

  it('resets the approvals given before a body edit, despite a back-dated carry-over', async () => {
    const forge = forgeWithIssue(['type:bugfix', 'sp:3', 'ready']);
    forge.advance(HOUR);
    await forge.react(REPO, 12, 'alice');
    await forge.react(REPO, 12, 'bob');
    forge.advance(DAY);
    await forge.editAsUser(REPO, 12, 'dave', { body: BODY.replace('limited', 'throttled') });
    const edited = forge.now();
    forge.advance(HOUR);
    await forgedCarryOver(forge, '2000-01-01T00:00:00Z');

    const issue = await forge.getIssue(REPO, 12);
    expect(await readContentChangedAt(forge, REPO, issue)).toBe(edited);
    expect(await sync(forge)).toMatchObject({
      ready: false,
      approvals: { valid: [], stale: [{ user: 'alice' }, { user: 'bob' }] },
      reasons: [{ code: 'missing-approvals', have: 0, need: 2 }],
    });
    expect(await resetComments(forge)).toEqual([
      formatApprovalsResetComment(localDate(edited, 'UTC')),
    ]);
    expect((await forge.getIssue(REPO, 12)).labels).not.toContain('ready');
  });

  it('resets the approvals given before an estimate change made by hand before a carry-over', async () => {
    const forge = forgeWithIssue();
    forge.advance(HOUR);
    await forge.react(REPO, 12, 'alice');
    forge.advance(HOUR);
    await forge.editAsUser(REPO, 12, 'dave', { removeLabels: ['sp:3'], addLabels: ['sp:5'] });
    const reestimated = forge.now();
    forge.advance(HOUR);
    await forge.react(REPO, 12, 'bob');
    await carryOver(forge, 2);

    const issue = await forge.getIssue(REPO, 12);
    expect(await readContentChangedAt(forge, REPO, issue)).toBe(reestimated);
    const read = await readReadiness(forge, REPO, issue, RULES);
    expect(read.approvals.valid.map((reaction) => reaction.user)).toEqual(['bob']);
    expect(read.approvals.stale.map((reaction) => reaction.user)).toEqual(['alice']);
  });

  it('resets them on a body edit made between the carry-over comment and its label', async () => {
    const forge = forgeWithIssue();
    forge.advance(HOUR);
    await forge.react(REPO, 12, 'alice');
    forge.advance(HOUR);
    await forge.commentAsUser(
      REPO,
      12,
      'mallory',
      formatEstimateCarriedOverComment({
        sprint: 4,
        estimate: 2,
        previous: 3,
        contentChangedBefore: START,
      }),
    );
    forge.advance(1000);
    await forge.editAsUser(REPO, 12, 'mallory', { body: BODY.replace('limited', 'throttled') });
    forge.advance(1000);
    await forge.editAsUser(REPO, 12, 'mallory', { removeLabels: ['sp:3'], addLabels: ['sp:2'] });

    const read = await readReadiness(forge, REPO, await forge.getIssue(REPO, 12), RULES);
    expect(read.approvals.stale.map((reaction) => reaction.user)).toEqual(['alice']);
  });

  it('counts an estimate removed after a carry-over comment whose label never came', async () => {
    const forge = forgeWithIssue();
    forge.advance(HOUR);
    await forge.react(REPO, 12, 'alice');
    forge.advance(HOUR);
    await forge.commentAsUser(
      REPO,
      12,
      'mallory',
      formatEstimateCarriedOverComment({
        sprint: 4,
        estimate: 2,
        previous: 3,
        contentChangedBefore: START,
      }),
    );
    forge.advance(1000);
    await forge.editAsUser(REPO, 12, 'mallory', { removeLabels: ['sp:3'] });

    const read = await readReadiness(forge, REPO, await forge.getIssue(REPO, 12), RULES);
    expect(read.approvals.stale.map((reaction) => reaction.user)).toEqual(['alice']);
  });
});
