import { afterEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, type DOMWrapper, type VueWrapper } from '@vue/test-utils'
import { nextTick } from 'vue'
import { mountApp } from '../testing/mountApp'
import { installAccountBackend, type FakeTeam } from '../testing/fakeAccountBackend'
import { backlogTask } from '../testing/fakeTaskCreationBackend'
import { installBacklogBackend } from '../testing/fakeBacklogBackend'
import { installSprintStartBackend } from '../testing/fakeSprintStartBackend'
import { installSprintClosingBackend, type FakeActiveSprint } from '../testing/fakeSprintClosingBackend'

/** The view on screen: the backlog, or the sprint closing page it leads to. */
const SHOWN_VIEW = '[data-testid="view-backlog"], [data-testid="view-sprint-closing"]'

/**
 * TASK 145: the comment field of the sprint closing follows the server rule
 * (App\Domain\Sprint\SprintClosingRule, TASK 053 and 123): at an unchanged total, a move between
 * done and remaining story points (compared with the planned story points of the occurrence) is a
 * modification too, so the comment field `closing-comment-{id}` is shown and the comment is sent.
 * The fake backend (fakeSprintClosingBackend.ts) applies the same rule. No raw violation code of
 * the server is shown to the user (`sprint-closing-violations`).
 */

const ALPHA: FakeTeam = { id: 1, name: 'Équipe Alpha', archived: false }

/**
 * 501 in progress, 5 planned, initial total 5; 502 Done, 3 planned, initial total 5 (partially
 * planned).
 */
function activeSprint(): FakeActiveSprint {
  return {
    id: 40,
    number: 6,
    name: 'Sprint 6 - Équipe Alpha',
    startedAt: '2026-10-27T08:00:00.000+00:00',
    items: [
      {
        task: backlogTask(501, ALPHA, { title: 'Login page', status: 'in_progress', storyPoints: 5, inActiveSprint: true, readyForWork: true }),
        plannedStoryPoints: 5,
        initialTotalStoryPoints: 5,
        addedAfterStart: false,
      },
      {
        task: backlogTask(502, ALPHA, { title: 'Signup page', status: 'done', storyPoints: 5, inActiveSprint: true, readyForWork: true }),
        plannedStoryPoints: 3,
        initialTotalStoryPoints: 5,
        addedAfterStart: false,
      },
    ],
  }
}

function setup() {
  installAccountBackend({ selectedTeamId: ALPHA.id, teams: [ALPHA] })
  const sprint = activeSprint()
  const backlogs = { [ALPHA.id]: sprint.items.map((item, index) => ({ ...item.task, backlogPosition: index * 10 })) }
  installBacklogBackend({ teams: [ALPHA], backlogs })
  installSprintStartBackend({
    teams: [ALPHA],
    teamOptions: [{ id: ALPHA.id, name: ALPHA.name, member: true, hasActiveSprint: true }],
    backlogs,
  })
  return installSprintClosingBackend({ teams: [ALPHA], activeSprints: { [ALPHA.id]: sprint } })
}

const mounted: VueWrapper[] = []

afterEach(() => {
  while (mounted.length > 0) {
    mounted.pop()!.unmount()
  }
  vi.unstubAllGlobals()
})

async function settle(): Promise<void> {
  await flushPromises()
  await nextTick()
  await flushPromises()
}

function view(wrapper: VueWrapper): DOMWrapper<Element> {
  return wrapper.find(SHOWN_VIEW)
}

function byTestId(wrapper: VueWrapper, testId: string): DOMWrapper<Element> {
  return view(wrapper).find(`[data-testid="${testId}"]`)
}

async function click(wrapper: VueWrapper, testId: string): Promise<void> {
  const button = byTestId(wrapper, testId)
  expect(button.exists(), `${testId} should be shown`).toBe(true)
  await button.trigger('click')
  await settle()
}

async function enter(wrapper: VueWrapper, taskId: number, done: string, remaining: string): Promise<void> {
  await byTestId(wrapper, `closing-done-${taskId}`).setValue(done)
  await byTestId(wrapper, `closing-remaining-${taskId}`).setValue(remaining)
  await settle()
}

async function openClosing(): Promise<VueWrapper> {
  const { wrapper } = await mountApp('/backlog')
  mounted.push(wrapper)
  await settle()
  await click(wrapper, 'sprint-close-open')
  return wrapper
}

function validations(calls: { method: string; url: string; body?: unknown }[]) {
  return calls.filter((call) => call.method === 'POST' && call.url.endsWith(`/api/teams/${ALPHA.id}/active-sprint/closing-validation`))
}

const RAW_CODES = [
  'done_story_points_required',
  'invalid_done_story_points',
  'remaining_story_points_required',
  'remaining_story_points_not_positive',
  'remaining_story_points_not_zero',
  'comment_required',
]

describe('BacklogView: comment of the sprint closing aligned on the server rule (TASK 145)', () => {
  it('asks for a comment when done and remaining move at an unchanged total, and the check then succeeds', async () => {
    const { calls } = setup()
    const wrapper = await openClosing()

    // 5 planned, total 5: 3 done + 2 remaining keeps the total but moves story points.
    await enter(wrapper, 501, '3', '2')

    expect(byTestId(wrapper, 'closing-comment-501').exists()).toBe(true)

    await byTestId(wrapper, 'closing-comment-501').setValue('Partly done')
    // 502 (Done, 3 planned, total 5) needs a comment whatever is entered.
    await enter(wrapper, 502, '5', '0')
    await byTestId(wrapper, 'closing-comment-502').setValue('All done')
    await settle()

    const checks = validations(calls)
    // TASK 175: every edit is checked by the server; the last check is the one of the displayed entries.
    expect(checks.length).toBeGreaterThan(0)
    expect((checks.at(-1)!.body as { tasks: unknown[] }).tasks[0]).toEqual({
      taskId: 501,
      doneStoryPoints: 3,
      remainingStoryPoints: 2,
      comment: 'Partly done',
    })
    expect(byTestId(wrapper, 'sprint-closing-violations').exists()).toBe(false)
    expect(byTestId(wrapper, 'sprint-close-final').attributes('disabled')).toBeUndefined()
  })

  it('asks for a comment for a Done task partially planned whose done story points cover the total', async () => {
    setup()
    const wrapper = await openClosing()

    // 3 planned, total 5: 5 done + 0 remaining.
    await enter(wrapper, 502, '5', '0')

    expect(byTestId(wrapper, 'closing-comment-502').exists()).toBe(true)
    expect(
      view(wrapper)
        .findAll('[data-testid="closing-violation-502"]')
        .map((violation) => violation.attributes('data-violation')),
    ).toEqual(['comment_required'])
  })

  it('has the fake backend refuse the same move without comment, as SprintClosingRule does', async () => {
    setup()
    const response = await fetch(`/api/teams/${ALPHA.id}/active-sprint/closing-validation`, {
      method: 'POST',
      body: JSON.stringify({
        tasks: [
          { taskId: 501, doneStoryPoints: 3, remainingStoryPoints: 2, comment: null },
          { taskId: 502, doneStoryPoints: 3, remainingStoryPoints: 0, comment: null },
        ],
      }),
    })
    const body = (await response.json()) as { canClose: boolean; items: { storyPointsModified: boolean; violations: string[] }[] }

    expect(body.canClose).toBe(false)
    expect(body.items[0].storyPointsModified).toBe(true)
    expect(body.items[0].violations).toEqual(['comment_required'])
    // 502 Done, 3 planned, total 5: 3 done + 0 remaining is a modification of the total.
    expect(body.items[1].storyPointsModified).toBe(true)

    const unchanged = await fetch(`/api/teams/${ALPHA.id}/active-sprint/closing-validation`, {
      method: 'POST',
      body: JSON.stringify({
        tasks: [
          { taskId: 501, doneStoryPoints: 5, remainingStoryPoints: null, comment: null },
          { taskId: 502, doneStoryPoints: 5, remainingStoryPoints: 0, comment: 'All done' },
        ],
      }),
    })
    const unchangedBody = (await unchanged.json()) as { items: { storyPointsModified: boolean; violations: string[] }[] }
    // 501: the planned 5 done, nothing remaining: no modification (only the remaining is refused).
    expect(unchangedBody.items[0].storyPointsModified).toBe(false)
    expect(unchangedBody.items[0].violations).toEqual(['remaining_story_points_required'])
    // 502: 5 done instead of the 3 planned at total 5, commented.
    expect(unchangedBody.items[1].storyPointsModified).toBe(true)
    expect(unchangedBody.items[1].violations).toEqual([])
  })

  it('shows the violations of the server in French, never their raw code', async () => {
    setup()
    const fake = globalThis.fetch
    vi.stubGlobal(
      'fetch',
      vi.fn(async (input: RequestInfo | URL, init?: RequestInit) => {
        const url = typeof input === 'string' ? input : input instanceof URL ? input.pathname : input.url
        if (url.endsWith('/active-sprint/closing-validation')) {
          const answered = await fake(input, init)
          const body = (await answered.json()) as { items: { violations: string[] }[] }
          body.items[0].violations = [...RAW_CODES]
          return { ok: true, status: 200, json: async () => ({ ...body, canClose: false }), text: async () => JSON.stringify(body) } as unknown as Response
        }
        return fake(input, init)
      }),
    )
    const wrapper = await openClosing()
    await enter(wrapper, 501, '5', '0.5')
    await byTestId(wrapper, 'closing-comment-501').setValue('Bigger')
    await enter(wrapper, 502, '5', '0')
    await byTestId(wrapper, 'closing-comment-502').setValue('All done')
    await settle()

    // TASK 175: each edit is checked by the server; its violations are shown on the item, in French,
    // and the final closing stays disabled.
    const shown = view(wrapper).findAll('[data-testid="closing-violation-501"]')
    expect(shown.map((violation) => violation.attributes('data-violation'))).toEqual(RAW_CODES)
    const text = shown.map((violation) => violation.text()).join('\n')
    for (const code of RAW_CODES) {
      expect(text).not.toContain(code)
    }
    expect(text).toMatch(/commentaire/i)
    expect(byTestId(wrapper, 'sprint-close-final').attributes('disabled')).toBeDefined()
    expect(view(wrapper).text()).toContain('Complétez ou corrigez les champs surlignés pour terminer le sprint.')
  })
})
