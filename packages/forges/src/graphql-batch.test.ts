import { describe, expect, it } from 'vitest';
import { GITHUB_BATCH_SHAPES, GITHUB_REPO_BATCH } from './github/github-forge.js';
import {
  GITLAB_BATCH_SHAPES,
  GITLAB_BATCH_SHAPES_WITH_STATUS,
  GITLAB_REPO_BATCH,
} from './gitlab/client.js';
import { runRepoBatch, type BatchShape, type RepoBatchForge } from './graphql-batch.js';

type Variables = Readonly<Record<string, unknown>>;

/** The variables a batched backlog read shares. */
const SHARED_VARIABLES: Variables = {
  rulesExpr: 'HEAD:.kanbai.yaml',
  rulesPaths: ['.kanbai.yaml'],
  sprints: 'Sprint',
  includeLabels: true,
  includeMilestones: true,
};

/** The repositories of each query `runRepoBatch` sends for `count` repositories. */
async function sentSizes(
  forge: RepoBatchForge,
  shape: BatchShape,
  count: number,
  sharedVariables: Variables,
): Promise<number[]> {
  const sizes: number[] = [];
  await runRepoBatch(forge, {
    shape,
    paths: Array.from({ length: count }, (_, i) => `acme/repo-${String(i)}`),
    sharedVariables,
    variablesOf: (path, i) => ({ [`p${i}`]: path }),
    send: (_query, _variables, paths) => {
      sizes.push(paths.length);
      return Promise.resolve({ data: {}, errors: [] });
    },
    read: () => Promise.resolve(null),
    refused: () => new Error('refused'),
  });
  return sizes;
}

describe('runRepoBatch', () => {
  it('puts as many repositories in a query as each shape allows', async () => {
    const perQuery = async (forge: RepoBatchForge, shapes: Readonly<Record<string, BatchShape>>) =>
      Object.fromEntries(
        await Promise.all(
          Object.entries(shapes).map(
            async ([name, shape]): Promise<[string, number | undefined]> => [
              name,
              (await sentSizes(forge, shape, 12, SHARED_VARIABLES))[0],
            ],
          ),
        ),
      );

    // GitHub stays far under its node budget: only the number of repositories splits a batch.
    expect(await perQuery(GITHUB_REPO_BATCH, GITHUB_BATCH_SHAPES)).toEqual({
      backlog: 5,
      sprintBoard: 5,
      milestones: 5,
      rules: 5,
    });
    expect(await perQuery(GITLAB_REPO_BATCH, GITLAB_BATCH_SHAPES)).toEqual({
      backlog: 1,
      sprintBoard: 3,
      sprintIssues: 2,
      milestones: 5,
      rules: 5,
    });
    expect(await perQuery(GITLAB_REPO_BATCH, GITLAB_BATCH_SHAPES_WITH_STATUS)).toEqual({
      backlog: 1,
      sprintBoard: 3,
      sprintIssues: 1,
      milestones: 5,
      rules: 5,
    });
  });
});
