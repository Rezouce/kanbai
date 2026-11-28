import { describe, expect, it } from 'vitest';
import * as core from './index.js';

describe('@kanbai/core', () => {
  it('exposes the product name', () => {
    expect(core.PRODUCT_NAME).toBe('KanbAI');
  });

  it('exports the domain model', () => {
    for (const name of [
      'deriveTask',
      'deriveStatus',
      'compareBacklog',
      'formatStoryPoints',
      'parseStoryPointsLabel',
      'storyPointsLabel',
      'typeLabel',
      'parseTypeLabel',
      'priorityLabel',
      'parsePriorityLabel',
      'statusDisplayName',
      'LABEL_COLORS',
      'IN_PROGRESS_LABEL',
      'READY_LABEL',
      'BLOCKED_LABEL',
      'ABANDONED_LABEL',
      'formatStartComment',
      'parseSprintComment',
      'formatMilestoneDescription',
      'parseMilestoneDescription',
      'parseTaskEventComment',
    ]) {
      expect(core, name).toHaveProperty(name);
    }
  });
});
