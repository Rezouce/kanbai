import { afterEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount, type VueWrapper } from '@vue/test-utils'
import { nextTick } from 'vue'
import RichTextEditor from './RichTextEditor.vue'

/**
 * TASK 027: RichTextEditor.vue, the TipTap editor used for the task description and DoD (and
 * later comments).
 *
 * - Props: modelValue (TipTap JSON document or null = empty), editable (default true),
 *   resolveAttachmentUrl ((attachmentId: number) => string, used to display image nodes).
 * - Emits update:modelValue with the TipTap JSON document on every change, null when the
 *   document is empty.
 * - Renders content without injecting HTML; image nodes {type: 'image', attrs: {attachmentId}}
 *   render <img src="resolveAttachmentUrl(attachmentId)">.
 * - Editable mode: toolbar buttons data-testid rt-bold, rt-italic, rt-bullet-list,
 *   rt-ordered-list, rt-heading. Read-only mode: no toolbar, contenteditable="false".
 * - Exposes the TipTap Editor instance as `editor` (defineExpose({ editor })).
 * - Follows external modelValue changes.
 */

type Doc = Record<string, unknown>

interface ExposedEditor {
  commands: {
    insertContent: (content: unknown) => boolean
    clearContent: (emitUpdate?: boolean) => boolean
  }
}

const mounted: VueWrapper[] = []

async function mountEditor(props: Record<string, unknown>): Promise<VueWrapper> {
  // eslint-disable-next-line @typescript-eslint/no-explicit-any
  const wrapper = mount(RichTextEditor, { props: props as any, attachTo: document.body }) as unknown as VueWrapper
  mounted.push(wrapper)
  await flushPromises()
  await nextTick()
  return wrapper
}

function editorOf(wrapper: VueWrapper): ExposedEditor {
  const editor = (wrapper.vm as unknown as { editor: ExposedEditor | undefined }).editor
  expect(editor).toBeTruthy()
  return editor as ExposedEditor
}

function contentElement(wrapper: VueWrapper) {
  // TipTap always renders its editable root with the ProseMirror class.
  return wrapper.get('.ProseMirror')
}

function lastEmitted(wrapper: VueWrapper): unknown {
  const events = wrapper.emitted('update:modelValue')
  expect(events).toBeTruthy()
  const all = events as unknown[][]
  return all[all.length - 1][0]
}

const paragraph = (text: string): Doc => ({ type: 'paragraph', content: [{ type: 'text', text }] })

describe('RichTextEditor', () => {
  afterEach(() => {
    while (mounted.length > 0) {
      mounted.pop()?.unmount()
    }
  })

  it('renders existing rich content', async () => {
    const wrapper = await mountEditor({
      modelValue: {
        type: 'doc',
        content: [
          { type: 'heading', attrs: { level: 2 }, content: [{ type: 'text', text: 'Context' }] },
          {
            type: 'paragraph',
            content: [
              { type: 'text', text: 'Users ' },
              { type: 'text', text: 'cannot', marks: [{ type: 'bold' }] },
              { type: 'text', text: ' log in', marks: [{ type: 'italic' }] },
            ],
          },
          { type: 'bulletList', content: [{ type: 'listItem', content: [paragraph('Chrome')] }] },
        ],
      },
    })

    const content = contentElement(wrapper)
    expect(content.get('h2').text()).toBe('Context')
    expect(content.get('strong').text()).toBe('cannot')
    expect(content.get('em').element.textContent).toBe(' log in')
    expect(content.get('ul li').text()).toBe('Chrome')
  })

  it('does not inject HTML found in text', async () => {
    const wrapper = await mountEditor({
      modelValue: { type: 'doc', content: [paragraph('<img src=x onerror="alert(1)">')] },
    })

    const content = contentElement(wrapper)
    expect(content.find('img').exists()).toBe(false)
    expect(content.text()).toContain('<img src=x onerror="alert(1)">')
  })

  it('renders an empty editor for a null value', async () => {
    const wrapper = await mountEditor({ modelValue: null })

    expect(contentElement(wrapper).text()).toBe('')
  })

  it('is editable with a toolbar by default', async () => {
    const wrapper = await mountEditor({ modelValue: { type: 'doc', content: [paragraph('Hello')] } })

    expect(contentElement(wrapper).attributes('contenteditable')).toBe('true')
    for (const testId of ['rt-bold', 'rt-italic', 'rt-bullet-list', 'rt-ordered-list', 'rt-heading']) {
      expect(wrapper.find(`[data-testid="${testId}"]`).exists()).toBe(true)
    }
  })

  it('is read-only without a toolbar when not editable', async () => {
    const wrapper = await mountEditor({ modelValue: { type: 'doc', content: [paragraph('Hello')] }, editable: false })

    expect(contentElement(wrapper).attributes('contenteditable')).toBe('false')
    expect(contentElement(wrapper).text()).toBe('Hello')
    for (const testId of ['rt-bold', 'rt-italic', 'rt-bullet-list', 'rt-ordered-list', 'rt-heading']) {
      expect(wrapper.find(`[data-testid="${testId}"]`).exists()).toBe(false)
    }
  })

  it('renders image nodes with the resolved attachment URL', async () => {
    const resolveAttachmentUrl = vi.fn((id: number) => `/api/attachments/${id}/content`)

    const wrapper = await mountEditor({
      modelValue: {
        type: 'doc',
        content: [paragraph('Screenshot:'), { type: 'image', attrs: { attachmentId: 12 } }],
      },
      editable: false,
      resolveAttachmentUrl,
    })

    expect(resolveAttachmentUrl).toHaveBeenCalledWith(12)
    expect(contentElement(wrapper).get('img').attributes('src')).toBe('/api/attachments/12/content')
  })

  it('emits the TipTap JSON document when the content changes', async () => {
    const wrapper = await mountEditor({ modelValue: null })

    editorOf(wrapper).commands.insertContent('Hello')
    await nextTick()

    expect(lastEmitted(wrapper)).toMatchObject({
      type: 'doc',
      content: [{ type: 'paragraph', content: [{ type: 'text', text: 'Hello' }] }],
    })
  })

  it('keeps image nodes as attachment references in the emitted JSON', async () => {
    const wrapper = await mountEditor({
      modelValue: { type: 'doc', content: [{ type: 'image', attrs: { attachmentId: 12 } }, paragraph('Hello')] },
      resolveAttachmentUrl: (id: number) => `/api/attachments/${id}/content`,
    })

    editorOf(wrapper).commands.insertContent(' world')
    await nextTick()

    const emitted = lastEmitted(wrapper) as { type: string; content: Doc[] }
    expect(emitted.type).toBe('doc')
    const image = emitted.content.find((node) => node.type === 'image') as { attrs: Record<string, unknown> } | undefined
    expect(image).toBeDefined()
    expect(image?.attrs.attachmentId).toBe(12)
  })

  it('emits null when the document becomes empty', async () => {
    const wrapper = await mountEditor({ modelValue: { type: 'doc', content: [paragraph('Hello')] } })

    editorOf(wrapper).commands.clearContent(true)
    await nextTick()

    expect(lastEmitted(wrapper)).toBeNull()
  })

  it('follows external value changes', async () => {
    const wrapper = await mountEditor({ modelValue: { type: 'doc', content: [paragraph('Before')] } })

    await wrapper.setProps({ modelValue: { type: 'doc', content: [paragraph('After')] } })
    await flushPromises()

    expect(contentElement(wrapper).text()).toBe('After')
  })
})
