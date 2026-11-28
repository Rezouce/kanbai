import type { RepoRules } from '../config/repo-rules.js';
import {
  ABANDONED_LABEL,
  BLOCKED_LABEL,
  IN_PROGRESS_LABEL,
  LABEL_COLORS,
  PRIORITY_LABELS,
  READY_LABEL,
  storyPointsLabel,
  typeLabel,
} from '../domain/labels.js';
import { PRIORITIES, type StoryPoints } from '../domain/types.js';
import type { ForgeClient, ForgeLabel } from '../forge/forge-client.js';

/** Description of every label KanbAI creates. */
export const MANAGED_LABEL_DESCRIPTION = 'Managed by KanbAI';

/**
 * Labels KanbAI needs in a repository with these rules: one `type:<key>` per type, the four
 * `priority:*`, `status:in-progress`, `ready`, `blocked` and `abandoned`, with their reference
 * colors. `sp:*` labels are not included: they are created on demand.
 */
export function requiredLabels(rules: RepoRules): ForgeLabel[] {
  const managed = (name: string, color: string): ForgeLabel => ({
    name,
    color,
    description: MANAGED_LABEL_DESCRIPTION,
  });
  return [
    ...Object.keys(rules.types).map((key) => managed(typeLabel(key), LABEL_COLORS.type)),
    ...PRIORITIES.map((priority) =>
      managed(PRIORITY_LABELS[priority], LABEL_COLORS.priority[priority]),
    ),
    managed(IN_PROGRESS_LABEL, LABEL_COLORS.inProgress),
    managed(READY_LABEL, LABEL_COLORS.ready),
    managed(BLOCKED_LABEL, LABEL_COLORS.blocked),
    managed(ABANDONED_LABEL, LABEL_COLORS.abandoned),
  ];
}

// GitHub label names are case-insensitive (`Blocked` is `blocked`); GitLab's are not.
const labelKey = (forge: ForgeClient, name: string): string =>
  forge.forge === 'github' ? name.toLowerCase() : name;

/**
 * Creates in the repository the labels `requiredLabels(rules)` lists and the repository lacks.
 * Existing labels are never deleted, recolored or described again, even with another color.
 * Run it when following a repository and again when its rules change, so that a type added to
 * `.kanbai.yaml` gets its label. Returns the labels created, in the order of `requiredLabels`.
 */
export async function provisionLabels(
  forge: ForgeClient,
  repoPath: string,
  rules: RepoRules,
): Promise<ForgeLabel[]> {
  const existing = new Set(
    (await forge.listLabels(repoPath)).map((label) => labelKey(forge, label.name)),
  );
  const created: ForgeLabel[] = [];
  for (const label of requiredLabels(rules)) {
    if (existing.has(labelKey(forge, label.name))) continue;
    created.push(await forge.createLabel(repoPath, label));
    existing.add(labelKey(forge, label.name));
  }
  return created;
}

/**
 * Creates the `sp:<value>` label, in the canonical format (`2.50` gives `sp:2.5`), when the
 * repository lacks it. Returns the label name to put on the issue: the existing label's name
 * when the forge already has it under another case. Throws like `formatStoryPoints` for an
 * invalid value.
 */
export async function ensureStoryPointsLabel(
  forge: ForgeClient,
  repoPath: string,
  value: StoryPoints,
): Promise<string> {
  const name = storyPointsLabel(value);
  const existing = (await forge.listLabels(repoPath)).find(
    (label) => labelKey(forge, label.name) === labelKey(forge, name),
  );
  if (existing) return existing.name;
  const created = await forge.createLabel(repoPath, {
    name,
    color: LABEL_COLORS.storyPoints,
    description: MANAGED_LABEL_DESCRIPTION,
  });
  return created.name;
}
