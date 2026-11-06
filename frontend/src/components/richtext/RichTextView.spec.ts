import { describe, expect, it, vi } from 'vitest'
import { mount } from '@vue/test-utils'
import RichTextView from './RichTextView.vue'

/**
 * TASK 086: RichTextView.vue, read-only rendering of a rich text document (task description,
 * DoD, comments), with the same capabilities as RichTextEditor (same TipTap schema, see
 * extensions.ts and the backend whitelist of RichTextValidator).
 *
 * - Props: content (TipTap JSON document, or null = nothing), resolveAttachmentUrl?
 *   ((attachmentId: number) => string, default `/api/attachments/${id}`).
 * - Rendered synchronously on mount (no editor instance needed), never through v-html of
 *   user text: text is always text.
 * - Mapping: paragraph <p>, heading <hN>, bold <strong>, italic <em>, underline <u>,
 *   strike <s>, code <code>, link <a href target="_blank" rel contains "noopener"> (only for
 *   http, https and mailto URLs: any other href is rendered as plain text), bulletList <ul>,
 *   orderedList <ol> (start kept), listItem <li>, blockquote <blockquote>, codeBlock
 *   <pre><code>, hardBreak <br>, horizontalRule <hr>, image <img src=resolved> (alt kept),
 *   attachment <a class="rt-attachment" href=resolved download> with the file name.
 * - Unknown nodes or marks are not rendered as HTML (their text, if any, may be shown).
 */

type Doc = Record<string, unknown>

const text = (value: string, marks?: Doc[]): Doc => (marks ? { type: 'text', text: value, marks } : { type: 'text', text: value })
const paragraph = (...content: Doc[]): Doc => ({ type: 'paragraph', content })
const doc = (...content: Doc[]): Doc => ({ type: 'doc', content })

function view(content: Doc | null, props: Record<string, unknown> = {}) {
  return mount(RichTextView, { props: { content, ...props } as never })
}

describe('RichTextView', () => {
  it('renders nothing for a null document', () => {
    const wrapper = view(null)

    expect(wrapper.text()).toBe('')
    expect(wrapper.find('p').exists()).toBe(false)
  })

  it('renders paragraphs, headings and marks synchronously', () => {
    const wrapper = view(
      doc(
        { type: 'heading', attrs: { level: 2 }, content: [text('Context')] },
        { type: 'heading', attrs: { level: 3 }, content: [text('Details')] },
        paragraph(
          text('bold', [{ type: 'bold' }]),
          text(' '),
          text('italic', [{ type: 'italic' }]),
          text(' '),
          text('under', [{ type: 'underline' }]),
          text(' '),
          text('struck', [{ type: 'strike' }]),
          text(' '),
          text('call()', [{ type: 'code' }]),
          text(' '),
          text('both', [{ type: 'bold' }, { type: 'italic' }]),
        ),
      ),
    )

    expect(wrapper.get('h2').text()).toBe('Context')
    expect(wrapper.get('h3').text()).toBe('Details')
    const strongs = wrapper.findAll('strong').map((node) => node.text())
    expect(strongs).toContain('bold')
    expect(wrapper.findAll('em').map((node) => node.text())).toContain('italic')
    expect(wrapper.get('u').text()).toBe('under')
    expect(wrapper.get('s').text()).toBe('struck')
    expect(wrapper.get('p code').text()).toBe('call()')
    const both = wrapper.findAll('strong em, em strong')
    expect(both.map((node) => node.text())).toContain('both')
  })

  it('renders safe links and drops unsafe ones', () => {
    const wrapper = view(
      doc(
        paragraph(
          text('ticket', [{ type: 'link', attrs: { href: 'https://tracker.example.com/42' } }]),
          text(' '),
          text('mail', [{ type: 'link', attrs: { href: 'mailto:team@example.com' } }]),
          text(' '),
          text('evil', [{ type: 'link', attrs: { href: 'javascript:alert(1)' } }]),
        ),
      ),
    )

    const links = wrapper.findAll('a')
    const ticket = links.find((link) => link.text() === 'ticket')
    expect(ticket?.attributes('href')).toBe('https://tracker.example.com/42')
    expect(ticket?.attributes('rel')).toContain('noopener')
    expect(links.find((link) => link.text() === 'mail')?.attributes('href')).toBe('mailto:team@example.com')
    expect(links.some((link) => (link.attributes('href') ?? '').toLowerCase().startsWith('javascript'))).toBe(false)
    expect(wrapper.text()).toContain('evil')
  })

  it('renders lists, quotes, code blocks, line breaks and rules', () => {
    const wrapper = view(
      doc(
        { type: 'bulletList', content: [{ type: 'listItem', content: [paragraph(text('Chrome'))] }, { type: 'listItem', content: [paragraph(text('Firefox'))] }] },
        { type: 'orderedList', attrs: { start: 3, type: null }, content: [{ type: 'listItem', content: [paragraph(text('Third'))] }] },
        { type: 'blockquote', content: [paragraph(text('It worked yesterday.'))] },
        { type: 'codeBlock', attrs: { language: null }, content: [text('line 1\n  line 2')] },
        paragraph(text('before'), { type: 'hardBreak' }, text('after')),
        { type: 'horizontalRule' },
      ),
    )

    expect(wrapper.findAll('ul > li').map((item) => item.text())).toEqual(['Chrome', 'Firefox'])
    expect(wrapper.get('ol').attributes('start')).toBe('3')
    expect(wrapper.get('ol > li').text()).toBe('Third')
    expect(wrapper.get('blockquote').text()).toBe('It worked yesterday.')
    expect(wrapper.get('pre code').element.textContent).toBe('line 1\n  line 2')
    expect(wrapper.find('p br').exists()).toBe(true)
    expect(wrapper.find('hr').exists()).toBe(true)
  })

  it('renders images and files with the resolved attachment URL', () => {
    const resolveAttachmentUrl = vi.fn((id: number) => `/files/${id}`)
    const wrapper = view(
      doc(
        { type: 'image', attrs: { attachmentId: 12, alt: 'Login error', title: null } },
        { type: 'attachment', attrs: { attachmentId: 13, name: 'trace.txt' } },
      ),
      { resolveAttachmentUrl },
    )

    const image = wrapper.get('img')
    expect(image.attributes('src')).toBe('/files/12')
    expect(image.attributes('alt')).toBe('Login error')
    const file = wrapper.get('a.rt-attachment')
    expect(file.attributes('href')).toBe('/files/13')
    expect(file.attributes('download')).toBeDefined()
    expect(file.text()).toBe('trace.txt')
    expect(resolveAttachmentUrl).toHaveBeenCalledWith(12)
    expect(resolveAttachmentUrl).toHaveBeenCalledWith(13)
  })

  it('resolves attachments to /api/attachments/{id} by default', () => {
    const wrapper = view(doc({ type: 'image', attrs: { attachmentId: 12 } }, { type: 'attachment', attrs: { attachmentId: 13, name: 'a.txt' } }))

    expect(wrapper.get('img').attributes('src')).toBe('/api/attachments/12')
    expect(wrapper.get('a.rt-attachment').attributes('href')).toBe('/api/attachments/13')
  })

  it('never injects HTML found in text', () => {
    const wrapper = view(doc(paragraph(text('<img src=x onerror="alert(1)"><script>alert(2)</script>'))))

    expect(wrapper.find('img').exists()).toBe(false)
    expect(wrapper.find('script').exists()).toBe(false)
    expect(wrapper.text()).toContain('<img src=x onerror="alert(1)">')
  })

  it('does not render unknown nodes as HTML', () => {
    const wrapper = view(doc({ type: 'iframe', attrs: { src: 'https://evil.example.com' } }, paragraph(text('kept'))))

    expect(wrapper.find('iframe').exists()).toBe(false)
    expect(wrapper.text()).toContain('kept')
  })

  it('follows content changes', async () => {
    const wrapper = view(doc(paragraph(text('Before'))))

    await wrapper.setProps({ content: doc(paragraph(text('After'))) })

    expect(wrapper.text()).toBe('After')
  })
})
