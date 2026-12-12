import { describe, expect, it, vi } from 'vitest';
import { parseRepoRules, type RepoRules } from '../config/repo-rules.js';
import { createFakeForge, type FakeForge } from '../forge/fake-forge.js';
import type { FakeLabelSeed } from '../forge/fake-forge-seed.js';
import {
  ensureStoryPointsLabel,
  LabelCaseConflictError,
  MANAGED_LABEL_DESCRIPTION,
  PAUSED_LABEL_DESCRIPTION,
  provisionLabels,
} from './labels.js';
import { DEFAULT_READ_CONCURRENCY } from './common.js';

const REPO = 'acme/api';

function rules(yaml: string): RepoRules {
  const result = parseRepoRules(yaml);
  if (!result.ok) throw new Error(result.errors.join('\n'));
  return result.rules;
}

const TWO_TYPES = rules(`version: 1
types:
  feature-development: { storyPoints: required }
  bugfix: { storyPoints: optional }
`);

const ALL_LABELS: { name: string; color: string; description: string }[] = [
  { name: 'type:feature-development', color: '#1d76db' },
  { name: 'type:bugfix', color: '#1d76db' },
  { name: 'priority:critical', color: '#b60205' },
  { name: 'priority:high', color: '#d93f0b' },
  { name: 'priority:normal', color: '#fbca04' },
  { name: 'priority:low', color: '#c2e0c6' },
  { name: 'status:in-progress', color: '#0e8a16' },
  { name: 'ready', color: '#2ea44f' },
  { name: 'blocked', color: '#e11d21' },
  { name: 'abandoned', color: '#6a737d' },
].map((label) => ({ ...label, description: MANAGED_LABEL_DESCRIPTION }));
ALL_LABELS.push({ name: 'paused', color: '#bfd4f2', description: PAUSED_LABEL_DESCRIPTION });

function forgeWith(labels: FakeLabelSeed[] = [], forge: 'github' | 'gitlab' = 'github'): FakeForge {
  return createFakeForge({
    forge,
    host: forge === 'github' ? 'github.com' : 'gitlab.com',
    repos: [{ path: REPO, labels }],
  });
}

const byName = (a: { name: string }, b: { name: string }): number => a.name.localeCompare(b.name);

describe('provisionLabels', () => {
  it('creates every label in an empty repository, with reference colors and description', async () => {
    const forge = forgeWith();

    const { created } = await provisionLabels(forge, REPO, TWO_TYPES);

    expect(created).toEqual(ALL_LABELS);
    expect((await forge.listLabels(REPO)).sort(byName)).toEqual([...ALL_LABELS].sort(byName));
  });

  it('creates missing labels together, and fails only once every creation ended', async () => {
    const forge = forgeWith();
    const create = forge.createLabel.bind(forge);
    let running = 0;
    let most = 0;
    let ended = 0;
    vi.spyOn(forge, 'createLabel').mockImplementation(async (path, label) => {
      running += 1;
      most = Math.max(most, running);
      await new Promise((resolve) => setTimeout(resolve, 5));
      running -= 1;
      ended += 1;
      if (label.name === 'ready') throw new Error('refused');
      return create(path, label);
    });

    await expect(provisionLabels(forge, REPO, TWO_TYPES)).rejects.toThrow('refused');

    expect(most).toBeGreaterThan(1);
    expect(ended).toBe(ALL_LABELS.length);
  });

  it('shares one limit of label creations between the repositories of a forge', async () => {
    const forge = createFakeForge({
      forge: 'github',
      host: 'github.com',
      repos: [{ path: REPO }, { path: 'acme/web' }],
    });
    const create = forge.createLabel.bind(forge);
    let running = 0;
    let most = 0;
    vi.spyOn(forge, 'createLabel').mockImplementation(async (path, label) => {
      running += 1;
      most = Math.max(most, running);
      await new Promise((resolve) => setTimeout(resolve, 5));
      running -= 1;
      return create(path, label);
    });

    await Promise.all([
      provisionLabels(forge, REPO, TWO_TYPES),
      provisionLabels(forge, 'acme/web', TWO_TYPES),
    ]);

    expect(ALL_LABELS.length * 2).toBeGreaterThan(DEFAULT_READ_CONCURRENCY);
    expect(most).toBe(DEFAULT_READ_CONCURRENCY);
  });

  it('takes the labels the caller read instead of reading them again', async () => {
    const forge = forgeWith();
    const listLabels = vi.spyOn(forge, 'listLabels');
    const existing = Promise.resolve(ALL_LABELS.filter((label) => label.name !== 'ready'));

    const { created } = await provisionLabels(forge, REPO, TWO_TYPES, existing);

    expect(listLabels).not.toHaveBeenCalled();
    expect(created.map((label) => label.name)).toEqual(['ready']);
  });

  it('creates only the missing labels and keeps unrelated ones', async () => {
    const forge = forgeWith([
      { name: 'ready', color: '#2ea44f', description: 'Ready' },
      { name: 'priority:high', color: '#d93f0b' },
      { name: 'good first issue', color: '#7057ff' },
    ]);

    const { created } = await provisionLabels(forge, REPO, TWO_TYPES);

    expect(created.map((label) => label.name)).toEqual(
      ALL_LABELS.map((label) => label.name).filter(
        (name) => name !== 'ready' && name !== 'priority:high',
      ),
    );
    const labels = await forge.listLabels(REPO);
    expect(labels).toHaveLength(ALL_LABELS.length + 1);
    expect(labels).toContainEqual({ name: 'ready', color: '#2ea44f', description: 'Ready' });
    expect(labels).toContainEqual({ name: 'good first issue', color: '#7057ff', description: '' });
  });

  it('leaves an existing label with another color untouched', async () => {
    const forge = forgeWith([{ name: 'blocked', color: '#000000', description: 'Stuck' }]);

    const { created } = await provisionLabels(forge, REPO, TWO_TYPES);

    expect(created.map((label) => label.name)).not.toContain('blocked');
    expect(await forge.listLabels(REPO)).toContainEqual({
      name: 'blocked',
      color: '#000000',
      description: 'Stuck',
    });
  });

  it('reports a label that exists only under another case on GitHub instead of creating it', async () => {
    const github = forgeWith(
      [
        { name: 'Blocked', color: '#000000' },
        { name: 'Type:Bugfix', color: '#000000' },
      ],
      'github',
    );

    const result = await provisionLabels(github, REPO, TWO_TYPES);

    expect(result.created.map((label) => label.name)).not.toContain('blocked');
    expect(result.created.map((label) => label.name)).not.toContain('type:bugfix');
    expect(result.caseConflicts).toEqual([
      { expected: 'type:bugfix', existing: 'Type:Bugfix' },
      { expected: 'blocked', existing: 'Blocked' },
    ]);
  });

  it('creates the exact label next to a case variant on GitLab, with no conflict', async () => {
    const gitlab = forgeWith([{ name: 'Blocked', color: '#000000' }], 'gitlab');

    const result = await provisionLabels(gitlab, REPO, TWO_TYPES);

    expect(result.created.map((label) => label.name)).toContain('blocked');
    expect(result.caseConflicts).toEqual([]);
    expect((await gitlab.listLabels(REPO)).map((label) => label.name)).toContain('Blocked');
  });

  it('creates nothing when run again with the same rules', async () => {
    const forge = forgeWith();
    await provisionLabels(forge, REPO, TWO_TYPES);

    expect(await provisionLabels(forge, REPO, TWO_TYPES)).toEqual({
      created: [],
      caseConflicts: [],
    });
  });

  it('creates the label of a type added to the rules when run again, and deletes none', async () => {
    const forge = forgeWith();
    await provisionLabels(forge, REPO, TWO_TYPES);

    const changed = rules(`version: 1
types:
  bugfix: { storyPoints: optional }
  migration: { storyPoints: optional }
`);
    const { created } = await provisionLabels(forge, REPO, changed);

    expect(created).toEqual([
      { name: 'type:migration', color: '#1d76db', description: MANAGED_LABEL_DESCRIPTION },
    ]);
    const names = (await forge.listLabels(REPO)).map((label) => label.name);
    expect(names).toContain('type:feature-development');
    expect(names).toHaveLength(ALL_LABELS.length + 1);
  });

  it('rejects an unknown repository', async () => {
    await expect(provisionLabels(forgeWith(), 'acme/missing', TWO_TYPES)).rejects.toThrow(
      /acme\/missing/,
    );
  });
});

describe('ensureStoryPointsLabel', () => {
  it('creates the canonical sp label when missing', async () => {
    const forge = forgeWith();

    expect(await ensureStoryPointsLabel(forge, REPO, 2.5)).toBe('sp:2.5');
    expect(await forge.listLabels(REPO)).toEqual([
      { name: 'sp:2.5', color: '#5319e7', description: MANAGED_LABEL_DESCRIPTION },
    ]);
  });

  it('writes 2.50 as sp:2.5 and 0 as sp:0', async () => {
    const forge = forgeWith();

    expect(await ensureStoryPointsLabel(forge, REPO, Number('2.50'))).toBe('sp:2.5');
    expect(await ensureStoryPointsLabel(forge, REPO, 0)).toBe('sp:0');
  });

  it('reuses an existing label without changing it', async () => {
    const forge = forgeWith([{ name: 'sp:3', color: '#000000', description: '' }]);

    expect(await ensureStoryPointsLabel(forge, REPO, 3)).toBe('sp:3');
    expect(await forge.listLabels(REPO)).toEqual([
      { name: 'sp:3', color: '#000000', description: '' },
    ]);
  });

  it('refuses an sp label that GitHub has only under another case, without changing it', async () => {
    const forge = forgeWith([{ name: 'SP:3', color: '#000000', description: '' }], 'github');

    const error: unknown = await ensureStoryPointsLabel(forge, REPO, 3).catch((e: unknown) => e);

    expect(error).toBeInstanceOf(LabelCaseConflictError);
    expect(error).toMatchObject({ expected: 'sp:3', existing: 'SP:3' });
    expect((error as Error).message).toMatch(/"SP:3" of acme\/api must be renamed "sp:3"/);
    expect(await forge.listLabels(REPO)).toEqual([
      { name: 'SP:3', color: '#000000', description: '' },
    ]);
  });

  it('creates the sp label next to a case variant on GitLab', async () => {
    const forge = forgeWith([{ name: 'SP:3', color: '#000000', description: '' }], 'gitlab');

    expect(await ensureStoryPointsLabel(forge, REPO, 3)).toBe('sp:3');
    expect((await forge.listLabels(REPO)).map((label) => label.name).sort()).toEqual([
      'SP:3',
      'sp:3',
    ]);
  });

  it('returns the label when a concurrent write created it first', async () => {
    const forge = forgeWith();

    expect(
      await Promise.all([
        ensureStoryPointsLabel(forge, REPO, 13),
        ensureStoryPointsLabel(forge, REPO, 13),
      ]),
    ).toEqual(['sp:13', 'sp:13']);
    expect(await forge.listLabels(REPO)).toEqual([
      { name: 'sp:13', color: '#5319e7', description: MANAGED_LABEL_DESCRIPTION },
    ]);
  });

  it('rethrows a creation failure when the label is still missing', async () => {
    const forge = forgeWith();
    forge.createLabel = () => Promise.reject(new Error('boom'));

    await expect(ensureStoryPointsLabel(forge, REPO, 3)).rejects.toThrow('boom');
  });

  it('rejects a negative value without touching the forge', async () => {
    const forge = forgeWith();

    await expect(ensureStoryPointsLabel(forge, REPO, -1)).rejects.toThrow(RangeError);
    expect(await forge.listLabels(REPO)).toEqual([]);
  });
});
