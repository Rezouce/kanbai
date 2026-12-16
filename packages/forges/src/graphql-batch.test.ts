import { describe, expect, it } from 'vitest';
import { GITHUB_BATCH_SHAPES, GITHUB_REPO_BATCH } from './github/github-forge.js';
import {
  GITLAB_BATCH_SHAPES,
  GITLAB_BATCH_SHAPES_WITH_STATUS,
  GITLAB_REPO_BATCH,
} from './gitlab/client.js';
import {
  graphqlPages,
  runRepoBatch,
  type BatchShape,
  type PageOfNodes,
  type RepoBatchForge,
} from './graphql-batch.js';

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

describe('graphqlPages', () => {
  /** A reader of the pages after each cursor, that records the cursors it was asked for. */
  function pages(after: Readonly<Record<string, PageOfNodes<number>>>) {
    const cursors: (string | null)[] = [];
    const readPage = (cursor: string | null): Promise<PageOfNodes<number>> => {
      cursors.push(cursor);
      const page = after[String(cursor)];
      return page === undefined ? Promise.reject(new Error('no such page')) : Promise.resolve(page);
    };
    return { cursors, readPage };
  }

  it('reads the first page without a cursor, then each next page by its cursor', async () => {
    const { cursors, readPage } = pages({
      null: { pageInfo: { hasNextPage: true, endCursor: 'c1' }, nodes: [1, 2] },
      c1: { pageInfo: { hasNextPage: true, endCursor: 'c2' }, nodes: [3] },
      c2: { pageInfo: { hasNextPage: false, endCursor: null }, nodes: [4] },
    });
    expect(await graphqlPages(readPage)).toEqual({ nodes: [1, 2, 3, 4], complete: true });
    expect(cursors).toEqual([null, 'c1', 'c2']);
  });

  it('goes on from a page already read', async () => {
    const { cursors, readPage } = pages({
      c1: { pageInfo: { hasNextPage: false }, nodes: [3] },
    });
    const first = { pageInfo: { hasNextPage: true, endCursor: 'c1' }, nodes: [1, 2] };
    expect(await graphqlPages(readPage, first)).toEqual({ nodes: [1, 2, 3], complete: true });
    expect(cursors).toEqual(['c1']);
  });

  it('stops, incomplete, at a page that has a next page but no cursor', async () => {
    const { cursors, readPage } = pages({
      null: { pageInfo: { hasNextPage: true, endCursor: 'c1' }, nodes: [1] },
      c1: { pageInfo: { hasNextPage: true, endCursor: null }, nodes: [2] },
    });
    expect(await graphqlPages(readPage)).toEqual({ nodes: [1, 2], complete: false });
    expect(cursors).toEqual([null, 'c1']);
  });
});
