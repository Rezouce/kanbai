<script setup lang="ts">
/**
 * TipTap editor for rich text fields (task description and DoD, later comments).
 *
 * - v-model: the TipTap JSON document, null = empty (an empty document is emitted as null);
 *   external changes of modelValue replace the content without emitting.
 * - Content is rendered by ProseMirror from the JSON, never injected as HTML.
 * - Images / files are attachment references ({type: 'image' | 'attachment', attrs:
 *   {attachmentId}}), displayed with resolveAttachmentUrl. Insert one with
 *   editor.chain().focus().insertContent({type: 'image', attrs: {attachmentId}}).run().
 * - Upload modes for the image / file buttons: taskId (task attachment), resolveTaskId (creation
 *   form, draft task) or uploadAttachment (comments: a callback that uploads the file wherever
 *   it belongs and resolves with the Attachment, or null when nothing can be uploaded). With
 *   uploadAttachment the editor asks the anonymization confirmation itself, once per file,
 *   before calling it (a refusal sends nothing and shows no error).
 * - The TipTap Editor instance is exposed as `editor`.
 */
import { onBeforeUnmount, ref, watch } from 'vue'
import { EditorContent, useEditor, type Editor } from '@tiptap/vue-3'
import { NodeSelection, Selection } from '@tiptap/pm/state'
import { isSafeLink, richTextExtensions, type AttachmentUrlResolver } from './extensions'
import type { RichTextDocument } from '@/api/tasks'
import {
  ANONYMIZATION_MESSAGE,
  AnonymizationRefusedError,
  uploadTaskAttachment,
  type AnonymizationConfirm,
  type Attachment,
  type TaskAttachmentContext,
} from '@/api/attachments'

const props = withDefaults(
  defineProps<{
    modelValue: RichTextDocument | null
    editable?: boolean
    resolveAttachmentUrl?: AttachmentUrlResolver
    /** Task owning the uploaded attachments; without it nor resolveTaskId, no image / file button. */
    taskId?: number | null
    /**
     * Creation form: called when a file is added while there is no taskId, after the
     * anonymization confirmation. Creates the draft task and resolves with its id, or with null
     * when it cannot be created yet (nothing is uploaded, no error of its own).
     */
    resolveTaskId?: () => Promise<number | null>
    /** Comments: uploads the (already confirmed) file and resolves with the attachment, or null. */
    uploadAttachment?: (file: File) => Promise<Attachment | null>
    attachmentContext?: Extract<TaskAttachmentContext, 'description' | 'dod'>
    confirmAnonymization?: AnonymizationConfirm
  }>(),
  {
    editable: true,
    resolveAttachmentUrl: (attachmentId: number) => `/api/attachments/${attachmentId}`,
    taskId: null,
    resolveTaskId: undefined,
    uploadAttachment: undefined,
    attachmentContext: 'description',
    confirmAnonymization: (message: string) => window.confirm(message),
  },
)

const emit = defineEmits<{
  'update:modelValue': [value: RichTextDocument | null]
  'attachment-added': [attachment: Attachment]
}>()

const imageInput = ref<HTMLInputElement | null>(null)
const fileInput = ref<HTMLInputElement | null>(null)
const uploadError = ref<string | null>(null)

/**
 * ProseMirror starts with the cursor at the start of the document, which is a node selection
 * when the document starts with an image: a programmatic insertion would replace the image.
 * Content is inserted at the end instead, until the user places the cursor.
 */
function moveCursorToEnd(current: Pick<Editor, 'view' | 'state'>): void {
  current.view.dispatch(current.state.tr.setSelection(Selection.atEnd(current.state.doc)))
}

const editor = useEditor({
  content: props.modelValue,
  editable: props.editable,
  // Read at render time, so a new resolver prop applies to the next render.
  extensions: richTextExtensions((attachmentId) => props.resolveAttachmentUrl(attachmentId)),
  onCreate: ({ editor: current }) => moveCursorToEnd(current),
  onUpdate: ({ editor: current }) => {
    emit('update:modelValue', current.isEmpty ? null : (current.getJSON() as RichTextDocument))
  },
})

watch(
  () => props.modelValue,
  (value) => {
    const current = editor.value
    if (!current) {
      return
    }
    if (value === null ? current.isEmpty : JSON.stringify(value) === JSON.stringify(current.getJSON())) {
      return
    }
    current.commands.setContent(value, { emitUpdate: false })
    moveCursorToEnd(current)
  },
)

watch(
  () => props.editable,
  (editable) => editor.value?.setEditable(editable, false),
)

onBeforeUnmount(() => editor.value?.destroy())

function toggleLink(): void {
  const current = editor.value
  if (!current) {
    return
  }
  if (current.isActive('link')) {
    current.chain().focus().unsetLink().run()
    return
  }
  const url = window.prompt('Link URL (http, https or mailto)')?.trim()
  if (!url) {
    return
  }
  if (!isSafeLink(url)) {
    window.alert('Only http, https and mailto links are allowed.')
    return
  }
  current.chain().focus().extendMarkRange('link').setLink({ href: url }).run()
}

async function uploadFile(file: File): Promise<Attachment | null> {
  if (props.uploadAttachment) {
    // Comments: confirm first (a refusal sends nothing), then upload through the callback.
    if (!(await props.confirmAnonymization(ANONYMIZATION_MESSAGE))) {
      throw new AnonymizationRefusedError()
    }
    return props.uploadAttachment(file)
  }
  let taskId = props.taskId
  let confirm = props.confirmAnonymization
  if (taskId === null || taskId === undefined) {
    // Creation form: confirm first (a refusal creates no draft), then get the draft.
    if (!(await props.confirmAnonymization(ANONYMIZATION_MESSAGE))) {
      throw new AnonymizationRefusedError()
    }
    confirm = () => true
    taskId = await props.resolveTaskId!()
    if (taskId === null || taskId === undefined) {
      return null
    }
  }
  return uploadTaskAttachment(taskId, file, { context: props.attachmentContext, confirm })
}

async function onFileChosen(event: Event, kind: 'image' | 'attachment'): Promise<void> {
  const input = event.target as HTMLInputElement
  const file = input.files?.[0]
  const hasTask = props.taskId !== null && props.taskId !== undefined
  if (!file || (!hasTask && !props.resolveTaskId && !props.uploadAttachment)) {
    return
  }
  uploadError.value = null
  try {
    const attachment = await uploadFile(file)
    if (!attachment) {
      return
    }
    const content =
      kind === 'image'
        ? { type: 'image', attrs: { attachmentId: attachment.id } }
        : { type: 'attachment', attrs: { attachmentId: attachment.id, name: attachment.originalName } }
    const current = editor.value
    if (current) {
      // After an image / file insertion the selection is that node (NodeSelection): inserting
      // over it would replace it, so the next one goes right after it.
      const selection = current.state.selection
      if (selection instanceof NodeSelection) {
        current.chain().focus().insertContentAt(selection.to, content).run()
      } else {
        current.chain().focus().insertContent(content).run()
      }
    }
    emit('attachment-added', attachment)
  } catch (error) {
    if (!(error instanceof AnonymizationRefusedError)) {
      uploadError.value = error instanceof Error ? error.message : 'Upload failed.'
    }
  } finally {
    // Lets the same file be chosen again.
    try {
      input.value = ''
    } catch {
      // Some environments refuse to reset a file input.
    }
  }
}

defineExpose({ editor })
</script>

<template>
  <div class="rich-text" :class="{ 'rich-text--readonly': !editable }">
    <div v-if="editable && editor" class="rich-text__toolbar" role="toolbar">
      <button type="button" data-testid="rt-bold" title="Gras" :class="{ active: editor.isActive('bold') }" @click="editor.chain().focus().toggleBold().run()"><b>B</b></button>
      <button type="button" data-testid="rt-italic" title="Italique" :class="{ active: editor.isActive('italic') }" @click="editor.chain().focus().toggleItalic().run()"><i>I</i></button>
      <button type="button" data-testid="rt-underline" title="Souligné" :class="{ active: editor.isActive('underline') }" @click="editor.chain().focus().toggleUnderline().run()"><u>U</u></button>
      <button type="button" data-testid="rt-strike" title="Barré" :class="{ active: editor.isActive('strike') }" @click="editor.chain().focus().toggleStrike().run()"><s>S</s></button>
      <button type="button" data-testid="rt-code" title="Code en ligne" :class="{ active: editor.isActive('code') }" @click="editor.chain().focus().toggleCode().run()">&lt;/&gt;</button>
      <button type="button" data-testid="rt-link" title="Lien" :class="{ active: editor.isActive('link') }" @click="toggleLink">Lien</button>
      <button type="button" data-testid="rt-heading" title="Titre" :class="{ active: editor.isActive('heading', { level: 2 }) }" @click="editor.chain().focus().toggleHeading({ level: 2 }).run()">H2</button>
      <button type="button" data-testid="rt-heading-3" title="Sous-titre" :class="{ active: editor.isActive('heading', { level: 3 }) }" @click="editor.chain().focus().toggleHeading({ level: 3 }).run()">H3</button>
      <button type="button" data-testid="rt-bullet-list" title="Liste à puces" :class="{ active: editor.isActive('bulletList') }" @click="editor.chain().focus().toggleBulletList().run()">• Liste</button>
      <button type="button" data-testid="rt-ordered-list" title="Liste numérotée" :class="{ active: editor.isActive('orderedList') }" @click="editor.chain().focus().toggleOrderedList().run()">1. Liste</button>
      <button type="button" data-testid="rt-blockquote" title="Citation" :class="{ active: editor.isActive('blockquote') }" @click="editor.chain().focus().toggleBlockquote().run()">“ ”</button>
      <button type="button" data-testid="rt-code-block" title="Bloc de code" :class="{ active: editor.isActive('codeBlock') }" @click="editor.chain().focus().toggleCodeBlock().run()">{ }</button>
      <button type="button" data-testid="rt-horizontal-rule" title="Ligne horizontale" @click="editor.chain().focus().setHorizontalRule().run()">―</button>
      <template v-if="(taskId !== null && taskId !== undefined) || resolveTaskId || uploadAttachment">
        <button type="button" data-testid="rt-image" title="Insérer une image" @click="imageInput?.click()">Image</button>
        <button type="button" data-testid="rt-file" title="Joindre un fichier" @click="fileInput?.click()">Fichier</button>
        <input ref="imageInput" type="file" accept="image/*" hidden data-testid="rt-image-input" @change="onFileChosen($event, 'image')" />
        <input ref="fileInput" type="file" hidden data-testid="rt-file-input" @change="onFileChosen($event, 'attachment')" />
      </template>
    </div>
    <p v-if="uploadError" class="rich-text__error" role="alert" data-testid="rt-upload-error">{{ uploadError }}</p>
    <EditorContent :editor="editor" class="rich-text__content" />
  </div>
</template>

<style scoped>
.rich-text {
  border: 1px solid #d0d4dc;
  border-radius: 6px;
}

.rich-text--readonly {
  border-color: transparent;
}

.rich-text__toolbar {
  display: flex;
  flex-wrap: wrap;
  gap: 2px;
  padding: 4px;
  border-bottom: 1px solid #d0d4dc;
}

.rich-text__toolbar button {
  min-width: 2rem;
  padding: 2px 6px;
  border: 1px solid transparent;
  border-radius: 4px;
  background: none;
  cursor: pointer;
}

.rich-text__toolbar button.active,
.rich-text__toolbar button:hover {
  border-color: #d0d4dc;
  background: #eef1f6;
}

.rich-text__content :deep(.ProseMirror) {
  min-height: 4rem;
  padding: 8px;
  outline: none;
}

.rich-text--readonly .rich-text__content :deep(.ProseMirror) {
  min-height: 0;
  padding: 0;
}

.rich-text__content :deep(img) {
  max-width: 100%;
}
</style>
