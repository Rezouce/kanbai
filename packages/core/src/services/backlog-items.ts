/** Backlog items: a task as the backlog and the sprint board list it, and the backlog filters. Pure. */
import { requiresStoryPoints, rulesTeams, type RepoRules } from '../config/repo-rules.js';
import { deriveTask, sameLogin } from '../domain/task.js';
import type { IssueSnapshot, RepoRef } from '../domain/types.js';
import type { Readiness } from './readiness.js';
import { sprintMilestoneTitle } from './sprint-model.js';
import type { BacklogFilters, BacklogItem, HostAssignee } from './tasks-read.js';

/** The backlog item of an issue, read with the rules of its repository. */
export function toItem(
  repo: RepoRef,
  ref: string,
  issue: IssueSnapshot,
  rules: RepoRules,
  readiness: Readiness,
): BacklogItem {
  const facts = deriveTask(issue, Object.keys(rules.types), rulesTeams(rules));
  return {
    ref,
    repo,
    number: issue.number,
    title: issue.title,
    url: issue.webUrl,
    createdAt: issue.createdAt,
    updatedAt: issue.updatedAt,
    status: facts.status,
    blocked: facts.blocked,
    paused: facts.paused,
    type: facts.type,
    team: facts.team,
    priority: facts.priority,
    estimate: facts.estimate,
    assignee: facts.assignee,
    milestone: facts.milestone,
    otherSprint: null,
    nextSprintTeams: facts.nextSprintTeams,
    nextSprint: false,
    missingStoryPoints: facts.estimate === null && requiresStoryPoints(rules, facts.type),
    ready: readiness.ready,
    readyReasons: readiness.reasons,
    anomalies: facts.anomalies,
  };
}

/** Whether an item passes the backlog filters. `team` is the user's: sprint filters name its sprints. */
export function matches(
  filters: BacklogFilters,
  team: string | null,
): (item: BacklogItem) => boolean {
  const oneOf = <T>(values: readonly T[] | undefined, value: T): boolean =>
    values === undefined || values.length === 0 || values.includes(value);
  const repos = filters.repo?.map((repo) =>
    repo
      .trim()
      .replace(/^\/+|\/+$/g, '')
      .toLowerCase(),
  );
  const sprints = filters.sprint?.map((sprint) => sprintMilestoneTitle(sprint, team));
  return (item) =>
    (repos === undefined ||
      repos.length === 0 ||
      repos.includes(item.repo.path.toLowerCase()) ||
      repos.includes(`${item.repo.host}/${item.repo.path}`.toLowerCase())) &&
    oneOf(filters.type, item.type) &&
    oneOf(filters.priority, item.priority) &&
    oneOf(filters.status, item.status) &&
    (filters.assignee === undefined ||
      filters.assignee.length === 0 ||
      filters.assignee.some((value) => assigneeMatches(value, item))) &&
    oneOf(filters.ready, item.ready) &&
    oneOf(filters.blocked, item.blocked) &&
    oneOf(filters.milestone, item.milestone) &&
    (sprints === undefined || sprints.length === 0 || sprints.includes(item.milestone ?? '')) &&
    (filters.anomaliesOnly !== true || item.anomalies.length > 0);
}

function assigneeMatches(value: string | null | HostAssignee, item: BacklogItem): boolean {
  const login = item.assignee?.login ?? null;
  if (value === null || login === null) return value === login;
  // Logins are case-insensitive on GitHub and GitLab.
  if (typeof value === 'string') return sameLogin(value, login);
  return value.host.toLowerCase() === item.repo.host.toLowerCase() && sameLogin(value.login, login);
}
