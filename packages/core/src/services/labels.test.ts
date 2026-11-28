import { describe, expect, it } from 'vitest';
import { parseRepoRules, type RepoRules } from '../config/repo-rules.js';
import { createFakeForge, type FakeForge } from '../forge/fake-forge.js';
import type { FakeLabelSeed } from '../forge/fake-forge-seed.js';
import { ensureStoryPointsLabel, MANAGED_LABEL_DESCRIPTION, provisionLabels } from './labels.js';

const REPO = 'acme/api';

function rules(yaml: string): RepoRules {
  const result = parseRepoRules(yaml);
  if (!result.ok) throw new Error(result.errors.join('\n'));
  return result.rules;
}

const TWO_TYPES = rules(`version: 1
types:
  feature-development: { approvals: 2, storyPoints: required }
  bugfix: { approvals: 1, storyPoints: optional }
`);

const ALL_LABELS = [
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

    const created = await provisionLabels(forge, REPO, TWO_TYPES);

    expect(created).toEqual(ALL_LABELS);
    expect((await forge.listLabels(REPO)).sort(byName)).toEqual([...ALL_LABELS].sort(byName));
  });

  it('creates only the missing labels and keeps unrelated ones', async () => {
    const forge = forgeWith([
      { name: 'ready', color: '#2ea44f', description: 'Ready' },
      { name: 'priority:high', color: '#d93f0b' },
      { name: 'good first issue', color: '#7057ff' },
    ]);

    const created = await provisionLabels(forge, REPO, TWO_TYPES);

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

    const created = await provisionLabels(forge, REPO, TWO_TYPES);

    expect(created.map((label) => label.name)).not.toContain('blocked');
    expect(await forge.listLabels(REPO)).toContainEqual({
      name: 'blocked',
      color: '#000000',
      description: 'Stuck',
    });
  });

  it('treats a label differing only by case as existing on GitHub, not on GitLab', async () => {
    const github = forgeWith([{ name: 'Blocked', color: '#000000' }], 'github');
    expect((await provisionLabels(github, REPO, TWO_TYPES)).map((l) => l.name)).not.toContain(
      'blocked',
    );

    const gitlab = forgeWith([{ name: 'Blocked', color: '#000000' }], 'gitlab');
    expect((await provisionLabels(gitlab, REPO, TWO_TYPES)).map((l) => l.name)).toContain(
      'blocked',
    );
  });

  it('creates nothing when run again with the same rules', async () => {
    const forge = forgeWith();
    await provisionLabels(forge, REPO, TWO_TYPES);

    expect(await provisionLabels(forge, REPO, TWO_TYPES)).toEqual([]);
  });

  it('creates the label of a type added to the rules when run again, and deletes none', async () => {
    const forge = forgeWith();
    await provisionLabels(forge, REPO, TWO_TYPES);

    const changed = rules(`version: 1
types:
  bugfix: { approvals: 1, storyPoints: optional }
  migration: { approvals: 0, storyPoints: optional }
`);
    const created = await provisionLabels(forge, REPO, changed);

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

  it('rejects a negative value without touching the forge', async () => {
    const forge = forgeWith();

    await expect(ensureStoryPointsLabel(forge, REPO, -1)).rejects.toThrow(RangeError);
    expect(await forge.listLabels(REPO)).toEqual([]);
  });
});
