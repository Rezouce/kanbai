import { expect, test, type Page } from '@playwright/test'
import { ALICE, BOB, CAROL, loginAs, openSection, selectTeam } from './support'

/**
 * TASK 190: the main journeys of Kanbai, on the real backend, one after the other (each one
 * starts from the state left by the previous one). Run with `npm run e2e`.
 */
const TEAM = 'Alpha E2E'
const TYPE = 'Feature E2E'
const PROJECT = 'Projet E2E'
const TASK = 'Afficher le tableau de bord'
const SPRINT = `Sprint 1 - ${TEAM}`

test.describe.configure({ mode: 'serial' })

let alice: Page
let bob: Page
let carol: Page
let taskId: number

test.beforeAll(async ({ browser }) => {
  alice = await loginAs(browser, ALICE)
  bob = await loginAs(browser, BOB)
  carol = await loginAs(browser, CAROL)
})

test.afterAll(async () => {
  for (const page of [alice, bob, carol]) {
    await page?.context().close()
  }
})

function kanbanCard(page: Page) {
  return page.locator(`[data-testid="kanban-card"][data-task-id="${taskId}"]`)
}

/** Opens the « ⋯ » menu of the task card; its actions come from GET /api/tasks/{id}. */
async function openCardMenu(page: Page) {
  await kanbanCard(page).getByTestId('kanban-card-menu-button').click()
  const menu = kanbanCard(page).getByTestId('kanban-card-menu')
  await expect(menu).toBeVisible()
  return menu
}

test('1. équipe, membres, type, projet et tâche (autocomplétion du projet)', async () => {
  // Team and members.
  await openSection(alice, 'teams', 'Équipes')
  await alice.getByTestId('team-create-name').fill(TEAM)
  await alice.getByTestId('team-create-submit').click()
  const teamRow = alice.getByTestId('team-row').filter({ hasText: TEAM })
  await expect(teamRow).toHaveCount(1)
  await teamRow.getByTestId('team-open').click()
  await expect(alice.getByTestId('team-detail-name')).toHaveText(`Équipe ${TEAM}`)
  // The creator of a team is not made a member: she adds herself like the others.
  await expect(alice.getByTestId('team-member')).toHaveCount(0)
  for (const member of [ALICE, BOB, CAROL]) {
    await alice.getByTestId('team-member-candidates').selectOption({ label: member.name })
    await alice.getByTestId('team-member-add').click()
    await expect(alice.getByTestId('team-member').filter({ hasText: member.email })).toHaveCount(1)
  }
  await expect(alice.getByTestId('team-member')).toHaveCount(3)

  // The header team switcher follows team changes made in the same tab (TASK 189, point 2): no reload for alice.
  // Bob and Carol were opened before the team existed (no server push): a reload stays legitimate for them.
  await selectTeam(alice, TEAM)
  for (const page of [bob, carol]) {
    await page.reload()
    await selectTeam(page, TEAM)
  }

  // Task type, associated with the team with 2 required approvals.
  await openSection(alice, 'task-types', 'Types')
  await alice.getByTestId('task-type-create-name').fill(TYPE)
  await alice.getByTestId('task-type-create-submit').click()
  await expect(alice.getByTestId('task-type-name').filter({ hasText: TYPE })).toHaveCount(1)
  await alice.getByTestId('team-task-types-team').selectOption({ label: TEAM })
  await alice.getByTestId('team-task-type-candidates').selectOption({ label: TYPE })
  await alice.getByTestId('team-task-type-associate').click()
  const typeRow = alice.getByTestId('team-task-type-row').filter({ hasText: TYPE })
  await expect(typeRow).toHaveCount(1)
  await typeRow.getByTestId('team-task-type-approvals').fill('2')
  await typeRow.getByTestId('team-task-type-save-rules').click()
  await expect(alice.getByTestId('task-types-error')).toHaveCount(0)

  // Project.
  await openSection(alice, 'projects', 'Projets')
  await alice.getByTestId('project-create-name').fill(PROJECT)
  await alice.getByTestId('project-create-form').locator('button[type="submit"]').click()
  await expect(alice.getByTestId('project-name').filter({ hasText: PROJECT })).toHaveCount(1)

  // Task, the project being picked from the autocompletion.
  await openSection(alice, 'backlog', 'Backlog')
  await alice.getByTestId('task-create-open').click()
  await alice.getByTestId('task-create-title').fill(TASK)
  await alice.getByTestId('project-autocomplete-input').pressSequentially('Projet E')
  await alice.getByTestId('project-suggestion').filter({ hasText: PROJECT }).click()
  await expect(alice.getByTestId('project-autocomplete-input')).toHaveValue(PROJECT)
  await expect(alice.getByTestId('project-new-hint')).toHaveCount(0)
  await expect(alice.getByTestId('task-create-team')).toHaveValue(/\d+/)
  await alice.getByTestId('task-create-type').selectOption({ label: TYPE })
  await alice.getByTestId('task-create-story-points').fill('3')
  await alice.getByTestId('task-create-submit').click()
  await expect(alice.getByTestId('task-create-form')).toHaveCount(0)

  const row = alice.getByTestId('backlog-task').filter({ hasText: TASK })
  await expect(row).toHaveCount(1)
  await expect(row.getByTestId('backlog-task-project')).toHaveText(PROJECT)
  await expect(row.getByTestId('backlog-task-type')).toHaveText(TYPE)
  await expect(row.getByTestId('backlog-task-ready')).toHaveCount(0)
  taskId = Number(await row.getAttribute('data-task-id'))
  expect(taskId).toBeGreaterThan(0)
})

test('2. deux approbations par deux autres comptes, jusqu’à « Ready for work »', async () => {
  // The creator cannot approve her own task.
  await alice.goto(`/tasks/${taskId}`)
  await expect(alice.getByTestId('task-detail-title')).toHaveText(TASK)
  await expect(alice.getByTestId('task-detail-approval-count')).toHaveText('0 / 2')
  await expect(alice.getByTestId('action-approve')).toHaveCount(0)

  await bob.goto(`/tasks/${taskId}`)
  await bob.getByTestId('action-approve').click()
  await expect(bob.getByTestId('task-detail-approval-count')).toHaveText('1 / 2')
  await expect(bob.getByTestId('task-detail-ready')).toHaveCount(0)

  await carol.goto(`/tasks/${taskId}`)
  await carol.getByTestId('action-approve').click()
  await expect(carol.getByTestId('task-detail-approval-count')).toHaveText('2 / 2')
  await expect(carol.getByTestId('task-detail-ready')).toBeVisible()

  await alice.goto('/backlog')
  const row = alice.locator(`[data-testid="backlog-task"][data-task-id="${taskId}"]`)
  await expect(row.getByTestId('backlog-task-ready')).toHaveText('Prête pour le travail')
})

test('3. démarrage de sprint : sélection, préparation, validation, confirmation', async () => {
  await alice.goto('/backlog')
  await alice.getByTestId('sprint-start-open').click()
  await alice.getByTestId('sprint-team-select').selectOption({ label: TEAM })

  // Selection: the clicked task bounds the selection (server side).
  // The row center may fall on a disabled arrow button (layout): use the explicit button (TASK 187).
  await alice.getByTestId(`select-bound-${taskId}`).click()
  await expect(alice.getByTestId(`sprint-task-${taskId}`)).toHaveAttribute('data-selected', 'true')
  await alice.getByTestId('sprint-selection-continue').click()

  // Preparation: planned story points.
  await expect(alice.getByTestId(`estimated-${taskId}`)).toContainText('3')
  await alice.getByTestId(`planned-${taskId}`).fill('3')
  await expect(alice.getByTestId('sprint-planned-total')).toHaveText('Total prévu : 3')
  await expect(alice.getByTestId(`planned-error-${taskId}`)).toHaveCount(0)
  await alice.getByTestId('sprint-preparation-continue').click()

  // Validation, then confirmation.
  await expect(alice.getByTestId(`start-item-${taskId}`)).toBeVisible()
  await expect(alice.getByTestId(`start-excluded-${taskId}`)).toHaveCount(0)
  await alice.getByTestId('sprint-start').click()
  const dialog = alice.getByTestId('confirm-dialog')
  await expect(dialog).toBeVisible()
  await dialog.getByTestId('confirm-dialog-confirm').click()
  await expect(alice.getByTestId('sprint-started-name')).toContainText(SPRINT)
  await expect(alice.getByTestId('sprint-start-panel')).toHaveCount(0)

  await openSection(alice, 'kanban', 'Kanban')
  await expect(alice.getByTestId('kanban-sprint')).toHaveText(SPRINT)
  await expect(alice.locator('[data-testid="kanban-column"][data-status="todo"]').getByTestId('kanban-card')).toHaveCount(1)
})

test('4. changement de statut depuis le menu d’une carte Kanban', async () => {
  await alice.goto('/kanban')
  const menu = await openCardMenu(alice)
  await menu.getByTestId('kanban-menu-status-in_progress').click()

  const inProgress = alice.locator('[data-testid="kanban-column"][data-status="in_progress"]')
  await expect(inProgress.locator(`[data-task-id="${taskId}"]`)).toBeVisible()
  await expect(alice.getByTestId('kanban-card-error')).toHaveCount(0)
})

test('5. blocage avec commentaire, puis déblocage avec « M’assigner »', async () => {
  // Alice blocks the task from the card menu, with the mandatory comment.
  await alice.goto('/kanban')
  const menu = await openCardMenu(alice)
  await menu.getByTestId('kanban-menu-block').click()
  const dialog = alice.getByTestId('confirm-dialog')
  await expect(dialog).toBeVisible()
  await expect(dialog.getByTestId('confirm-dialog-confirm')).toBeDisabled()
  await dialog.getByTestId('task-block-comment').fill('En attente de la maquette.')
  await dialog.getByTestId('confirm-dialog-confirm').click()
  await expect(kanbanCard(alice).getByTestId('kanban-card-blocked')).toBeVisible()

  // Bob, not assigned, unblocks it and assigns himself.
  await bob.goto('/kanban')
  await expect(kanbanCard(bob).getByTestId('kanban-card-blocked')).toBeVisible()
  await expect(kanbanCard(bob).getByTestId('kanban-card-assignee').filter({ hasText: BOB.name })).toHaveCount(0)
  const bobMenu = await openCardMenu(bob)
  await bobMenu.getByTestId('kanban-menu-unblock').click()
  const unblock = bob.getByTestId('unblock-dialog')
  await expect(unblock).toBeVisible()
  await unblock.getByTestId('unblock-choice-self').click()
  await expect(unblock).toHaveCount(0)
  await expect(kanbanCard(bob).getByTestId('kanban-card-blocked')).toHaveCount(0)
  await expect(kanbanCard(bob).getByTestId('kanban-card-assignee').filter({ hasText: BOB.name })).toHaveCount(1)

  // The blockage is in the history of the task, with its comment, and is closed.
  await bob.goto(`/tasks/${taskId}`)
  const blockages = bob.getByTestId('task-detail-blockages')
  await expect(blockages).toContainText('En attente de la maquette.')
  await expect(blockages.locator('[data-testid^="task-detail-blockage-unblocked-"]')).toHaveCount(1)
})

test('6. clôture : points, commentaire exigé, vérification, confirmation, sprint clôturé', async () => {
  // The task is done (from the Kanban, by its assignee).
  await bob.goto('/kanban')
  const menu = await openCardMenu(bob)
  await menu.getByTestId('kanban-menu-status-done').click()
  const done = bob.locator('[data-testid="kanban-column"][data-status="done"]')
  await expect(done.locator(`[data-task-id="${taskId}"]`)).toBeVisible()

  await alice.goto('/backlog')
  await alice.getByTestId('sprint-close-open').click()
  // The closing is a page of its own, no longer part of the backlog.
  await expect(alice).toHaveURL(/\/teams\/\d+\/sprint-closing$/)
  await expect(alice.getByTestId('view-sprint-closing').locator('h1')).toContainText(SPRINT)
  await expect(alice.getByTestId(`closing-initial-${taskId}`)).toHaveText('3')

  // 2 done instead of the 3 planned: the story points are modified, a comment is required.
  await alice.getByTestId(`closing-done-${taskId}`).fill('2')
  await alice.getByTestId(`closing-remaining-${taskId}`).fill('0')
  const comment = alice.getByTestId(`closing-comment-${taskId}`)
  await expect(comment).toBeVisible()
  await expect(alice.getByTestId(`closing-revised-${taskId}`)).toHaveText('2')

  // Without comment: the server check reports the violation, the check cannot be asked for.
  await expect(alice.getByTestId(`closing-violation-${taskId}`)).toContainText('commentaire est obligatoire')
  await expect(alice.getByTestId('sprint-closing-submit')).toBeDisabled()
  await expect(alice.getByTestId('sprint-close-final')).toHaveCount(0)

  // With the comment: the check passes and offers the final closing.
  await comment.fill('Moins complexe que prévu.')
  await expect(alice.getByTestId(`closing-violation-${taskId}`)).toHaveCount(0)
  await alice.getByTestId('sprint-closing-submit').click()
  await expect(alice.getByTestId('sprint-closing-error')).toHaveCount(0)
  await alice.getByTestId('sprint-close-final').click()
  const dialog = alice.getByTestId('confirm-dialog')
  await expect(dialog).toBeVisible()
  await dialog.getByTestId('confirm-dialog-confirm').click()
  await expect(alice.getByTestId('sprint-closed')).toContainText(SPRINT)
  await expect(alice.getByTestId('sprint-close-open')).toHaveCount(0)

  // The sprint is listed in « Sprints clôturés » and can be consulted.
  await openSection(alice, 'closed-sprints', 'Sprints clôturés')
  const closedRow = alice.locator('[data-testid^="closed-sprint-row-"]').filter({ hasText: SPRINT })
  await expect(closedRow).toHaveCount(1)
  await closedRow.locator('[data-testid^="closed-sprint-open-"]').click()
  await expect(alice.getByTestId('closed-sprint-name')).toHaveText(SPRINT)
  await expect(alice.getByTestId(`item-done-${taskId}`)).toContainText('2')
  await expect(alice.getByTestId(`item-closing-comment-${taskId}`)).toContainText('Moins complexe que prévu.')
})
