<script setup lang="ts">
import { ref, watch } from 'vue'
import { anonymizationMessage, anonymizationRefusedMessage, type Attachment } from '../../api/attachments'
import { addComment, deleteComment, updateComment, uploadCommentAttachment } from '../../api/comments'
import type { RichTextDocument, TaskComment } from '../../api/tasks'
import ConfirmedAction from '../confirm/ConfirmedAction.vue'
import DeveloperBadge from '../developer/DeveloperBadge.vue'
import RichTextEditor from '../richtext/RichTextEditor.vue'
import RichTextView from '../richtext/RichTextView.vue'
import { formatDateTime } from '../display/frenchDisplay'

/**
 * Commentaires d'une tâche : liste, formulaire (ouvert à tout développeur, même sur une tâche
 * bloquée ou dans un sprint actif), puis édition et suppression réservées à l'auteur. Un
 * commentaire n'a aucun effet sur les approbations.
 *
 * Fichiers : les éditeurs (création et édition) ont les boutons Image / Fichier, qui confirment
 * l'anonymisation puis téléversent vers le commentaire. En création, le premier fichier crée un
 * brouillon côté serveur (contenu saisi, sinon un paragraphe provisoire avec le nom du fichier),
 * publié par « Commenter » (PATCH du contenu final). Les fichiers du champ séparé sont confirmés
 * un par un ; un commentaire fait de fichiers seuls est créé avec un contenu provisoire remplacé
 * par les références une fois les fichiers téléversés. Un commentaire sans texte ni fichier reste
 * refusé par le serveur (EmptyCommentException).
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

// Un commentaire de clôture est immuable côté serveur : ni modification ni suppression.
const canModify = (comment: TaskComment): boolean => isAuthor(comment) && comment.sprintOccurrence === null

// Formulaire de création
const content = ref<RichTextDocument | null>(null)
const files = ref<File[]>([])
const fileInput = ref<HTMLInputElement | null>(null)
const submitting = ref(false)
const formError = ref('')
/** Noms des fichiers dont l'anonymisation a été refusée lors du dernier envoi (non téléversés). */
const refusedFiles = ref<string[]>([])

function onFilesChosen(event: Event): void {
  files.value = Array.from((event.target as HTMLInputElement).files ?? [])
}

function resetForm(): void {
  content.value = null
  files.value = []
  draftCommentId.value = null
  try {
    if (fileInput.value) {
      fileInput.value.value = ''
    }
  } catch {
    // Certains environnements refusent la réinitialisation d'un champ fichier.
  }
}

/**
 * Brouillon : commentaire déjà créé côté serveur par le bouton Image / Fichier de l'éditeur de
 * création. Il n'entre dans la liste affichée qu'à la publication.
 */
const draftCommentId = ref<number | null>(null)

/** Contenu minimal provisoire (un paragraphe avec les noms de fichiers) d'un commentaire sans texte. */
function placeholderContent(names: string[]): RichTextDocument {
  return { type: 'doc', content: [{ type: 'paragraph', content: [{ type: 'text', text: names.join(', ') }] }] }
}

function attachmentNode(attachment: Attachment): RichTextDocument {
  return attachment.mimeType.startsWith('image/')
    ? { type: 'image', attrs: { attachmentId: attachment.id } }
    : { type: 'attachment', attrs: { attachmentId: attachment.id, name: attachment.originalName } }
}

function upsertComment(comment: TaskComment): void {
  list.value = list.value.some((candidate) => candidate.id === comment.id)
    ? list.value.map((candidate) => (candidate.id === comment.id ? comment : candidate))
    : [...list.value, comment]
}

/** Bouton Image / Fichier de l'éditeur de création (confirmation déjà faite par l'éditeur). */
async function uploadFromCreationEditor(file: File): Promise<Attachment | null> {
  if (submitting.value) {
    return null
  }
  if (draftCommentId.value === null) {
    const created = await addComment(props.taskId, content.value ?? placeholderContent([file.name]))
    draftCommentId.value = created.id
  }
  return uploadCommentAttachment(draftCommentId.value, file, { confirm: () => true })
}

async function submit(): Promise<void> {
  if (submitting.value) {
    return
  }
  // Confirmation d'anonymisation de chaque fichier, avant toute requête.
  refusedFiles.value = []
  const confirmed = files.value.filter((file) => {
    const accepted = window.confirm(anonymizationMessage(file.name))
    if (!accepted) {
      refusedFiles.value.push(file.name)
    }
    return accepted
  })
  if (files.value.length > 0 && confirmed.length === 0) {
    return
  }
  submitting.value = true
  formError.value = ''
  let commentId = draftCommentId.value
  try {
    const body = content.value
    if (commentId === null) {
      const created = await addComment(props.taskId, body ?? (confirmed.length > 0 ? placeholderContent(confirmed.map((file) => file.name)) : null))
      commentId = created.id
      upsertComment(created)
      if (confirmed.length === 0) {
        resetForm()
        return
      }
    }
    const nodes: RichTextDocument[] = []
    for (const file of confirmed) {
      nodes.push(attachmentNode(await uploadCommentAttachment(commentId, file, { confirm: () => true })))
      // Déjà téléversé : un nouvel envoi après une erreur ne le renvoie pas.
      files.value = files.value.filter((candidate) => candidate !== file)
    }
    const existing = (body?.content as RichTextDocument[] | undefined) ?? []
    const final = nodes.length + existing.length > 0 ? { ...(body ?? {}), type: 'doc', content: [...existing, ...nodes] } : null
    upsertComment(await updateComment(commentId, final))
    draftCommentId.value = null
    resetForm()
  } catch (e) {
    const message = e instanceof Error ? e.message : String(e)
    if (commentId === null) {
      formError.value = e instanceof Error ? e.message : 'Le commentaire n\'a pas pu être publié.'
    } else {
      // Le commentaire existe : un nouvel envoi le met à jour au lieu d'en créer un second.
      draftCommentId.value = commentId
      formError.value = `Commentaire créé, mais ses fichiers n'ont pas tous été ajoutés : ${message}`
    }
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
        <time :datetime="comment.createdAt">{{ formatDateTime(comment.createdAt) }}</time>
        <template v-if="editingId === comment.id">
          <div :data-testid="`comment-edit-editor-${comment.id}`"><RichTextEditor v-model="draft" :upload-attachment="(file) => uploadCommentAttachment(comment.id, file, { confirm: () => true })" /></div>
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
          <template v-if="canModify(comment)">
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
      <RichTextEditor v-model="content" :upload-attachment="uploadFromCreationEditor" />
      <input ref="fileInput" type="file" multiple data-testid="comment-form-files" @change="onFilesChosen" />
      <ul v-if="refusedFiles.length > 0" role="status" data-testid="comment-form-refused">
        <li v-for="(name, index) in refusedFiles" :key="index">{{ anonymizationRefusedMessage(name) }}</li>
      </ul>
      <p v-if="formError" role="alert" data-testid="comment-form-error">{{ formError }}</p>
      <button type="button" data-testid="comment-form-submit" :disabled="submitting" @click="submit">Commenter</button>
    </div>
  </section>
</template>
