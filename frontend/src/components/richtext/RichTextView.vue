<script lang="ts">
/**
 * Read-only rendering of a TipTap document (description, DoD, comments), with the same schema as
 * RichTextEditor (see extensions.ts). Rendered with Vue render functions: text is always text,
 * nothing goes through v-html. Unknown nodes and marks are never rendered as HTML.
 */
import { defineComponent, h, type PropType, type VNode, type VNodeChild } from 'vue'
import { isSafeLink, type AttachmentUrlResolver } from './extensions'

interface JsonNode {
  type?: unknown
  text?: unknown
  attrs?: Record<string, unknown>
  marks?: Array<{ type?: unknown; attrs?: Record<string, unknown> }>
  content?: unknown
}

function renderChildren(node: JsonNode, resolve: AttachmentUrlResolver): VNodeChild[] {
  return Array.isArray(node.content) ? node.content.map((child) => renderNode(child as JsonNode, resolve)) : []
}

function applyMarks(node: JsonNode, inner: VNodeChild): VNodeChild {
  let result: VNodeChild = inner
  for (const mark of node.marks ?? []) {
    switch (mark?.type) {
      case 'bold':
        result = h('strong', [result])
        break
      case 'italic':
        result = h('em', [result])
        break
      case 'underline':
        result = h('u', [result])
        break
      case 'strike':
        result = h('s', [result])
        break
      case 'code':
        result = h('code', [result])
        break
      case 'link': {
        const href = mark.attrs?.href
        if (typeof href === 'string' && isSafeLink(href)) {
          result = h('a', { href, target: '_blank', rel: 'noopener noreferrer nofollow' }, [result])
        }
        break
      }
    }
  }
  return result
}

function attachmentId(node: JsonNode): number | null {
  const id = Number(node.attrs?.attachmentId)
  return Number.isInteger(id) && id > 0 ? id : null
}

function renderNode(node: JsonNode, resolve: AttachmentUrlResolver): VNodeChild {
  if (node === null || typeof node !== 'object') {
    return null
  }
  if (typeof node.text === 'string') {
    return applyMarks(node, node.text)
  }
  switch (node.type) {
    case 'paragraph':
      return h('p', renderChildren(node, resolve))
    case 'heading': {
      const level = Number(node.attrs?.level)
      return h(`h${level >= 1 && level <= 6 ? level : 2}`, renderChildren(node, resolve))
    }
    case 'bulletList':
      return h('ul', renderChildren(node, resolve))
    case 'orderedList': {
      const start = Number(node.attrs?.start)
      return h('ol', Number.isInteger(start) && start !== 1 ? { start } : {}, renderChildren(node, resolve))
    }
    case 'listItem':
      return h('li', renderChildren(node, resolve))
    case 'blockquote':
      return h('blockquote', renderChildren(node, resolve))
    case 'codeBlock':
      return h('pre', [h('code', renderChildren(node, resolve))])
    case 'hardBreak':
      return h('br')
    case 'horizontalRule':
      return h('hr')
    case 'image': {
      const id = attachmentId(node)
      if (id === null) {
        return null
      }
      const alt = node.attrs?.alt
      const title = node.attrs?.title
      return h('img', {
        src: resolve(id),
        alt: typeof alt === 'string' ? alt : undefined,
        title: typeof title === 'string' ? title : undefined,
      })
    }
    case 'attachment': {
      const id = attachmentId(node)
      if (id === null) {
        return null
      }
      const name = typeof node.attrs?.name === 'string' && node.attrs.name !== '' ? node.attrs.name : 'Attachment'
      return h('a', { class: 'rt-attachment', href: resolve(id), download: name }, [name])
    }
    case 'doc':
    default:
      // Unknown node: no element of its own, only its children (text stays text).
      return renderChildren(node, resolve)
  }
}

export default defineComponent({
  name: 'RichTextView',
  props: {
    content: { type: Object as PropType<Record<string, unknown> | null>, default: null },
    resolveAttachmentUrl: {
      type: Function as PropType<AttachmentUrlResolver>,
      default: (attachmentId: number) => `/api/attachments/${attachmentId}`,
    },
  },
  setup(props) {
    return (): VNode => {
      const children = props.content ? renderChildren(props.content as JsonNode, props.resolveAttachmentUrl) : []
      return h('div', { class: 'rich-text-view' }, children)
    }
  },
})
</script>

<style scoped>
.rich-text-view :deep(img) {
  max-width: 100%;
}

.rich-text-view :deep(pre) {
  overflow-x: auto;
}
</style>
