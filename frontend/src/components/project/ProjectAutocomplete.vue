<script setup lang="ts">
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import { searchProjects, type Project } from '../../api/projects'

/**
 * Project name field with suggestions of the existing active projects. It never creates a
 * project: an unknown name is sent by the caller (`projectName` of POST /api/tasks). The search
 * also returns archived projects: they are never suggested nor selectable, but an exact name
 * match shows an "archived, reactivate it" hint instead of the new-project one.
 * `allowCreate` (true by default): when false (editing an existing task, where a project cannot be
 * created), an unknown name shows an "unknown project" alert instead of the new-project hint.
 */
const props = withDefaults(defineProps<{ modelValue: string; allowCreate?: boolean }>(), { allowCreate: true })
const emit = defineEmits<{ 'update:modelValue': [value: string]; select: [project: Project] }>()

const suggestions = ref<Project[]>([])
const open = ref(false)
let timer: ReturnType<typeof setTimeout> | null = null
let sequence = 0

const trimmed = computed(() => props.modelValue.trim())
const archivedNames = ref<string[]>([])
// Text of the search that produced `suggestions` / `archivedNames`: hints wait for the current search.
const answered = ref('')

const isArchived = computed(
  () => answered.value === trimmed.value && archivedNames.value.includes(trimmed.value.toLowerCase()),
)
const isNew = computed(
  () =>
    trimmed.value !== '' &&
    answered.value === trimmed.value &&
    !isArchived.value &&
    !suggestions.value.some((project) => project.name.toLowerCase() === trimmed.value.toLowerCase()),
)

function schedule(text: string): void {
  if (timer !== null) {
    clearTimeout(timer)
    timer = null
  }
  const current = ++sequence
  answered.value = ''
  if (text === '') {
    suggestions.value = []
    archivedNames.value = []
    return
  }
  timer = setTimeout(async () => {
    timer = null
    try {
      const found = await searchProjects(text, true)
      if (current === sequence) {
        suggestions.value = found.filter((project) => !project.archived)
        archivedNames.value = found.filter((project) => project.archived).map((project) => project.name.toLowerCase())
        answered.value = text
      }
    } catch {
      if (current === sequence) {
        suggestions.value = []
        archivedNames.value = []
        answered.value = text
      }
    }
  }, 150)
}

watch(trimmed, schedule)
if (trimmed.value !== '') {
  schedule(trimmed.value)
}

onBeforeUnmount(() => {
  if (timer !== null) {
    clearTimeout(timer)
  }
})

function onInput(event: Event): void {
  open.value = true
  emit('update:modelValue', (event.target as HTMLInputElement).value)
}

function pick(project: Project): void {
  emit('update:modelValue', project.name)
  emit('select', project)
  suggestions.value = []
  open.value = false
}
</script>

<template>
  <div class="project-autocomplete">
    <input
      type="text"
      autocomplete="off"
      aria-label="Projet"
      data-testid="project-autocomplete-input"
      :value="modelValue"
      @input="onInput"
      @focus="open = true"
    />
    <ul v-if="open && suggestions.length > 0" role="listbox">
      <li
        v-for="project in suggestions"
        :key="project.id"
        role="option"
        data-testid="project-suggestion"
        @mousedown.prevent="pick(project)"
      >
        {{ project.name }}
      </li>
    </ul>
    <p v-if="open && isNew && !allowCreate" data-testid="project-unknown-hint" role="alert">Projet inconnu : choisissez un projet existant.</p>
    <p v-else-if="open && isNew" data-testid="project-new-hint">Un nouveau projet « {{ trimmed }} » sera créé.</p>
    <p v-else-if="open && isArchived" data-testid="project-archived-hint" role="alert">
      Le projet « {{ trimmed }} » est archivé : réactivez-le ou choisissez un autre nom.
    </p>
  </div>
</template>
