import { z } from 'zod';

/*
 * The fields KanbAI reads from GitHub responses. Objects are not strict: GitHub returns many more
 * fields, and adds new ones.
 */

/** A user that may have been deleted: GitHub then returns null, shown as `ghost`. */
const userRef = z.object({ login: z.string() }).nullable();

export const GHOST = 'ghost';
export const loginOf = (user: { login: string } | null): string => user?.login ?? GHOST;

export const userSchema = z.object({
  login: z.string(),
  name: z.string().nullable().optional(),
  avatar_url: z.string(),
});

export const repositorySchema = z.object({
  full_name: z.string(),
  default_branch: z.string(),
  html_url: z.string(),
});

export const contentSchema = z.object({
  type: z.string(),
  encoding: z.string().optional(),
  content: z.string().optional(),
});

export const labelSchema = z.object({
  name: z.string(),
  color: z.string(),
  description: z.string().nullable().optional(),
});

export const milestoneSchema = z.object({
  number: z.number().int(),
  title: z.string(),
  state: z.enum(['open', 'closed']),
  description: z.string().nullable(),
  due_on: z.string().nullable(),
});
export type GitHubMilestone = z.output<typeof milestoneSchema>;

export const issueSchema = z.object({
  number: z.number().int(),
  title: z.string(),
  body: z.string().nullable().optional(),
  state: z.enum(['open', 'closed']),
  labels: z.array(z.union([z.string(), z.object({ name: z.string() })])),
  assignees: z.array(userSchema).nullable().optional(),
  user: userRef,
  milestone: z.object({ title: z.string() }).nullable(),
  created_at: z.string(),
  updated_at: z.string(),
  html_url: z.string(),
  /** Reaction counts, by content. */
  reactions: z.object({ '+1': z.number().int().nonnegative() }).optional(),
  /** Present on pull requests only: the issues endpoints return them too. */
  pull_request: z.unknown().optional(),
});
export type GitHubIssue = z.output<typeof issueSchema>;

export const commentSchema = z.object({
  id: z.number().int(),
  user: userRef,
  body: z.string().nullable().optional(),
  created_at: z.string(),
  updated_at: z.string(),
});

/** The issue (or pull request) a comment belongs to, by its API URL. */
export const commentIssueSchema = z.object({ issue_url: z.string() });

export const reactionSchema = z.object({
  id: z.number().int(),
  user: userRef,
  content: z.string(),
  created_at: z.string(),
});

const pageInfoSchema = z.object({
  hasNextPage: z.boolean(),
  endCursor: z.string().nullable(),
});

const labelEventNode = z.object({
  __typename: z.enum(['LabeledEvent', 'UnlabeledEvent']),
  createdAt: z.string(),
  actor: userRef,
  label: z.object({ name: z.string() }),
});

const renamedTitleNode = z.object({
  __typename: z.literal('RenamedTitleEvent'),
  createdAt: z.string(),
});

export const timelineSchema = z.object({
  repository: z.object({
    issue: z.object({
      createdAt: z.string(),
      lastEditedAt: z.string().nullable(),
      timelineItems: z.object({
        pageInfo: pageInfoSchema,
        nodes: z.array(z.discriminatedUnion('__typename', [labelEventNode, renamedTitleNode])),
      }),
    }),
  }),
});
export type TimelineNode = z.output<
  typeof timelineSchema
>['repository']['issue']['timelineItems']['nodes'][number];

export const stateEventsSchema = z.object({
  repository: z.object({
    issue: z.object({
      timelineItems: z.object({
        pageInfo: pageInfoSchema,
        nodes: z.array(
          z.object({
            __typename: z.enum(['ClosedEvent', 'ReopenedEvent']),
            createdAt: z.string(),
            actor: userRef,
          }),
        ),
      }),
    }),
  }),
});

export const linkedPullRequestSchema = z.object({
  url: z.string(),
  number: z.number(),
  title: z.string(),
  merged: z.boolean(),
  state: z.enum(['OPEN', 'CLOSED', 'MERGED']),
  repository: z.object({ nameWithOwner: z.string() }),
});

export const closingPullRequestsSchema = z.object({
  repository: z.object({
    issue: z.object({
      closedByPullRequestsReferences: z.object({
        pageInfo: pageInfoSchema,
        nodes: z.array(linkedPullRequestSchema),
      }),
    }),
  }),
});

/** Cross-references of an issue: from pull requests, or from issues (left out). */
export const referencingPullRequestsSchema = z.object({
  repository: z.object({
    issue: z.object({
      timelineItems: z.object({
        pageInfo: pageInfoSchema,
        nodes: z.array(
          z.object({
            source: z.union([
              linkedPullRequestSchema.extend({ __typename: z.literal('PullRequest') }),
              z.object({ __typename: z.string() }),
            ]),
          }),
        ),
      }),
    }),
  }),
});

export const openPullRequestsSchema = z.object({
  repository: z.object({
    pullRequests: z.object({
      pageInfo: pageInfoSchema,
      nodes: z.array(
        z.object({
          number: z.number(),
          title: z.string(),
          url: z.string(),
          isDraft: z.boolean(),
          createdAt: z.string(),
          updatedAt: z.string(),
          author: userRef,
          /** Null when no rule of the repository requires a review. */
          reviewDecision: z.enum(['APPROVED', 'CHANGES_REQUESTED', 'REVIEW_REQUIRED']).nullable(),
          latestOpinionatedReviews: z.object({
            nodes: z.array(z.object({ state: z.string(), author: userRef })),
          }),
        }),
      ),
    }),
  }),
});
