<script setup lang="ts">
import { ref, watch } from 'vue'
import { ANONYMIZATION_MESSAGE } from '../../api/attachments'
import { addComment, deleteComment, updateComment, uploadCommentAttachment } from '../../api/comments'
import type { RichTextDocument, TaskComment } from '../../api/tasks'
import ConfirmedAction from '../confirm/ConfirmedAction.vue'
import DeveloperBadge from '../developer/DeveloperBadge.vue'
import RichTextEditor from '../richtext/RichTextEditor.vue'
import RichTextView from '../richtext/RichTextView.vue'

/**
 * Commentaires d'une tâche : liste, formulaire (ouvert à tout développeur, même sur une tâche
 * bloquée ou dans un sprint actif), puis édition et suppression réservées à l'auteur. Un
 * commentaire n'a aucun effet sur les approbations.
 */
const props = defineProps<{
  taskId: number
  comments: TaskComment[]
  currentDeveloperId?: number | null
}>()

const list = ref<TaskComment[]>([...props.comments])
watch(
  () => props.comments,
  (comments) => {
    list.value = [...comments]
  },
)

const isAuthor = (comment: TaskComment): boolean => props.currentDeveloperId != null && comment.author.id === props.currentDeveloperId

// Formulaire de création
const content = ref<RichTextDocument | null>(null)
const files = ref<File[]>([])
const fileInput = ref<HTMLInputElement | null>(null)
const submitting = ref(false)
const formError = ref('')

function onFilesChosen(event: Event): void {
  files.value = Array.from((event.target as HTMLInputElement).files ?? [])
}

function resetForm(): void {
  content.value = null
  files.value = []
  try {
    if (fileInput.value) {
      fileInput.value.value = ''
    }
  } catch {
    // Certains environnements refusent la réinitialisation d'un champ fichier.
  }
}

async function submit(): Promise<void> {
  if (submitting.value) {
    return
  }
  const chosen = [...files.value]
  // Confirmation d'anonymisation avant toute requête.
  if (chosen.length > 0 && !window.confirm(ANONYMIZATION_MESSAGE)) {
    return
  }
  submitting.value = true
  formError.value = ''
  try {
    let created = await addComment(props.taskId, content.value)
    list.value = [...list.value, created]
    const body = content.value
    if (chosen.length === 0) {
      resetForm()
    } else {
      try {
        const nodes: RichTextDocument[] = []
        for (const file of chosen) {
          const attachment = await uploadCommentAttachment(created.id, file, { confirm: () => true })
          nodes.push(
            attachment.mimeType.startsWith('image/')
              ? { type: 'image', attrs: { attachmentId: attachment.id } }
              : { type: 'attachment', attrs: { attachmentId: attachment.id, name: attachment.originalName } },
          )
        }
        const existing = ((body?.content as RichTextDocument[] | undefined) ?? [])
        created = await updateComment(created.id, { ...(body ?? { type: 'doc' }), type: 'doc', content: [...existing, ...nodes] })
        list.value = list.value.map((comment) => (comment.id === created.id ? created : comment))
        resetForm()
      } catch (e) {
        formError.value = `Commentaire publié, mais ses fichiers n'ont pas tous été ajoutés : ${e instanceof Error ? e.message : String(e)}`
      }
    }
  } catch (e) {
    formError.value = e instanceof Error ? e.message : 'Le commentaire n\'a pas pu être publié.'
  } finally {
    submitting.value = false
  }
}

// Édition par l'auteur
const editingId = ref<number | null>(null)
const draft = ref<RichTextDocument | null>(null)
const editError = ref('')
const saving = ref(false)

function startEdit(comment: TaskComment): void {
  editingId.value = comment.id
  draft.value = comment.content
  editError.value = ''
}

function cancelEdit(): void {
  editingId.value = null
  editError.value = ''
}

async function saveEdit(comment: TaskComment): Promise<void> {
  if (saving.value) {
    return
  }
  saving.value = true
  editError.value = ''
  try {
    const updated = await updateComment(comment.id, draft.value)
    list.value = list.value.map((candidate) => (candidate.id === updated.id ? updated : candidate))
    editingId.value = null
  } catch (e) {
    editError.value = e instanceof Error ? e.message : 'La modification a échoué.'
  } finally {
    saving.value = false
  }
}

async function remove(comment: TaskComment): Promise<void> {
  await deleteComment(comment.id)
  list.value = list.value.filter((candidate) => candidate.id !== comment.id)
}
</script>

<template>
  <section data-testid="task-comments">
    <h3>Commentaires</h3>
    <ul data-testid="task-detail-comments">
      <li v-for="comment in list" :key="comment.id" :data-testid="`task-detail-comment-${comment.id}`">
        <span class="task-detail__author"><DeveloperBadge :developer="comment.author" /></span>
        <time :datetime="comment.createdAt">{{ comment.createdAt }}</time>
        <template v-if="editingId === comment.id">
          <div :data-testid="`comment-edit-editor-${comment.id}`"><RichTextEditor v-model="draft" /></div>
          <p v-if="editError" role="alert" :data-testid="`comment-edit-error-${comment.id}`">{{ editError }}</p>
          <button type="button" :data-testid="`comment-edit-save-${comment.id}`" :disabled="saving" @click="saveEdit(comment)">Enregistrer</button>
          <button type="button" :data-testid="`comment-edit-cancel-${comment.id}`" :disabled="saving" @click="cancelEdit">Annuler</button>
        </template>
        <template v-else>
          <RichTextView :content="comment.content" />
          <ul v-if="comment.attachments.length > 0">
            <li v-for="attachment in comment.attachments" :key="attachment.id">
              <a :href="attachment.url" :data-testid="`task-detail-comment-attachment-${attachment.id}`" download>{{ attachment.originalName }}</a>
            </li>
          </ul>
          <template v-if="isAuthor(comment)">
            <button type="button" :data-testid="`comment-edit-${comment.id}`" @click="startEdit(comment)">Modifier</button>
            <ConfirmedAction
              trigger-label="Supprimer"
              title="Supprimer ce commentaire ?"
              :consequences="[
                'Le commentaire est supprimé définitivement.',
                'Ses images et ses pièces jointes (fichiers) sont supprimées définitivement.',
              ]"
              confirm-label="Supprimer définitivement"
              :trigger-test-id="`comment-delete-${comment.id}`"
              :action="() => remove(comment)"
            />
          </template>
        </template>
      </li>
    </ul>

    <div data-testid="comment-form">
      <RichTextEditor v-model="content" />
      <input ref="fileInput" type="file" multiple data-testid="comment-form-files" @change="onFilesChosen" />
      <p v-if="formError" role="alert" data-testid="comment-form-error">{{ formError }}</p>
      <button type="button" data-testid="comment-form-submit" :disabled="submitting" @click="submit">Commenter</button>
    </div>
  </section>
</template>
