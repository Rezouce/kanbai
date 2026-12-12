import { z } from 'zod';

/*
 * The fields KanbAI reads from GitLab REST API v4 responses. Objects are not strict: GitLab
 * returns many more fields, and adds new ones over time.
 */

export const userSchema = z.object({
  id: z.number(),
  username: z.string(),
  name: z.string().nullish(),
  avatar_url: z.string().nullish(),
});
export type GitLabUser = z.infer<typeof userSchema>;

export const projectSchema = z.object({
  path_with_namespace: z.string(),
  /** Null for an empty repository. */
  default_branch: z.string().nullish(),
  web_url: z.string(),
});

/** Response of `POST /projects/:id/uploads`. */
export const uploadSchema = z.object({
  /** Relative to the project: `/uploads/<secret>/<file name>`. */
  url: z.string().startsWith('/'),
  /**
   * Where the browser opens the file, from the host: `/-/project/<id>/uploads/<secret>/<file>`
   * since GitLab 17.1. The project-path form (`/<namespace>/<project>/uploads/…`) answers 404 for
   * new uploads.
   */
  full_path: z.string().regex(/^\/.*\/uploads\/[^/]+\/[^/]+$/),
  /** `![alt](/uploads/…)` for an image, `[name](/uploads/…)` otherwise. */
  markdown: z.string(),
});

export const issueSchema = z.object({
  iid: z.number(),
  /** Numeric id of the project, where the browser opens its uploads (`/-/project/<id>/uploads`). */
  project_id: z.number(),
  title: z.string(),
  description: z.string().nullish(),
  state: z.enum(['opened', 'closed']),
  labels: z.array(z.string()),
  assignees: z.array(userSchema).nullish(),
  author: userSchema,
  created_at: z.string(),
  updated_at: z.string(),
  /** `group_id` is set for a milestone of a parent group, `project_id` for a project's own. */
  milestone: z
    .object({ id: z.number(), title: z.string(), group_id: z.number().nullish() })
    .nullish(),
  web_url: z.string(),
});
export type GitLabIssue = z.infer<typeof issueSchema>;

export const labelSchema = z.object({
  name: z.string(),
  color: z.string(),
  description: z.string().nullish(),
});

export const noteSchema = z.object({
  id: z.number(),
  body: z.string(),
  author: userSchema,
  created_at: z.string(),
  updated_at: z.string(),
  system: z.boolean(),
});
export type GitLabNote = z.infer<typeof noteSchema>;

export const labelEventSchema = z.object({
  user: userSchema.nullish(),
  created_at: z.string(),
  /** Null when the label was deleted since. */
  label: z.object({ name: z.string() }).nullish(),
  action: z.enum(['add', 'remove']),
});
export type GitLabLabelEvent = z.infer<typeof labelEventSchema>;

export const stateEventSchema = z.object({
  user: userSchema.nullish(),
  created_at: z.string(),
  /** `opened`, `closed`, `reopened`, `locked`… */
  state: z.string(),
});

export const milestoneSchema = z.object({
  id: z.number(),
  title: z.string(),
  description: z.string().nullish(),
  state: z.enum(['active', 'closed']),
  start_date: z.string().nullish(),
  due_date: z.string().nullish(),
  /** Set for a milestone of a parent group (listed with `include_ancestors`), null for the project's. */
  group_id: z.number().nullish(),
});
export type GitLabMilestone = z.infer<typeof milestoneSchema>;

export const mergeRequestSchema = z.object({
  iid: z.number(),
  title: z.string(),
  state: z.string(),
  web_url: z.string(),
  /** `full`: `group/project!12`. */
  references: z.object({ full: z.string() }),
});
export type GitLabMergeRequest = z.infer<typeof mergeRequestSchema>;

/**
 * An issue a merge request closes when merged (`/merge_requests/:iid/closes_issues`). An issue of
 * an external tracker (Jira) comes as `{ id, title }`, without `references`.
 */
export const closingIssueSchema = z.object({
  /** `full`: `group/project#12`. */
  references: z.object({ full: z.string() }).optional(),
});

export const openMergeRequestSchema = z.object({
  iid: z.number(),
  title: z.string(),
  web_url: z.string(),
  draft: z.boolean(),
  author: userSchema,
  created_at: z.string(),
  updated_at: z.string(),
});

export const mergeRequestApprovalsSchema = z.object({
  /**
   * Premium and Ultimate: the approval rules are met. Free has no rules (a paid feature): true
   * as soon as one user approved.
   */
  approved: z.boolean(),
  /** Approvals the rules require, 0 without rules (always on Free). */
  approvals_required: z.number().nullish(),
  approved_by: z.array(z.object({ user: userSchema })),
});

// ---------------------------------------------------------------------------------------------
// Consolidated GraphQL bundle schemas (GitLab Free `/api/graphql`)

const glPageInfoSchema = z.object({
  hasNextPage: z.boolean(),
  endCursor: z.string().nullable(),
});

const glConnection = <T extends z.ZodType>(node: T) =>
  z.object({
    pageInfo: glPageInfoSchema,
    nodes: z.array(node),
  });

export const glGqlLabelSchema = z.object({
  title: z.string(),
  color: z.string(),
  description: z.string().nullish(),
});

export const glGqlMilestoneSchema = z.object({
  title: z.string(),
  state: z.enum(['active', 'closed']),
  description: z.string().nullish(),
  startDate: z.string().nullish(),
  dueDate: z.string().nullish(),
});
export type GitLabGqlMilestone = z.output<typeof glGqlMilestoneSchema>;

export const glGqlNoteSchema = z.object({
  id: z.string(),
  system: z.boolean(),
  author: z.object({ username: z.string() }),
  body: z.string(),
  createdAt: z.string(),
  updatedAt: z.string(),
});
export type GitLabGqlNote = z.output<typeof glGqlNoteSchema>;

export const glGqlIssueSchema = z.object({
  iid: z.string(),
  title: z.string(),
  description: z.string().nullish(),
  state: z.enum(['opened', 'closed']),
  createdAt: z.string(),
  updatedAt: z.string(),
  webUrl: z.string(),
  author: z.object({ username: z.string() }),
  milestone: z.object({ title: z.string(), groupMilestone: z.boolean().optional() }).nullish(),
  labels: z.object({ nodes: z.array(z.object({ title: z.string() })) }),
  assignees: z.object({
    nodes: z.array(
      z.object({
        username: z.string(),
        name: z.string().nullish(),
        avatarUrl: z.string().nullish(),
      }),
    ),
  }),
  notes: glConnection(glGqlNoteSchema).optional(),
});
export type GitLabGqlIssue = z.output<typeof glGqlIssueSchema>;

const glGqlProjectBaseShape = {
  id: z.string(),
  fullPath: z.string(),
  webUrl: z.string(),
  repository: z
    .object({
      rootRef: z.string().nullish(),
      blobs: z.object({ nodes: z.array(z.object({ rawBlob: z.string().nullish() })) }).optional(),
    })
    .nullish(),
  labels: glConnection(glGqlLabelSchema).optional(),
};

export const glGqlTaskProjectSchema = z.object({
  ...glGqlProjectBaseShape,
  milestones: glConnection(glGqlMilestoneSchema),
  issue: glGqlIssueSchema.extend({ notes: glConnection(glGqlNoteSchema) }).nullable(),
});

export const glGqlTaskBundleSchema = z.object({
  project: glGqlTaskProjectSchema.nullable(),
});

export const glGqlBacklogProjectSchema = z.object({
  ...glGqlProjectBaseShape,
  milestones: glConnection(glGqlMilestoneSchema).optional(),
  openIssues: glConnection(glGqlIssueSchema),
});

export const glGqlBacklogBundleSchema = z.object({
  project: glGqlBacklogProjectSchema.nullable(),
});

export const glGqlSprintBoardProjectSchema = z.object({
  ...glGqlProjectBaseShape,
  milestones: glConnection(glGqlMilestoneSchema),
  sprintIssues: glConnection(glGqlIssueSchema.extend({ notes: glConnection(glGqlNoteSchema) })),
});

export const glGqlSprintBoardBundleSchema = z.object({
  project: glGqlSprintBoardProjectSchema.nullable(),
});

export const glGqlMilestonesOnlyProjectSchema = z.object({
  milestones: glConnection(glGqlMilestoneSchema),
});
