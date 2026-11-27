import { expect, test, type Page } from '@playwright/test'
import { ALICE, BOB, CAROL, PASSWORD, type Account } from '../e2e/support'

/**
 * Demo video of Kanbai: one browser page (one video), every section of the application, the
 * three accounts taking turns (logout / login). Run with `pwsh bin/demo.ps1`; the video lands in
 * frontend/demo-results/.
 */
const TEAM = 'Équipe Phoenix'
const TYPE = 'Fonctionnalité'
const PROJECT = 'Portail client'
const TASK_1 = 'Afficher le tableau de bord'
const TASK_2 = 'Exporter les factures en PDF'
const SPRINT = `Sprint 1 - ${TEAM}`

test.describe.configure({ mode: 'serial' })

let page: Page
let task1: number
let task2: number
let frame = 0

/** Banner shown on top of the page, so the video explains what it shows. */
async function caption(text: string, pause = 1500): Promise<void> {
  await page.evaluate((t) => {
    let el = document.getElementById('demo-caption')
    if (!el) {
      el = document.createElement('div')
      el.id = 'demo-caption'
      el.setAttribute('style', [
        'position:fixed', 'left:50%', 'bottom:24px', 'transform:translateX(-50%)', 'z-index:99999',
        'background:rgba(20,20,40,.88)', 'color:#fff', 'font:600 20px/1.3 system-ui,sans-serif',
        'padding:12px 22px', 'border-radius:10px', 'box-shadow:0 4px 18px rgba(0,0,0,.35)',
        'pointer-events:none', 'max-width:90vw', 'text-align:center',
      ].join(';'))
      document.body.appendChild(el)
    }
    el.textContent = t
  }, text)
  frame++
  await page.screenshot({ path: `demo-results/frames/${String(frame).padStart(2, "0")}.png` })
  console.log(`[${new Date().toISOString().slice(11, 19)}] ${String(frame).padStart(2, "0")} ${text}`)
  await page.waitForTimeout(pause)
}

async function login(account: Account): Promise<void> {
  if (await page.getByTestId('logout-button').isVisible().catch(() => false)) {
    await page.getByTestId('logout-button').click()
  }
  await page.goto('/login')
  await caption(`Connexion : ${account.name}`, 600)
  await page.getByTestId('login-email').pressSequentially(account.email, { delay: 25 })
  await page.getByTestId('login-password').fill(PASSWORD)
  await page.getByTestId('login-form').getByRole('button', { name: 'Se connecter' }).click()
  await expect(page.getByTestId('logout-button')).toBeVisible()
}

async function section(key: string, title: string): Promise<void> {
  await page.getByTestId(`nav-${key}`).click()
  await expect(page.getByTestId('section-title')).toHaveText(title)
}

async function selectTeam(): Promise<void> {
  await page.getByTestId('team-switcher').selectOption({ label: TEAM })
  await expect(page.getByTestId('selected-team')).toHaveText(TEAM)
}

function card(id: number) {
  return page.locator(`[data-testid="kanban-card"][data-task-id="${id}"]`)
}

async function cardMenu(id: number) {
  await card(id).getByTestId('kanban-card-menu-button').click()
  const menu = card(id).getByTestId('kanban-card-menu')
  await expect(menu).toBeVisible()
  return menu
}

async function createTask(title: string, points: string, description: string, dod: string): Promise<number> {
  await page.getByTestId('task-create-open').click()
  await page.getByTestId('task-create-title').pressSequentially(title, { delay: 20 })
  await page.getByTestId('project-autocomplete-input').pressSequentially('Portail', { delay: 40 })
  await page.getByTestId('project-suggestion').filter({ hasText: PROJECT }).click()
  await page.getByTestId('task-create-type').selectOption({ label: TYPE })
  await page.getByTestId('task-create-story-points').fill(points)
  const desc = page.getByTestId('task-create-description').locator('.ProseMirror')
  await desc.click()
  await page.getByTestId('task-create-description').getByTestId('rt-bold').click()
  await desc.pressSequentially('Objectif : ', { delay: 15 })
  await page.getByTestId('task-create-description').getByTestId('rt-bold').click()
  await desc.pressSequentially(description, { delay: 10 })
  const dodEditor = page.getByTestId('task-create-dod').locator('.ProseMirror')
  await dodEditor.click()
  await page.getByTestId('task-create-dod').getByTestId('rt-bullet-list').click()
  await dodEditor.pressSequentially(dod, { delay: 10 })
  await page.waitForTimeout(500)
  await page.getByTestId('task-create-submit').click()
  await expect(page.getByTestId('task-create-form')).toHaveCount(0)
  const row = page.getByTestId('backlog-task').filter({ hasText: title })
  await expect(row).toHaveCount(1)
  return Number(await row.getAttribute('data-task-id'))
}

test.beforeAll(async ({ browser }) => {
  const context = await browser.newContext({
    viewport: { width: 1440, height: 900 },
    recordVideo: { dir: 'demo-results/video', size: { width: 1440, height: 900 } },
  })
  page = await context.newPage()
})

test.afterAll(async () => {
  await page?.waitForTimeout(1500)
  await page?.context().close()
})

test('01. connexion et navigation', async () => {
  await page.goto('/backlog')
  await caption('Kanbai — gestion Kanban et sprints des équipes', 2500)
  await login(ALICE)
  await caption('Navigation principale : backlog, Kanban, sprints, équipes, référentiels, compte')
})

test('02. équipes et membres', async () => {
  await section('teams', 'Équipes')
  await caption('Créer une équipe')
  await page.getByTestId('team-create-name').pressSequentially(TEAM, { delay: 30 })
  await page.getByTestId('team-create-submit').click()
  const row = page.getByTestId('team-row').filter({ hasText: TEAM })
  await expect(row).toHaveCount(1)
  await row.getByTestId('team-open').click()
  await caption('Ajouter les membres')
  for (const member of [ALICE, BOB, CAROL]) {
    await page.getByTestId('team-member-candidates').selectOption({ label: member.name })
    await page.getByTestId('team-member-add').click()
    await expect(page.getByTestId('team-member').filter({ hasText: member.email })).toHaveCount(1)
  }
  await caption('Sélecteur d’équipe dans l’en-tête')
  await selectTeam()
})

test('03. types de tâches et règles par équipe', async () => {
  await section('task-types', 'Types')
  await caption('Types de tâches : création et association à l’équipe')
  await page.getByTestId('task-type-create-name').pressSequentially(TYPE, { delay: 30 })
  await page.getByTestId('task-type-create-submit').click()
  await expect(page.getByTestId('task-type-name').filter({ hasText: TYPE })).toHaveCount(1)
  await page.getByTestId('team-task-types-team').selectOption({ label: TEAM })
  await page.getByTestId('team-task-type-candidates').selectOption({ label: TYPE })
  await page.getByTestId('team-task-type-associate').click()
  const typeRow = page.getByTestId('team-task-type-row').filter({ hasText: TYPE })
  await expect(typeRow).toHaveCount(1)
  await caption('Règle : 2 approbations pour être « Prête pour le travail »')
  await typeRow.getByTestId('team-task-type-approvals').fill('2')
  await typeRow.getByTestId('team-task-type-save-rules').click()
  await expect(page.getByTestId('task-types-error')).toHaveCount(0)
})

test('04. projets et développeurs', async () => {
  await section('projects', 'Projets')
  await caption('Projets')
  await page.getByTestId('project-create-name').pressSequentially(PROJECT, { delay: 30 })
  await page.getByTestId('project-create-form').locator('button[type="submit"]').click()
  await expect(page.getByTestId('project-name').filter({ hasText: PROJECT })).toHaveCount(1)
  await section('developers', 'Développeurs')
  await expect(page.getByTestId('developer-row')).toHaveCount(3)
  await caption('Développeurs : liste, statut, désactivation / réactivation')
})

test('05. backlog : création de tâches avec éditeur riche', async () => {
  await section('backlog', 'Backlog')
  await expect(page.getByTestId('task-filter-group-project').getByText(PROJECT)).toBeAttached()
  await caption('Backlog : créer une tâche (titre, projet auto-complété, type, points, description riche, DoD)')
  task1 = await createTask(TASK_1, '3', 'une vue synthétique des indicateurs.', 'Graphiques affichés')
  task2 = await createTask(TASK_2, '2', 'télécharger chaque facture au format PDF.', 'PDF conforme')
  await caption('Une nouvelle tâche arrive en tête du backlog')
})

test('06. backlog : réordonnancement', async () => {
  await caption('Réordonner le backlog depuis le menu de la tâche')
  const row = page.locator(`[data-testid="backlog-task"][data-task-id="${task1}"]`)
  await row.getByTestId('backlog-task-menu-button').click()
  await page.getByTestId('backlog-move-top').click()
  await expect(page.getByTestId('backlog-task').first()).toHaveAttribute('data-task-id', String(task1))
  await page.waitForTimeout(800)
})

test('07. détail d’une tâche : édition et commentaire', async () => {
  await page.getByTestId('backlog-task').filter({ hasText: TASK_1 }).getByTestId('backlog-task-title').click()
  await expect(page.getByTestId('task-detail-title')).toHaveText(TASK_1)
  await caption('Détail : description, DoD, approbations, pièces jointes, historique')
  await page.getByTestId('action-edit').click()
  await caption('Modifier la tâche')
  await page.getByTestId('task-edit-title').fill(`${TASK_1} client`)
  await page.getByTestId('task-edit-save').click()
  await expect(page.getByTestId('task-detail-title')).toHaveText(`${TASK_1} client`)
  await caption('Commenter')
  const editor = page.getByTestId('comment-form').locator('.ProseMirror')
  await editor.click()
  await editor.pressSequentially('Maquette validée avec le métier.', { delay: 15 })
  await page.getByTestId('comment-form-submit').click()
  await expect(page.getByTestId('task-detail-comments')).toContainText('Maquette validée avec le métier.')
  await page.waitForTimeout(800)
})

test('08. approbations jusqu’à « Prête pour le travail »', async () => {
  await caption('Le créateur ne peut pas approuver sa propre tâche', 1500)
  await expect(page.getByTestId('action-approve')).toHaveCount(0)
  for (const account of [BOB, CAROL]) {
    await login(account)
    await selectTeam()
    for (const id of [task1, task2]) {
      await page.goto(`/tasks/${id}`)
      await caption(`${account.name} approuve la tâche`, 600)
      await page.getByTestId('action-approve').click()
      await expect(page.getByTestId('action-withdraw-approval')).toBeVisible()
    }
  }
  await expect(page.getByTestId('task-detail-ready')).toBeVisible()
  await caption('2 / 2 approbations : la tâche est « Prête pour le travail »')
})

test('09. démarrage du sprint', async () => {
  await login(ALICE)
  await page.goto('/backlog')
  await caption('Démarrer un sprint : équipe, sélection, préparation, validation')
  await page.getByTestId('sprint-start-open').click()
  await page.getByTestId('sprint-team-select').selectOption({ label: TEAM })
  const second = await page.getByTestId('backlog-task').nth(1).getAttribute('data-task-id')
  await page.getByTestId(`select-bound-${second}`).click()
  await page.waitForTimeout(800)
  await page.getByTestId('sprint-selection-continue').click()
  await expect(page.getByTestId(`planned-${task1}`)).toBeVisible()
  await caption('Story points prévus par tâche')
  await page.getByTestId(`planned-${task1}`).fill('3')
  await page.getByTestId(`planned-${task2}`).fill('2')
  await expect(page.getByTestId('sprint-planned-total')).toHaveText('Total prévu : 5')
  await page.getByTestId('sprint-preparation-continue').click()
  await expect(page.getByTestId(`start-item-${task1}`)).toBeVisible()
  await caption('Validation et confirmation')
  await page.getByTestId('sprint-start').click()
  await page.getByTestId('confirm-dialog').getByTestId('confirm-dialog-confirm').click()
  await expect(page.getByTestId('sprint-started-name')).toContainText(SPRINT)
  await page.waitForTimeout(1000)
})

test('10. Kanban : statuts et blocage', async () => {
  await section('kanban', 'Kanban')
  await expect(page.getByTestId('kanban-sprint')).toHaveText(SPRINT)
  await expect(page.getByTestId('task-filter-group-assignee').getByText(BOB.name)).toBeAttached()
  await caption('Kanban du sprint actif')
  await caption('Changer le statut depuis le menu de la carte (auto-assignation)')
  await (await cardMenu(task1)).getByTestId('kanban-menu-status-in_progress').click()
  await expect(page.locator('[data-testid="kanban-column"][data-status="in_progress"]').locator(`[data-task-id="${task1}"]`)).toBeVisible()
  await caption('Bloquer une tâche avec un commentaire obligatoire')
  await (await cardMenu(task2)).getByTestId('kanban-menu-block').click()
  const dialog = page.getByTestId('confirm-dialog')
  await dialog.getByTestId('task-block-comment').pressSequentially('En attente du modèle de facture.', { delay: 15 })
  await dialog.getByTestId('confirm-dialog-confirm').click()
  await expect(card(task2).getByTestId('kanban-card-blocked')).toBeVisible()
  await page.waitForTimeout(1000)
})

test('11. filtres combinables', async () => {
  await caption('Filtres combinables (projet, type, assigné, statut…)')
  await page.getByTestId('task-filter-toggle-status').click()
  await page.getByTestId('task-filter-status-in_progress').click()
  await expect(page.getByTestId('kanban-card')).toHaveCount(1)
  await caption('Un menu par filtre : le bouton affiche la valeur choisie')
  await page.keyboard.press('Escape')
  await page.waitForTimeout(1200)
  await page.getByTestId('task-filter-reset').click()
  await expect(page.getByTestId('kanban-card')).toHaveCount(2)
})

test('12. déblocage et fin des tâches', async () => {
  await login(BOB)
  await page.goto('/kanban')
  await caption('Bob débloque la tâche et s’y assigne')
  await (await cardMenu(task2)).getByTestId('kanban-menu-unblock').click()
  await page.getByTestId('unblock-dialog').getByTestId('unblock-choice-self').click()
  await expect(card(task2).getByTestId('kanban-card-blocked')).toHaveCount(0)
  await caption('Les tâches passent à « Terminé »')
  await (await cardMenu(task2)).getByTestId('kanban-menu-status-in_progress').click()
  await expect(page.locator('[data-testid="kanban-column"][data-status="in_progress"]').locator(`[data-task-id="${task2}"]`)).toBeVisible()
  await (await cardMenu(task2)).getByTestId('kanban-menu-status-done').click()
  await expect(page.locator('[data-testid="kanban-column"][data-status="done"]').locator(`[data-task-id="${task2}"]`)).toBeVisible()
  await page.waitForTimeout(1000)
})

test('13. clôture du sprint', async () => {
  await login(ALICE)
  await page.goto('/backlog')
  await caption('Clôturer le sprint : points réalisés et restants par tâche')
  await page.getByTestId('sprint-close-open').click()
  await expect(page.getByTestId('view-sprint-closing').locator('h1')).toContainText(SPRINT)
  await page.getByTestId(`closing-done-${task1}`).fill('1')
  await page.getByTestId(`closing-remaining-${task1}`).fill('2')
  await page.getByTestId(`closing-done-${task2}`).fill('2')
  await page.getByTestId(`closing-remaining-${task2}`).fill('0')
  const comment = page.getByTestId(`closing-comment-${task1}`)
  // Moving points between done and remaining is a modification: the server asks for a comment.
  await expect(comment).toBeVisible()
  await caption('Toute modification des story points impose un commentaire')
  await comment.pressSequentially('Graphiques restants au prochain sprint.', { delay: 10 })
  await expect(page.getByTestId(`closing-violation-${task1}`)).toHaveCount(0)
  // The server accepts the entries: the final closing is enabled.
  await expect(page.getByTestId('sprint-close-final')).toBeEnabled()
  await expect(page.getByTestId('sprint-closing-error')).toHaveCount(0)
  await page.getByTestId('sprint-close-final').click()
  await page.getByTestId('confirm-dialog').getByTestId('confirm-dialog-confirm').click()
  await expect(page.getByTestId('sprint-closed')).toContainText(SPRINT)
  await caption('Sprint clôturé')
})

test('14. sprints clôturés et réunion manager', async () => {
  await section('closed-sprints', 'Sprints clôturés')
  const row = page.locator('[data-testid^="closed-sprint-row-"]').filter({ hasText: SPRINT })
  await expect(row).toHaveCount(1)
  await expect(page.getByTestId('task-filter-group-team').getByText(TEAM)).toBeAttached()
  await expect(page.getByTestId('task-filter-group-project').getByText(PROJECT)).toBeAttached()
  await caption('Sprints clôturés : consultation')
  await row.locator('[data-testid^="closed-sprint-open-"]').click()
  await expect(page.getByTestId('closed-sprint-name')).toHaveText(SPRINT)
  await page.waitForTimeout(1500)
  await section('closed-sprints', 'Sprints clôturés')
  await page.locator('[data-testid^="closed-sprint-row-"]').filter({ hasText: SPRINT }).locator('[data-testid^="closed-sprint-meeting-"]').click()
  await expect(page.getByTestId('meeting-report-name')).toHaveText(SPRINT)
  await caption('Rapport de réunion manager')
  await page.goto(`/tasks/${task1}`)
  await expect(page.getByTestId('task-history')).toBeVisible()
  await page.getByTestId('task-history').scrollIntoViewIfNeeded()
  await caption('Historique de la tâche à travers les sprints')
})

test('15. paramètres du compte et invitation', async () => {
  await section('account', 'Paramètres du compte')
  await expect(page.getByTestId('account-name')).toHaveValue(ALICE.name)
  await expect(page.getByTestId('account-email')).toHaveValue(ALICE.email)
  await expect(page.getByTestId('account-mcp-token')).not.toHaveValue('')
  await caption('Paramètres du compte : nom, avatar, jeton MCP pour les agents IA')
  await section('invite', 'Inviter un développeur')
  await caption('Inviter un développeur par e-mail')
  await page.getByTestId('invitation-email-input').pressSequentially('dave@e2e.test', { delay: 25 })
  await page.getByTestId('invitation-form').locator('button[type="submit"]').click()
  await expect(page.getByTestId('invitation-success')).toBeVisible()
  await caption('Fin de la démonstration', 2500)
})
