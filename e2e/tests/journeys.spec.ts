import type { Locator } from '@playwright/test';
import { backlogRow, expect, openTask, test } from './fixtures.js';
import {
  ACTIVE_SPRINT_SEED,
  BACKLOG_SEED,
  EXPORT_TASK,
  FULL_SPRINT_SEED,
  GITLAB_STATUSES_SPRINT_SEED,
  HOST,
  NO_RULES_REPO,
  ONBOARDING_TASK,
  REPO,
  REVIEWS_SEED,
  TIMEOUT_TASK,
  TRACKED_SPRINT_SEED,
} from './seeds.js';

test.describe('following repositories', () => {
  test.use({ followed: [] });

  test('a repository without .kanbai.yaml shows the default file; a valid one is followed', async ({
    page,
  }) => {
    await page.goto('/repositories');
    await expect(page.getByTestId('repos-empty')).toBeVisible();

    await page.getByTestId('follow-url').fill(`https://github.com/${NO_RULES_REPO}`);
    await page.getByTestId('follow-submit').click();
    const dialog = page.getByRole('dialog', {
      name: `${HOST}/${NO_RULES_REPO} has no .kanbai.yaml`,
    });
    await expect(dialog).toBeVisible();
    await expect(dialog.getByTestId('default-rules')).toContainText('version: 1');
    await expect(dialog.getByTestId('default-rules')).toContainText(
      'feature: { storyPoints: required }',
    );
    await dialog.getByTestId('rules-dialog-close').click();
    await expect(dialog).toBeHidden();
    await expect(page.getByTestId('repos-empty')).toBeVisible();

    await page.getByTestId('follow-url').fill(`https://github.com/${REPO}`);
    await page.getByTestId('follow-submit').click();
    await expect(page.getByTestId('repos-notice')).toContainText(`Following ${HOST}/${REPO}.`);
    const row = page.locator(`[data-testid="repo-row"][data-repo="${HOST}/${REPO}"]`);
    await expect(row).toHaveAttribute('data-status', 'ok');
    await expect(row.getByTestId('repo-types')).toHaveText('Types: feature-development, bugfix');
    await expect(page.getByTestId('repo-row')).toHaveCount(1);
  });
});

test('a new task with a Definition of Done is Ready at once', async ({ page }) => {
  await page.goto('/backlog');
  await page.getByTestId('new-task-open').click();
  const form = page.getByTestId('new-task-form');
  await form.getByTestId('new-task-type').selectOption('feature-development');
  await form.getByTestId('new-task-title').fill('Send the monthly report by email');
  await form.getByTestId('new-task-story-points').fill('3');
  if ((await form.getByTestId('dod-text').count()) === 0) {
    await form.getByTestId('dod-add').click();
  }
  await form.getByTestId('dod-text').first().fill('The report reaches every admin');
  await form.getByTestId('new-task-submit').click();
  await expect(form).toBeHidden();

  // The seed holds #1 to #4: the new issue is #5.
  const row = backlogRow(page, 5);
  await expect(row.getByTestId('row-title')).toHaveText('Send the monthly report by email');
  await expect(row.getByTestId('row-estimate')).toHaveValue('3');
  await expect(row).toHaveAttribute('data-state', 'ready');

  // The priority changes in place.
  await row.getByTestId('row-priority').selectOption('critical');
  await expect(row.getByTestId('row-priority-status')).toHaveAttribute('data-state', 'saved');
  await expect(row.getByTestId('row-priority')).toHaveValue('critical');
});

test('editing the description keeps the task Ready and posts no comment', async ({ page }) => {
  await openTask(page, EXPORT_TASK);
  const badges = page.getByTestId('task-badges');
  await expect(badges.getByTestId('badge-ready')).toBeVisible();

  const content = page.getByTestId('task-content');
  await content.getByTestId('content-edit').click();
  await content.getByTestId('markdown-input').fill('Accounting wants a weekly CSV export.');
  await content.getByTestId('content-save').click();
  await expect(content.getByTestId('task-description')).toContainText('weekly CSV export');
  await expect(badges.getByTestId('badge-ready')).toBeVisible();

  await page.getByTestId('tab-history').click();
  await expect(page.getByTestId('generated-comment')).toHaveCount(0);
});

test('starting a sprint: a Ready task is selected, the capacity warning is confirmed', async ({
  page,
}) => {
  // Without an active sprint, the Kanban offers to start one, and so does the Backlog.
  await page.goto('/kanban');
  await expect(page.getByTestId('kanban-start-sprint')).toHaveAttribute('href', '/backlog?plan=1');
  await page.goto('/backlog');
  await page.getByTestId('plan-sprint').click();
  await expect(page).toHaveURL(/\/backlog\?plan=1$/);
  await expect(page.getByTestId('nav-backlog')).toHaveAttribute('aria-current', 'page');
  const candidate = (issue: number) =>
    page.locator(`[data-testid="backlog-row"][data-ref="${REPO}#${String(issue)}"]`);

  // Without a Definition of Done, a task is not Ready and cannot be planned.
  await expect(candidate(ONBOARDING_TASK).getByTestId('row-select')).toBeDisabled();
  await expect(candidate(EXPORT_TASK).getByTestId('row-select')).toBeEnabled();

  await candidate(EXPORT_TASK).getByTestId('row-select').check();
  // The header Refresh and a reload of the tab keep the selection.
  await page.getByTestId('refresh-button').click();
  await expect(candidate(EXPORT_TASK).getByTestId('row-select')).toBeChecked();
  await page.reload();
  await expect(candidate(EXPORT_TASK).getByTestId('row-select')).toBeChecked();
  const panel = page.getByTestId('selection-panel');
  await expect(panel.getByTestId('selected-task')).toHaveCount(1);
  await expect(panel.getByTestId('planned-input')).toHaveValue('3');
  await expect(panel.getByTestId('capacity-average')).toContainText('5');
  // 3 SP planned against an average of 5: more than 10% apart.
  await expect(panel.getByTestId('capacity-warning')).toBeVisible();

  await panel.getByTestId('start-sprint').click();
  const warnings = page.getByTestId('confirm-warnings');
  await expect(warnings.getByTestId('confirm-warning')).toHaveCount(1);
  await page.getByTestId('confirm-start').click();
  // A started sprint opens its Kanban.
  await expect(page).toHaveURL(/\/kanban$/);
  await expect(page.getByTestId('kanban-sprint')).toContainText('Sprint 2');
  const cards = page.getByTestId('kanban-card');
  await expect(cards).toHaveCount(1);
  await expect(cards.first()).toHaveAttribute('data-ref', `${REPO}#${String(EXPORT_TASK)}`);
  await expect(cards.first().getByTestId('card-title')).toHaveText('Export invoices as CSV');

  // Dragging the card to In progress starts the task.
  const inProgress = page.locator('[data-testid="kanban-column"][data-status="in-progress"]');
  await cards.first().dragTo(inProgress);
  await expect(inProgress.getByTestId('kanban-card')).toHaveCount(1);
  await expect(inProgress.getByTestId('kanban-card')).toHaveAttribute('aria-busy', 'false');

  // Dragging it on to Done marks it done.
  const done = page.locator('[data-testid="kanban-column"][data-status="done"]');
  await inProgress.getByTestId('kanban-card').dragTo(done);
  await expect(done.getByTestId('kanban-card')).toHaveCount(1);
  await expect(done.getByTestId('kanban-card')).toHaveAttribute('aria-busy', 'false');
  await expect(inProgress.getByTestId('kanban-card')).toHaveCount(0);
});

test.describe('a Kanban with a long column', () => {
  test.use({ seed: FULL_SPRINT_SEED });

  test('a card low in a long column drops on the empty height of a short column', async ({
    page,
  }) => {
    await page.goto('/kanban');
    const todo = page.locator('[data-testid="kanban-column"][data-status="todo"]');
    const inProgress = page.locator('[data-testid="kanban-column"][data-status="in-progress"]');
    const last = todo.getByTestId('kanban-card').last();
    await expect(todo.getByTestId('kanban-card')).toHaveCount(3);
    await expect(inProgress.getByTestId('kanban-card')).toHaveCount(0);

    // Dropped beside the card, below everything the In progress column shows.
    const card = await last.boundingBox();
    const column = await inProgress.boundingBox();
    if (card === null || column === null) throw new Error('The board is not laid out.');
    const y = card.y + card.height / 2;
    expect(y).toBeGreaterThan(column.y + 200);
    await last.dragTo(page.locator('body'), {
      targetPosition: { x: column.x + column.width / 2, y },
    });

    await expect(inProgress.getByTestId('kanban-card')).toHaveCount(1);
    await expect(inProgress.getByTestId('kanban-card')).toHaveAttribute('aria-busy', 'false');
    await expect(todo.getByTestId('kanban-card')).toHaveCount(2);
  });
});

// Work starts on tasks of the active sprint: Start is offered for those only.
test.describe('in the active sprint', () => {
  test.use({ seed: ACTIVE_SPRINT_SEED });

  test('a task is started, blocked with a reason and unblocked; the history shows the cycle', async ({
    page,
  }) => {
    await openTask(page, EXPORT_TASK);
    const status = page.getByTestId('task-status');
    const badges = page.getByTestId('task-badges');

    await page.getByTestId('action-start').click();
    await expect(status).toHaveText('In progress');

    await page.getByTestId('action-block').getByTestId('confirm-trigger').click();
    const blockDialog = page.getByRole('dialog');
    await blockDialog.getByTestId('block-reason').fill('Waiting for the staging database.');
    await blockDialog.getByTestId('confirm-confirm').click();
    await expect(badges.getByTestId('badge-blocked')).toBeVisible();

    await page.getByTestId('action-unblock').click();
    await expect(badges.getByTestId('badge-blocked')).toHaveCount(0);
    await expect(status).toHaveText('In progress');

    await page.getByTestId('tab-history').click();
    const cycle = page.getByTestId('block-cycle');
    await expect(cycle).toHaveCount(1);
    await expect(cycle).toHaveAttribute('data-open', 'false');
    await expect(cycle.getByTestId('block-reason')).toHaveText('Waiting for the staging database.');
    const generated = page.getByTestId('generated-comment');
    await expect(generated.getByTestId('generated-title')).toHaveText([
      'KanbAI · Sprint 2 · start',
      'KanbAI · Blocked',
      'KanbAI · Unblocked',
    ]);
  });

  test('a task created from the Kanban enters the sprint as Not planned', async ({ page }) => {
    await page.goto('/kanban');
    await expect(page.getByTestId('kanban-sprint')).toContainText('Sprint 2');
    await page.getByTestId('kanban-new-task').click();
    const form = page.getByTestId('new-task-form');
    await expect(form.getByTestId('new-task-sprint-note')).toContainText('Sprint 2');
    await form.getByTestId('new-task-title').fill('Fix the invoice rounding');
    await form.getByTestId('new-task-story-points').fill('2');
    await form.getByTestId('new-task-submit').click();
    await expect(form).toBeHidden();

    const todo = page.locator('[data-testid="kanban-column"][data-status="todo"]');
    const card = todo.getByTestId('kanban-card').filter({ hasText: 'Fix the invoice rounding' });
    await expect(card).toHaveCount(1);
    await expect(card.getByTestId('card-not-planned')).toBeVisible();
    await expect(page.getByTestId('kanban-notice')).toContainText('Task created in Sprint 2');
  });
});

test.describe('sprints from the backlog', () => {
  test.use({ seed: ACTIVE_SPRINT_SEED });

  test('a task leaves the active sprint and joins the next one, after confirmation', async ({
    page,
  }) => {
    await page.goto('/backlog');
    const row = backlogRow(page, EXPORT_TASK);
    // The tasks of the active sprint are hidden until the filters bar shows them.
    await expect(backlogRow(page, TIMEOUT_TASK)).toBeVisible();
    await expect(row).toHaveCount(0);
    await page.getByTestId('filter-toggle-sprintTasks').click();
    await page.locator('[data-testid="filter-option-sprintTasks"][data-value="shown"]').check();
    await expect(page).toHaveURL(/\/backlog\?sprintTasks=shown$/);
    await page.keyboard.press('Escape');
    await expect(row.getByTestId('row-sprint')).toHaveText('Sprint 2');

    // A right click opens the sprint menu; each entry asks for confirmation.
    await row.click({ button: 'right' });
    const menu = page.getByTestId('sprint-menu');
    await expect(menu.getByTestId('sprint-menu-item')).toHaveText(['Remove from Sprint 2']);
    await menu.getByTestId('sprint-menu-item').click();
    const dialog = page.getByRole('dialog', { name: `Remove ${REPO}#2 from Sprint 2?` });
    await dialog.getByTestId('confirm-confirm').click();
    await expect(dialog).toBeHidden();
    await expect(row.getByTestId('row-sprint')).toHaveCount(0);

    // The menu button opens the same menu.
    await row.getByTestId('row-menu').click();
    await menu.locator('[data-action="add-next"]').click();
    await page.getByRole('dialog').getByTestId('confirm-confirm').click();
    await expect(row.getByTestId('row-next-sprint')).toBeVisible();

    // From the keyboard: the menu button opens the menu with the focus on its first entry,
    // the arrows move, Escape closes it and gives the focus back to the button.
    const other = backlogRow(page, TIMEOUT_TASK);
    const button = other.getByTestId('row-menu');
    await button.focus();
    await page.keyboard.press('Enter');
    const entries = menu.getByTestId('sprint-menu-item');
    await expect(entries).toHaveText(['Add to Sprint 2', 'Add to the next sprint']);
    await expect(entries.first()).toBeFocused();
    await page.keyboard.press('ArrowDown');
    await expect(entries.nth(1)).toBeFocused();
    await page.keyboard.press('Escape');
    await expect(menu).toBeHidden();
    await expect(button).toBeFocused();

    // Added to the active sprint with the keyboard, after confirmation.
    await page.keyboard.press('Enter');
    await expect(entries.first()).toBeFocused();
    await page.keyboard.press('Enter');
    const addDialog = page.getByRole('dialog', { name: `Add ${REPO}#3 to Sprint 2?` });
    await addDialog.getByTestId('confirm-confirm').click();
    await expect(addDialog).toBeHidden();
    await expect(other.getByTestId('row-sprint')).toHaveText('Sprint 2');

    // The task history keeps Sprint 2, marked removed.
    await openTask(page, EXPORT_TASK);
    await page.getByTestId('tab-history').click();
    const entry = page.locator('[data-testid="sprint-entry"][data-sprint="2"]');
    await expect(entry.getByTestId('sprint-removed')).toBeVisible();
  });
});

test.describe('closing the active sprint', () => {
  test.use({ seed: ACTIVE_SPRINT_SEED });

  test('a revised estimate needs a comment; the closed sprint and its report show the values', async ({
    page,
  }) => {
    // The Kanban of the active sprint opens its closing.
    await page.goto('/kanban');
    await page.getByTestId('kanban-close-sprint').click();
    await expect(page).toHaveURL(/\/sprints\/close\?from=kanban$/);
    await expect(page.getByTestId('closing-title')).toContainText('Sprint 2');
    const task = page.getByTestId('closing-task');
    await expect(task).toHaveCount(1);
    await expect(task.getByTestId('closing-estimate')).toHaveText('3');

    // Not done: 2 SP done, 2 remaining. The revised total, 4, differs from the estimate, 3.
    await task.getByTestId('closing-done').fill('2');
    await task.getByTestId('closing-remaining').fill('2');
    await expect(task.getByTestId('closing-revised')).toHaveText('4');
    const comment = page.getByTestId('closing-comment');
    await expect(comment).toBeVisible();
    await expect(comment).toHaveAttribute('aria-invalid', 'true');
    const close = page.getByTestId('confirm-trigger');
    await expect(close).toBeDisabled();

    await comment.fill('The CSV encoding needed a fix.');
    await expect(comment).not.toHaveAttribute('aria-invalid', 'true');
    await expect(close).toBeEnabled();
    await close.click();
    await page.getByRole('dialog').getByTestId('confirm-confirm').click();
    // A closed sprint opens the backlog, where the next sprint starts, with a notice.
    await expect(page).toHaveURL(/\/backlog$/);
    const notice = page.getByTestId('backlog-notice');
    await expect(notice).toContainText('Sprint 2');
    await expect(notice.getByRole('link')).toHaveAttribute('href', '/reports/2/report');
    await page.reload();
    await expect(page.getByTestId('view-backlog')).toBeVisible();
    await expect(notice).toHaveCount(0);

    await page.goto('/reports/2');
    await expect(page.getByTestId('sprint-state')).toHaveText('Closed');
    const card = page.getByTestId('sprint-task');
    await expect(card).toHaveCount(1);
    expect(await cardValues(card)).toMatchObject({
      'Estimated at start': '3',
      Planned: '3',
      Done: '2',
      Remaining: '2',
      'Revised total': '4',
    });
    await expect(card.getByTestId('task-comment')).toContainText('The CSV encoding needed a fix.');

    await page.getByTestId('sprint-report-link').click();
    const row = page.getByTestId('report-row');
    await expect(row).toHaveCount(1);
    await expect(row).toContainText('Export invoices as CSV');
    await expect(row.getByTestId('report-comment')).toContainText('The CSV encoding needed a fix.');
    const values = await reportValues(row);
    expect(values).toMatchObject({ 'Status at end': 'To do', 'Expected status': 'Done' });
    expect(values).not.toHaveProperty('Done SP');
  });

  test('a task marked Done from the closing form closes as Done', async ({ page }) => {
    await page.goto('/sprints/close');
    const task = page.getByTestId('closing-task');
    await expect(task).toHaveCount(1);
    const status = task.getByTestId('closing-status-select');
    await expect(status).toHaveAttribute('data-status', 'todo');

    await status.selectOption('done');
    await expect(status).toHaveAttribute('data-status', 'done');
    // Nothing remains for a Done task.
    const remaining = task.getByTestId('closing-remaining');
    await expect(remaining).toHaveValue('0');
    await expect(remaining).toHaveAttribute('readonly', '');
    await task.getByTestId('closing-done').fill('3');
    const close = page.getByTestId('confirm-trigger');
    await expect(close).toBeEnabled();
    await close.click();
    await page.getByRole('dialog').getByTestId('confirm-confirm').click();
    await expect(page).toHaveURL(/\/backlog$/);

    await page.goto('/reports/2/report');
    const values = await reportValues(page.getByTestId('report-row'));
    expect(values).toMatchObject({ 'Status at end': 'Done' });
  });
});

test('an abandoned task leaves the backlog and shows Abandoned in its history', async ({
  page,
}) => {
  await page.goto('/backlog');
  await expect(backlogRow(page, ONBOARDING_TASK)).toBeVisible();

  await openTask(page, ONBOARDING_TASK);
  await page.getByTestId('action-abandon').getByTestId('confirm-trigger').click();
  const dialog = page.getByRole('dialog');
  await dialog.getByTestId('abandon-reason').fill('Duplicate of #2.');
  await dialog.getByTestId('confirm-confirm').click();
  await expect(page.getByTestId('task-status')).toHaveText('Abandoned');

  await page.getByTestId('tab-history').click();
  const abandoned = page.locator('[data-testid="generated-comment"][data-kind="abandoned"]');
  await expect(abandoned.getByTestId('generated-title')).toHaveText('KanbAI · Abandoned');
  await expect(abandoned.getByTestId('generated-text')).toHaveText('Duplicate of #2.');

  await page.goto('/backlog');
  await expect(backlogRow(page, EXPORT_TASK)).toBeVisible();
  await expect(backlogRow(page, ONBOARDING_TASK)).toHaveCount(0);
});

/** The cells of a meeting report row, by column header. */
async function reportValues(row: Locator): Promise<Record<string, string>> {
  const page = row.page();
  const headers = await page.getByTestId('report-column').allInnerTexts();
  const cells = await row.locator('td').allInnerTexts();
  return Object.fromEntries(
    headers.map((header, index) => [header.trim(), cells[index]?.trim() ?? '']),
  );
}

/** The values of a task card of the sprint view, by label. */
async function cardValues(card: Locator): Promise<Record<string, string>> {
  const values: Record<string, string> = {};
  for (const item of await card.locator('dl > div').all()) {
    const label = (await item.locator('dt').innerText()).trim();
    values[label] = (await item.locator('dd').innerText()).trim();
  }
  return values;
}

test.describe('time tracking', () => {
  test.use({ seed: TRACKED_SPRINT_SEED });

  test('corrects tracked task hours at closing and calculates effective hours in the closed report', async ({
    page,
  }) => {
    await openTask(page, EXPORT_TASK);
    const time = page.getByTestId('task-time');
    await expect(time.getByTestId('task-time-state')).toHaveText('Paused');
    await expect(time.getByTestId('task-time-total')).toHaveText('6h 00m');
    await expect(page.getByTestId('task-badges').getByTestId('badge-paused')).toBeVisible();

    await page.getByTestId('action-resume').click();
    await expect(time.getByTestId('task-time-state')).toHaveText('Tracking');
    await expect(page.getByTestId('badge-paused')).toHaveCount(0);
    await page.getByTestId('action-pause').click();
    await expect(time.getByTestId('task-time-state')).toHaveText('Paused');
    await expect(time.getByTestId('task-time-periods').locator('li')).toHaveCount(2);

    await page.goto('/sprints/close');
    const task = page.getByTestId('closing-task');
    await task.getByTestId('closing-done').fill('2');
    await task.getByTestId('closing-remaining').fill('1');
    const hours = task.getByTestId('closing-hours');
    await expect(hours).toHaveValue('6');
    await hours.fill('-4');
    await expect(hours).toHaveAttribute('aria-invalid', 'true');
    const close = page.getByTestId('confirm-trigger');
    await expect(close).toBeDisabled();
    await hours.fill('4');
    await expect(hours).not.toHaveAttribute('aria-invalid', 'true');
    await expect(close).toBeEnabled();
    await close.click();
    await page.getByRole('dialog').getByTestId('confirm-confirm').click();
    await expect(page).toHaveURL(/\/backlog$/);

    await page.goto('/reports/2/report');
    const report = page.getByTestId('report-time');
    await expect(report.getByTestId('report-time-source')).toContainText('when the sprint closed');
    const worked = report.getByTestId('report-time-worked');
    await expect(worked).toHaveValue('');
    await expect(report.getByTestId('report-time-user')).toHaveText(/@alice\s*4h 00m/);
    await worked.fill('3');
    await expect(report.getByTestId('report-time-group')).toHaveText(
      /acme\/api\s*feature-development\s*4h 00m\s*3h 00m/,
    );
    await page.reload();
    await expect(worked).toHaveValue('');
  });
});

test.describe('reviews', () => {
  test.use({ seed: REVIEWS_SEED });

  test('lists the pull requests waiting for my approval, and hides those with enough approvals', async ({
    page,
  }) => {
    await page.goto('/backlog');
    await page.getByTestId('nav-reviews').click();
    await expect(page.getByTestId('screen-title')).toHaveText('Reviews');

    const rows = page.getByTestId('review-row');
    await expect(rows).toHaveCount(2);
    await expect(rows.nth(0)).toHaveAttribute('data-ref', `${REPO}#11`);
    await expect(rows.nth(1)).toHaveAttribute('data-ref', `${REPO}#10`);
    await expect(rows.nth(0).getByTestId('review-approvals')).toHaveText('Enough approvals');
    await expect(rows.nth(1).getByTestId('review-link')).toHaveAttribute(
      'href',
      `https://${HOST}/${REPO}/pull/10`,
    );

    await page.getByTestId('reviews-hide-approved').check();
    await expect(page).toHaveURL(/\/reviews\?hideApproved=true$/);
    await expect(rows).toHaveCount(1);
    await expect(rows.nth(0)).toHaveAttribute('data-ref', `${REPO}#10`);

    await page.reload();
    await expect(page.getByTestId('reviews-hide-approved')).toBeChecked();
    await expect(rows).toHaveCount(1);
  });
});

test('on GitHub, the description editor links to the issue to add files there', async ({
  page,
}) => {
  await openTask(page, EXPORT_TASK);
  const content = page.getByTestId('task-content');
  await content.getByTestId('content-edit').click();
  await expect(content.getByTestId('markdown-attach')).toHaveCount(0);
  await expect(content.getByTestId('markdown-forge-link')).toHaveAttribute(
    'href',
    `https://${HOST}/${REPO}/issues/${String(EXPORT_TASK)}`,
  );
});

test.describe('on GitLab', () => {
  test.use({
    seed: { ...BACKLOG_SEED, forge: 'gitlab', host: 'gitlab.com' },
    forge: 'gitlab',
  });

  test('a file attached in the description editor is uploaded, linked and shown', async ({
    page,
  }) => {
    await openTask(page, EXPORT_TASK);
    const content = page.getByTestId('task-content');
    await content.getByTestId('content-edit').click();
    await content.getByTestId('markdown-file-input').setInputFiles({
      name: 'export mockup.png',
      mimeType: 'image/png',
      buffer: Buffer.from('png bytes'),
    });
    const input = content.getByTestId('markdown-input');
    await expect(input).toHaveValue(
      /^Accounting wants a monthly CSV export\.\n!\[export_mockup\]\(\/uploads\/\w+\/export_mockup\.png\)\n$/,
    );
    await content.getByTestId('content-save').click();

    const image = content.getByTestId('task-description').locator('img');
    // Where GitLab serves uploads: under the project id, not the project path (404).
    await expect(image).toHaveAttribute(
      'src',
      /^https:\/\/gitlab\.com\/-\/project\/\d+\/uploads\/\w+\/export_mockup\.png$/,
    );
    await expect(image).toHaveAttribute('alt', 'export_mockup');
  });
});

// On GitLab Premium, Start sets the issue's In progress status: the task stays In progress for
// KanbAI, read back from the forge, without the label.
test.describe('on a GitLab project with native statuses', () => {
  test.use({ seed: GITLAB_STATUSES_SPRINT_SEED, forge: 'gitlab' });

  test('a started task is In progress after a reload, by its status alone', async ({
    page,
    kanbai,
  }) => {
    await openTask(page, EXPORT_TASK);
    const status = page.getByTestId('task-status');
    await expect(status).toHaveText('To do');

    await page.getByTestId('action-start').click();
    await expect(status).toHaveText('In progress');

    // Whatever Start wrote, the label is gone: only the status can keep the task In progress.
    await kanbai.editLabels(EXPORT_TASK, 'alice', { remove: ['status:in-progress'] });
    await page.reload();
    await expect(status).toHaveText('In progress');
  });
});
