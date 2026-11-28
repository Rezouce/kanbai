import { describe, expect, it, vi } from 'vitest';
import { emptyUserConfig, type UserConfig, type UserConfigStore } from '../config/user-config.js';
import { formatIssueBody, parseIssueBody } from '../domain/issue-body.js';
import { parseTaskEventComment } from '../domain/sprint-records.js';
import type { RepoRef, TaskRef } from '../domain/types.js';
import { createFakeForge, type FakeForge } from '../forge/fake-forge.js';
import type { FakeForgeSeed } from '../forge/fake-forge-seed.js';
import { createRepositoryService } from './repositories.js';
import { createTaskWriteService } from './tasks-write.js';

const RULES_YAML = `version: 1
types:
  bugfix: { approvals: 2, storyPoints: required }
  documentation: { approvals: 0, storyPoints: optional }
`;

const API: RepoRef = { forge: 'github', host: 'github.com', path: 'acme/api' };
const BROKEN: RepoRef = { forge: 'github', host: 'github.com', path: 'acme/broken' };
const BARE: RepoRef = { forge: 'github', host: 'github.com', path: 'acme/bare' };
const OTHER: RepoRef = { forge: 'github', host: 'github.com', path: 'acme/other' };

const START = '2026-11-02T12:00:00.000Z';
const HOUR = 3_600_000;
const BODY = formatIssueBody({ description: 'Limit login attempts.', definitionOfDone: ['Done'] });

const seed: FakeForgeSeed = {
  repos: [
    {
      path: 'acme/api',
      files: { '.kanbai.yaml': RULES_YAML },
      issues: [
        {
          number: 1,
          title: 'Add login rate limit',
          body: BODY,
          author: 'carol',
          labels: ['type:bugfix', 'priority:high', 'sp:3', 'sp:5'],
          createdAt: START,
        },
      ],
    },
    { path: 'acme/broken', files: { '.kanbai.yaml': 'version: 2\n' } },
    { path: 'acme/bare' },
    { path: 'acme/other', files: { '.kanbai.yaml': RULES_YAML } },
  ],
};

function memoryStore(initial: UserConfig): UserConfigStore {
  let current = initial;
  return {
    read: () => Promise.resolve(current),
    write: (config) => {
      current = config;
      return Promise.resolve();
    },
  };
}

function setup() {
  const forge: FakeForge = createFakeForge(seed, { now: START });
  forge.advance(HOUR);
  const config = memoryStore({ ...emptyUserConfig(), repos: [API, BROKEN, BARE] });
  const forgeProvider = () => forge;
  const repositories = createRepositoryService({
    config,
    forgeProvider,
    provisionLabels: () => Promise.resolve({ created: [], caseConflicts: [] }),
  });
  const invalidate = vi.fn();
  const service = createTaskWriteService({
    config,
    repositories,
    forgeProvider,
    invalidate,
    timeZone: 'UTC',
  });
  return { forge, service, invalidate };
}

const ISSUE_1: TaskRef = { repo: API, number: 1 };

const valid = {
  repo: API,
  title: 'Document the rate limit',
  type: 'documentation',
  definitionOfDone: ['The README explains the limit'],
};

describe('createTask', () => {
  it('creates the issue with the template body and exactly the expected labels', async () => {
    const { forge, service, invalidate } = setup();
    const result = await service.createTask({
      repo: API,
      title: '  Rate limit login  ',
      type: 'bugfix',
      priority: 'critical',
      description: 'Per IP, 5 per minute.',
      definitionOfDone: ['Requests above 5/min get a 429', 'The limit is documented'],
      storyPoints: 0.5,
    });

    expect(result.ok).toBe(true);
    if (!result.ok) return;
    const issue = await forge.getIssue('acme/api', result.task.ref.number);
    expect(issue.title).toBe('Rate limit login');
    expect(issue.body).toBe(
      formatIssueBody({
        description: 'Per IP, 5 per minute.',
        definitionOfDone: ['Requests above 5/min get a 429', 'The limit is documented'],
      }),
    );
    expect([...issue.labels].sort()).toEqual(['priority:critical', 'sp:0.5', 'type:bugfix']);
    expect(result.task.issue).toEqual(issue);
    expect(result.task.facts).toMatchObject({
      type: 'bugfix',
      priority: 'critical',
      estimate: 0.5,
    });
    expect(result.task.readiness).toMatchObject({ ready: false, approvals: { required: 2 } });
    expect(invalidate).toHaveBeenCalledWith(API);
  });

  it('defaults to normal priority, an empty description and no estimate', async () => {
    const { forge, service } = setup();
    const result = await service.createTask(valid);
    if (!result.ok) throw new Error(result.message);
    const issue = await forge.getIssue('acme/api', result.task.ref.number);
    expect(issue.body).toBe(
      formatIssueBody({ description: '', definitionOfDone: valid.definitionOfDone }),
    );
    // documentation needs no approval: syncReadiness adds `ready` right after the creation.
    expect([...issue.labels].sort()).toEqual(['priority:normal', 'ready', 'type:documentation']);
    expect(result.task.issue.labels).toContain('ready');
    expect(result.task.readiness.ready).toBe(true);
  });

  it.each([
    ['invalid-title', { title: ' ​ ' }],
    ['unknown-repo', { repo: OTHER }],
    ['invalid-rules', { repo: BROKEN }],
    ['invalid-rules', { repo: BARE }],
    ['unknown-type', { type: 'feature' }],
    ['dod-required', { definitionOfDone: ['', '- [ ]  '] }],
    ['invalid-story-points', { storyPoints: -1 }],
    ['invalid-story-points', { storyPoints: Number.NaN }],
    ['invalid-story-points', { storyPoints: 1e300 }],
  ])('refuses with %s and creates nothing', async (code, overrides) => {
    const { forge, service, invalidate } = setup();
    const result = await service.createTask({ ...valid, ...overrides });
    expect(result).toMatchObject({ ok: false, code });
    expect(await forge.listOpenIssues('acme/api')).toHaveLength(1);
    expect(invalidate).not.toHaveBeenCalled();
  });

  it('invalidates the cache after the ready label is written', async () => {
    const { forge, service, invalidate } = setup();
    const calls: string[] = [];
    const addLabels = forge.addLabels.bind(forge);
    vi.spyOn(forge, 'addLabels').mockImplementation((path, number, labels) => {
      calls.push(`add ${labels.join(',')}`);
      return addLabels(path, number, labels);
    });
    invalidate.mockImplementation(() => calls.push('invalidate'));

    await service.createTask(valid);

    expect(calls).toEqual(['add ready', 'invalidate']);
  });

  it('invalidates the cache when the readiness sync fails after the write', async () => {
    const { forge, service, invalidate } = setup();
    vi.spyOn(forge, 'listApprovalReactions').mockRejectedValue(new Error('rate limited'));

    await expect(service.createTask(valid)).rejects.toThrow('rate limited');

    expect(await forge.listOpenIssues('acme/api')).toHaveLength(2);
    expect(invalidate).toHaveBeenCalledWith(API);
  });

  it('accepts zero story points', async () => {
    const { service } = setup();
    const result = await service.createTask({ ...valid, storyPoints: 0 });
    expect(result.ok && result.task.issue.labels).toContain('sp:0');
  });
});

describe('updateContent', () => {
  it('rewrites the body with the template and keeps a section added on the forge', async () => {
    const { forge, service } = setup();
    await forge.editAsUser('acme/api', 1, 'carol', {
      body: `${BODY}\n## Notes\n\nSee the incident of 2026-10-30.\n\n\`\`\`sh\n\ncurl -i /login\n\`\`\`\n`,
    });

    const result = await service.updateContent(ISSUE_1, {
      title: 'Rate limit the login',
      description: 'Per IP.',
      definitionOfDone: ['- [x] Requests are limited', 'The limit is documented'],
    });

    expect(result.ok).toBe(true);
    const issue = await forge.getIssue('acme/api', 1);
    expect(issue.title).toBe('Rate limit the login');
    expect(issue.body).toBe(
      [
        '<!-- kanbai:task v1 -->',
        '## Description',
        '',
        'Per IP.',
        '',
        '## Definition of Done',
        '',
        '- [x] Requests are limited',
        '- [ ] The limit is documented',
        '',
        '## Notes',
        '',
        'See the incident of 2026-10-30.',
        '',
        '```sh',
        '',
        'curl -i /login',
        '```',
        '',
      ].join('\n'),
    );
  });

  it('keeps the parts it is not given', async () => {
    const { forge, service } = setup();
    const edited = BODY.replace('- [ ] Done', '- [x] Done\n\nChecked by Carol.');
    await forge.editAsUser('acme/api', 1, 'carol', { body: edited });

    await service.updateContent(ISSUE_1, { description: 'New description.' });

    const parsed = parseIssueBody((await forge.getIssue('acme/api', 1)).body);
    expect(parsed.description).toBe('New description.');
    expect(parsed.definitionOfDone).toBe('- [x] Done\n\nChecked by Carol.');
  });

  it('writes nothing when the content does not change, so approvals stay valid', async () => {
    const { forge, service } = setup();
    const before = await forge.getContentChangedAt('acme/api', 1);
    forge.advance(HOUR);
    const result = await service.updateContent(ISSUE_1, {
      title: 'Add login rate limit',
      description: 'Limit login attempts.',
    });
    expect(result.ok).toBe(true);
    expect(await forge.getContentChangedAt('acme/api', 1)).toBe(before);
  });

  it('writes nothing when only the form of the body differs from the template', async () => {
    const { forge, service } = setup();
    // The GitHub web editor saves CRLF line endings.
    await forge.editAsUser('acme/api', 1, 'carol', { body: BODY.replace(/\n/g, '\r\n') });
    const before = await forge.getContentChangedAt('acme/api', 1);
    forge.advance(HOUR);

    await service.updateContent(ISSUE_1, {
      description: 'Limit login attempts.',
      definitionOfDone: ['Done'],
    });

    expect(await forge.getContentChangedAt('acme/api', 1)).toBe(before);
  });

  it.each([
    ['invalid-title', ISSUE_1, { title: '   ' }],
    ['dod-required', ISSUE_1, { definitionOfDone: [' '] }],
    ['unknown-repo', { repo: OTHER, number: 1 }, { title: 'New' }],
    ['task-not-found', { repo: API, number: 99 }, { title: 'New' }],
  ])('refuses with %s', async (code, ref, update) => {
    const { forge, service } = setup();
    const result = await service.updateContent(ref, update);
    expect(result).toMatchObject({ ok: false, code });
    expect((await forge.getIssue('acme/api', 1)).title).toBe('Add login rate limit');
  });
});

describe('label setters', () => {
  it('setStoryPoints leaves exactly one sp:* label and makes earlier approvals stale', async () => {
    const { forge, service } = setup();
    await forge.react('acme/api', 1, 'alice');
    await forge.react('acme/api', 1, 'bob');
    forge.advance(HOUR);

    const result = await service.setStoryPoints(ISSUE_1, 8);

    expect(result.ok).toBe(true);
    if (!result.ok) return;
    const issue = await forge.getIssue('acme/api', 1);
    expect(issue.labels.filter((label) => label.startsWith('sp:'))).toEqual(['sp:8']);
    expect(result.task.facts.estimate).toBe(8);
    expect(result.task.readiness.approvals.valid).toEqual([]);
    expect(result.task.readiness.approvals.stale.map((reaction) => reaction.user)).toEqual([
      'alice',
      'bob',
    ]);
    const comments = await forge.listComments('acme/api', 1);
    expect(comments.map((comment) => parseTaskEventComment(comment.body)?.kind)).toEqual([
      'approvals-reset',
    ]);
  });

  it('setStoryPoints null removes the estimate; an invalid value is refused', async () => {
    const { forge, service } = setup();
    expect(await service.setStoryPoints(ISSUE_1, -2)).toMatchObject({
      ok: false,
      code: 'invalid-story-points',
    });
    await service.setStoryPoints(ISSUE_1, null);
    const issue = await forge.getIssue('acme/api', 1);
    expect(issue.labels.some((label) => label.startsWith('sp:'))).toBe(false);
  });

  it('setType replaces every type label and refuses an unknown type', async () => {
    const { forge, service } = setup();
    await forge.editAsUser('acme/api', 1, 'carol', { addLabels: ['type:migration'] });
    expect(await service.setType(ISSUE_1, 'migration')).toMatchObject({
      ok: false,
      code: 'unknown-type',
    });

    const result = await service.setType(ISSUE_1, 'documentation');

    expect(result.ok).toBe(true);
    const issue = await forge.getIssue('acme/api', 1);
    expect(issue.labels.filter((label) => label.startsWith('type:'))).toEqual([
      'type:documentation',
    ]);
    // documentation needs no approval: the task became Ready.
    expect(issue.labels).toContain('ready');
  });

  it('setPriority replaces every priority label', async () => {
    const { forge, service, invalidate } = setup();
    await forge.editAsUser('acme/api', 1, 'carol', { addLabels: ['priority:low'] });

    const result = await service.setPriority(ISSUE_1, 'critical');

    expect(result.ok && result.task.facts.priority).toBe('critical');
    const issue = await forge.getIssue('acme/api', 1);
    expect(issue.labels.filter((label) => label.startsWith('priority:'))).toEqual([
      'priority:critical',
    ]);
    expect(invalidate).toHaveBeenCalledWith(API);
  });

  it('setPriority refuses an unknown priority', async () => {
    const { service } = setup();
    // A value from the CLI or the API, not checked by the type system.
    const result = await service.setPriority(ISSUE_1, 'urgent' as never);
    expect(result).toMatchObject({ ok: false, code: 'invalid-priority' });
  });
});
