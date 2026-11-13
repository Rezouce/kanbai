import { describe, expect, it } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import TaskDetail from './TaskDetail.vue'

/**
 * TASK 086: the task detail renders the description, the DoD and the comments as rich text
 * (read only, same capabilities as the editor: formatting, lists, quotes, code, images and
 * files), instead of their plain text. The DoD is shown in the task detail (it is never shown
 * on a Kanban card nor in the manager meeting report).
 *
 * Same data-testid contract as TaskDetail.spec.ts (TASK 070): task-detail-description,
 * task-detail-dod, task-detail-comment-<id>. Images and files resolve to
 * /api/attachments/{attachmentId}. Nothing in the detail is editable.
 */

type Doc = Record<string, unknown>

const text = (value: string, marks?: Doc[]): Doc => (marks ? { type: 'text', text: value, marks } : { type: 'text', text: value })
const paragraph = (...content: Doc[]): Doc => ({ type: 'paragraph', content })
const doc = (...content: Doc[]): Doc => ({ type: 'doc', content })

const alice = { id: 1, name: 'Alice', avatar: null }

const richDescription = doc(
  { type: 'heading', attrs: { level: 2 }, content: [text('Context')] },
  paragraph(text('Users '), text('cannot', [{ type: 'bold' }]), text(' log in')),
  { type: 'bulletList', content: [{ type: 'listItem', content: [paragraph(text('Chrome'))] }] },
  { type: 'image', attrs: { attachmentId: 12, alt: 'Login error', title: null } },
)

const richDod = doc(
  { type: 'orderedList', attrs: { start: 1, type: null }, content: [{ type: 'listItem', content: [paragraph(text('Login works', [{ type: 'italic' }]))] }] },
  { type: 'blockquote', content: [paragraph(text('As in production'))] },
  { type: 'codeBlock', attrs: { language: null }, content: [text('GET /login -> 200')] },
  { type: 'image', attrs: { attachmentId: 13, alt: null, title: null } },
  { type: 'attachment', attrs: { attachmentId: 14, name: 'checklist.pdf' } },
)

const detail = (overrides: Record<string, unknown> = {}) => ({
  id: 7,
  title: 'Detail task',
  description: richDescription,
  dod: richDod,
  project: { id: 3, name: 'Kanbai project' },
  team: { id: 4, name: 'Core team' },
  type: { id: 5, name: 'Feature' },
  storyPoints: 5,
  status: 'todo',
  backlogPosition: 0,
  blocked: false,
  readyForWork: false,
  approvalCount: 0,
  requiredApprovals: 2,
  creator: alice,
  assignees: [],
  createdAt: '2026-10-01T08:00:00.000+00:00',
  updatedAt: '2026-10-02T08:00:00.000+00:00',
  approvals: [],
  comments: [],
  attachments: [],
  blockages: [],
  actions: { edit: true, statusTargets: [], assign: false, approve: false, withdrawApproval: false, block: false, unblock: false, changeTeam: false, delete: false, attachments: true },
  ...overrides,
})

const history = () => ({ task: { id: 7, title: 'Detail task' }, archive: null, sprints: [], blockages: [] })

async function mountDetail(overrides: Record<string, unknown> = {}) {
  const wrapper = mount(TaskDetail, { props: { detail: detail(overrides) as never, history: history() as never } })
  await flushPromises()
  return wrapper
}

describe('TaskDetail: rich content', () => {
  it('renders the description with its formatting and its images', async () => {
    const wrapper = await mountDetail()
    const description = wrapper.get('[data-testid="task-detail-description"]')

    expect(description.get('h2').text()).toBe('Context')
    expect(description.get('strong').text()).toBe('cannot')
    expect(description.get('ul li').text()).toBe('Chrome')
    expect(description.get('img').attributes('src')).toBe('/api/attachments/12')
    expect(description.get('img').attributes('alt')).toBe('Login error')
  })

  it('renders the DoD with its formatting, its images and its files', async () => {
    const wrapper = await mountDetail()
    const dod = wrapper.get('[data-testid="task-detail-dod"]')

    expect(dod.get('ol li em').text()).toBe('Login works')
    expect(dod.get('blockquote').text()).toBe('As in production')
    expect(dod.get('pre code').text()).toBe('GET /login -> 200')
    expect(dod.get('img').attributes('src')).toBe('/api/attachments/13')
    const file = dod.get('a.rt-attachment')
    expect(file.attributes('href')).toBe('/api/attachments/14')
    expect(file.text()).toBe('checklist.pdf')
  })

  it('renders rich comments', async () => {
    const wrapper = await mountDetail({
      comments: [
        {
          id: 21,
          author: alice,
          content: doc(paragraph(text('See '), text('this', [{ type: 'bold' }])), { type: 'image', attrs: { attachmentId: 31, alt: null, title: null } }),
          attachments: [],
          sprintOccurrence: null,
          createdAt: '2026-10-01T09:00:00.000+00:00',
          updatedAt: '2026-10-01T09:00:00.000+00:00',
        },
      ],
    })
    const comment = wrapper.get('[data-testid="task-detail-comment-21"]')

    expect(comment.text()).toContain('Alice')
    expect(comment.get('strong').text()).toBe('this')
    expect(comment.get('img').attributes('src')).toBe('/api/attachments/31')
  })

  it('is read only', async () => {
    const wrapper = await mountDetail()

    expect(wrapper.find('[data-testid="task-detail-description"] [contenteditable="true"], [data-testid="task-detail-dod"] [contenteditable="true"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="task-detail-description"] [data-testid="rt-bold"], [data-testid="task-detail-dod"] [data-testid="rt-bold"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="task-detail-description"] [data-testid="rt-image"], [data-testid="task-detail-dod"] [data-testid="rt-image"]').exists()).toBe(false)
  })

  it('does not inject HTML found in the text', async () => {
    const wrapper = await mountDetail({ description: doc(paragraph(text('<img src=x onerror="alert(1)">'))) })
    const description = wrapper.get('[data-testid="task-detail-description"]')

    expect(description.find('img').exists()).toBe(false)
    expect(description.text()).toContain('<img src=x onerror="alert(1)">')
  })

  it('renders an empty description and DoD without failing', async () => {
    const wrapper = await mountDetail({ description: null, dod: null })

    expect(wrapper.get('[data-testid="task-detail-description"]').text()).toBe('')
    expect(wrapper.get('[data-testid="task-detail-dod"]').text()).toBe('')
  })
})
