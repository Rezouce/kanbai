import { mergeAttributes, Node, type Extensions } from '@tiptap/vue-3'
import StarterKit from '@tiptap/starter-kit'
import Image, { type ImageOptions } from '@tiptap/extension-image'
import Link from '@tiptap/extension-link'
import Underline from '@tiptap/extension-underline'

/**
 * TipTap extensions matching the backend whitelist (App\Service\RichText\RichTextValidator,
 * docs/architecture.md "Rich text"): nothing else can enter a document.
 */

export type AttachmentUrlResolver = (attachmentId: number) => string

/** Same rule as the backend: http(s) URL with a host, or mailto (case-insensitive, trimmed). */
const SAFE_LINK = /^(?:https?:\/\/[^\s/?#]+|mailto:\S)/i

export function isSafeLink(url: string): boolean {
  return SAFE_LINK.test(url.trim())
}

function parseAttachmentId(element: HTMLElement): number | null {
  const id = Number(element.getAttribute('data-attachment-id'))
  return Number.isInteger(id) && id > 0 ? id : null
}

const attachmentIdAttribute = {
  default: null,
  parseHTML: parseAttachmentId,
  renderHTML: (attributes: Record<string, unknown>) =>
    attributes.attachmentId == null ? {} : { 'data-attachment-id': String(attributes.attachmentId) },
}

interface ResolverOptions {
  resolveUrl: AttachmentUrlResolver
}

/**
 * Image node referencing an attachment: {type: 'image', attrs: {attachmentId, alt, title}}.
 * No `src` attribute is stored: it is computed with resolveUrl when rendering. Only images
 * carrying an attachment id can be parsed (pasted external images are dropped).
 */
export const AttachmentImage = Image.extend<ImageOptions & ResolverOptions>({
  addOptions() {
    return {
      ...(this.parent?.() as ImageOptions),
      resolveUrl: (id: number) => `/api/attachments/${id}`,
    }
  },

  addAttributes() {
    return {
      attachmentId: attachmentIdAttribute,
      alt: { default: null },
      title: { default: null },
    }
  },

  parseHTML() {
    return [{ tag: 'img[data-attachment-id]' }]
  },

  renderHTML({ node, HTMLAttributes }) {
    const id = node.attrs.attachmentId as number | null
    const src = id == null ? '' : this.options.resolveUrl(id)
    return ['img', mergeAttributes(this.options.HTMLAttributes, HTMLAttributes, { src })]
  },
})

/**
 * File node referencing an attachment: {type: 'attachment', attrs: {attachmentId, name}},
 * rendered as a download link.
 */
export const AttachmentFile = Node.create<ResolverOptions>({
  name: 'attachment',
  group: 'block',
  atom: true,
  draggable: true,

  addOptions() {
    return { resolveUrl: (id: number) => `/api/attachments/${id}` }
  },

  addAttributes() {
    return {
      attachmentId: attachmentIdAttribute,
      name: {
        default: null,
        parseHTML: (element: HTMLElement) => element.textContent,
        renderHTML: () => ({}),
      },
    }
  },

  parseHTML() {
    return [{ tag: 'a[data-attachment-node][data-attachment-id]' }]
  },

  renderHTML({ node, HTMLAttributes }) {
    const id = node.attrs.attachmentId as number | null
    const name = (node.attrs.name as string | null) ?? 'Attachment'
    return [
      'a',
      mergeAttributes(HTMLAttributes, {
        'data-attachment-node': '',
        href: id == null ? '' : this.options.resolveUrl(id),
        download: name,
        class: 'rt-attachment',
      }),
      name,
    ]
  },
})

export function richTextExtensions(resolveUrl: AttachmentUrlResolver): Extensions {
  return [
    StarterKit.configure({
      // Configured below with the backend rules.
      link: false,
      underline: false,
      // Would append paragraphs to stored documents on its own.
      trailingNode: false,
    }),
    Underline,
    Link.configure({
      openOnClick: false,
      autolink: true,
      defaultProtocol: 'https',
      isAllowedUri: (url) => isSafeLink(url),
      shouldAutoLink: (url) => isSafeLink(url),
    }),
    AttachmentImage.configure({ resolveUrl }),
    AttachmentFile.configure({ resolveUrl }),
  ]
}
