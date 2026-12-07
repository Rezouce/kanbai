import { mkdtemp, writeFile } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { describe, expect, it } from 'vitest';
import { parseRepoRules } from '../config/repo-rules.js';
import { deriveTask, type AnomalyCode } from '../domain/task.js';
import { STATUSES, type IssueSnapshot } from '../domain/types.js';
import { createFakeForge, type FakeForge } from './fake-forge.js';
import { loadFakeForgeSeed } from './fake-forge-seed.js';
import { computeContentChangedAt, readContentChangeFacts } from '../services/readiness.js';

const BASIC_SEED = fileURLToPath(new URL('../../test/fixtures/basic-seed.json', import.meta.url));
const REPOS = ['acme/api', 'acme/web'];

/** Every issue of a repository, open and closed: open ones plus those of every milestone. */
async function allIssues(forge: FakeForge, path: string): Promise<IssueSnapshot[]> {
  const byNumber = new Map<number, IssueSnapshot>();
  const lists = [
    await forge.listOpenIssues(path),
    ...(await Promise.all(
      (await forge.listMilestones(path)).map((m) => forge.listIssuesByMilestone(path, m.title)),
    )),
  ];
  for (const issue of lists.flat()) byNumber.set(issue.number, issue);
  // Closed issues outside any milestone: the fixture has one, acme/api#2.
  if (path === 'acme/api') byNumber.set(2, await forge.getIssue(path, 2));
  return [...byNumber.values()].sort((a, b) => a.number - b.number);
}

async function contentChangedAt(forge: FakeForge, path: string, number: number): Promise<string> {
  return computeContentChangedAt(await readContentChangeFacts(forge, path, number));
}

async function knownTypes(forge: FakeForge, path: string): Promise<string[]> {
  const rules = parseRepoRules((await forge.readFile(path, '.kanbai.yaml')) ?? '');
  if (!rules.ok) throw new Error(`${path}: ${rules.errors.join('\n')}`);
  return Object.keys(rules.rules.types);
}

async function tempFile(content: string): Promise<string> {
  const dir = await mkdtemp(join(tmpdir(), 'kanbai-seed-'));
  const file = join(dir, 'seed.json');
  await writeFile(file, content);
  return file;
}

describe('loadFakeForgeSeed', () => {
  it('reads a seed file that createFakeForge accepts', async () => {
    const file = await tempFile(
      JSON.stringify({ repos: [{ path: 'acme/api', issues: [{ title: 'a' }] }] }),
    );
    const forge = createFakeForge(await loadFakeForgeSeed(file));
    expect((await forge.getIssue('acme/api', 1)).title).toBe('a');
  });

  it('names the file when it is missing, not JSON or not a valid seed', async () => {
    const missing = join(tmpdir(), 'kanbai-no-such-seed.json');
    await expect(loadFakeForgeSeed(missing)).rejects.toThrow(
      `Cannot read the fake forge seed ${missing}`,
    );

    const notJson = await tempFile('{ nope');
    await expect(loadFakeForgeSeed(notJson)).rejects.toThrow(`${notJson} is not valid JSON`);

    const invalid = await tempFile(JSON.stringify({ repos: [{ path: 'acme/api', issues: [{}] }] }));
    await expect(loadFakeForgeSeed(invalid)).rejects.toThrow(
      new RegExp(
        `Invalid fake forge seed .*seed\\.json:[\\s\\S]*repos\\[0\\]\\.issues\\[0\\]\\.title`,
      ),
    );
  });
});

describe('basic-seed.json fixture', () => {
  it('has 2 repositories with a valid .kanbai.yaml and 11 issues', async () => {
    const forge = createFakeForge(await loadFakeForgeSeed(BASIC_SEED));
    let count = 0;
    for (const path of REPOS) {
      expect((await forge.getRepository(path)).path).toBe(path);
      await knownTypes(forge, path);
      count += (await allIssues(forge, path)).length;
    }
    expect(count).toBe(11);
  });

  it('covers every status, blocked, ready, every anomaly and stale approvals', async () => {
    const forge = createFakeForge(await loadFakeForgeSeed(BASIC_SEED));
    const statuses = new Set<string>();
    const anomalies = new Set<AnomalyCode>();
    const labels = new Set<string>();
    let multipleAssignees = 0;
    let staleApprovals = 0;

    for (const path of REPOS) {
      const known = await knownTypes(forge, path);
      for (const issue of await allIssues(forge, path)) {
        const { number } = issue;
        const facts = deriveTask(issue, known);
        statuses.add(facts.status);
        for (const anomaly of facts.anomalies) anomalies.add(anomaly.code);
        for (const label of issue.labels) labels.add(label);
        if (issue.assignees.length > 1) multipleAssignees += 1;

        const changedAt = Date.parse(await contentChangedAt(forge, path, number));
        const reactions = await forge.listApprovalReactions(path, number);
        if (reactions.some((reaction) => Date.parse(reaction.createdAt) < changedAt)) {
          staleApprovals += 1;
        }
      }
    }

    expect([...statuses].sort()).toEqual([...STATUSES].sort());
    expect([...anomalies].sort()).toEqual(
      [
        'missing-type',
        'multiple-types',
        'unknown-type',
        'multiple-priorities',
        'multiple-story-points',
        'invalid-story-points',
        'multiple-assignees',
        'missing-dod',
      ].sort(),
    );
    expect(multipleAssignees).toBeGreaterThan(0);
    expect(staleApprovals).toBeGreaterThan(0);
    expect(labels).toContain('blocked');
    expect(labels).toContain('ready');
  });

  it('holds a closed and an active sprint, and pull requests that close or mention issues', async () => {
    const forge = createFakeForge(await loadFakeForgeSeed(BASIC_SEED));
    expect((await forge.listMilestones('acme/api')).map((m) => [m.title, m.state])).toEqual([
      ['Sprint 1', 'closed'],
      ['Sprint 2', 'open'],
    ]);
    expect(await forge.getLinkedChangeRequests('acme/api', 1)).toEqual([
      {
        url: 'https://github.com/acme/api/pull/9',
        path: 'acme/api',
        number: 9,
        title: 'Pull request 9',
        merged: true,
        closes: true,
      },
    ]);
    expect(await forge.getLinkedChangeRequests('acme/api', 7)).toEqual([
      {
        url: 'https://github.com/acme/api/pull/11',
        path: 'acme/api',
        number: 11,
        title: 'Try a new cache layer',
        merged: false,
        closes: false,
      },
    ]);
    expect(
      (await forge.listIssuesByMilestone('acme/web', 'Sprint 2')).map((i) => i.number),
    ).toEqual([3]);
  });
});
