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

export const timelineSchema = z.object({
  repository: z.object({
    issue: z.object({
      timelineItems: z.object({
        pageInfo: pageInfoSchema,
        nodes: z.array(labelEventNode),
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

// ---------------------------------------------------------------------------------------------
// Consolidated GraphQL bundle schemas (S3, S4, S5)

const gqlConnection = <T extends z.ZodType>(node: T) =>
  z.object({
    pageInfo: pageInfoSchema,
    nodes: z.array(node),
  });

export const gqlLabelSchema = z.object({
  name: z.string(),
  color: z.string(),
  description: z.string().nullable().optional(),
});

export const gqlMilestoneSchema = z.object({
  number: z.number().int(),
  title: z.string(),
  state: z.enum(['OPEN', 'CLOSED']),
  description: z.string().nullable().optional(),
  dueOn: z.string().nullable().optional(),
});
export type GitHubGqlMilestone = z.output<typeof gqlMilestoneSchema>;

export const gqlCommentSchema = z.object({
  databaseId: z.number().int().nullable(),
  author: userRef,
  body: z.string(),
  createdAt: z.string(),
  updatedAt: z.string(),
});
export type GitHubGqlComment = z.output<typeof gqlCommentSchema>;

export const gqlIssueSchema = z.object({
  number: z.number().int(),
  title: z.string(),
  body: z.string(),
  state: z.enum(['OPEN', 'CLOSED']),
  createdAt: z.string(),
  updatedAt: z.string(),
  url: z.string(),
  author: userRef,
  milestone: z.object({ title: z.string() }).nullable(),
  labels: gqlConnection(z.object({ name: z.string() })),
  assignees: gqlConnection(
    z.object({
      login: z.string(),
      name: z.string().nullable().optional(),
      avatarUrl: z.string(),
    }),
  ),
  comments: gqlConnection(gqlCommentSchema).optional(),
});
export type GitHubGqlIssue = z.output<typeof gqlIssueSchema>;

const gqlCombinedTimelineNode = z.union([
  z.object({
    __typename: z.enum(['LabeledEvent', 'UnlabeledEvent']),
    createdAt: z.string(),
    actor: userRef,
    label: z.object({ name: z.string() }),
  }),
  z.object({
    __typename: z.enum(['ClosedEvent', 'ReopenedEvent']),
    createdAt: z.string(),
    actor: userRef,
  }),
  z.object({
    __typename: z.literal('CrossReferencedEvent'),
    source: z.union([
      linkedPullRequestSchema.extend({ __typename: z.literal('PullRequest') }),
      z.object({ __typename: z.string() }),
    ]),
  }),
  z.object({ __typename: z.string() }),
]);

const gqlRepoBaseShape = {
  nameWithOwner: z.string(),
  url: z.string(),
  defaultBranchRef: z.object({ name: z.string() }).nullable(),
  rulesFile: z.object({ text: z.string().nullable().optional() }).nullable().optional(),
  labels: gqlConnection(gqlLabelSchema).optional(),
};

export const gqlTaskDetailRepoSchema = z.object({
  ...gqlRepoBaseShape,
  milestones: gqlConnection(gqlMilestoneSchema),
  issue: gqlIssueSchema
    .extend({
      comments: gqlConnection(gqlCommentSchema),
      timelineItems: gqlConnection(gqlCombinedTimelineNode),
      closedByPullRequestsReferences: gqlConnection(linkedPullRequestSchema),
    })
    .nullable(),
});

export const gqlTaskDetailBundleSchema = z.object({
  repository: gqlTaskDetailRepoSchema.nullable(),
});

export const gqlBacklogRepoSchema = z.object({
  ...gqlRepoBaseShape,
  milestones: gqlConnection(gqlMilestoneSchema).optional(),
  openIssues: gqlConnection(gqlIssueSchema),
});

export const gqlBacklogBundleSchema = z.object({
  repository: gqlBacklogRepoSchema.nullable(),
});

export const gqlMilestoneWithIssuesSchema = gqlMilestoneSchema.extend({
  issues: gqlConnection(
    gqlIssueSchema.extend({
      comments: gqlConnection(gqlCommentSchema),
    }),
  ),
});

export const gqlSprintBoardRepoSchema = z.object({
  ...gqlRepoBaseShape,
  allMilestones: gqlConnection(gqlMilestoneSchema),
  openMilestones: gqlConnection(gqlMilestoneWithIssuesSchema).optional(),
  milestone: gqlMilestoneWithIssuesSchema.nullable().optional(),
});

export const gqlSprintBoardBundleSchema = z.object({
  repository: gqlSprintBoardRepoSchema.nullable(),
});

export const gqlMilestonesOnlyRepoSchema = z.object({
  milestones: gqlConnection(gqlMilestoneSchema),
});
