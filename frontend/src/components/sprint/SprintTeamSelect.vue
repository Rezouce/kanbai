<script setup lang="ts">
import { computed } from 'vue'
import type { SprintTeamOption } from '../../api/sprints'

/**
 * Team dropdown of the sprint start: the developer's teams first, no team chosen by default,
 * teams with an active sprint listed but disabled.
 */
const props = defineProps<{
  options: SprintTeamOption[]
  modelValue: number | null
}>()

const emit = defineEmits<{
  'update:modelValue': [teamId: number]
}>()

const groups = computed(() =>
  [
    { label: 'Mes équipes', options: props.options.filter((option) => option.member) },
    { label: 'Autres équipes', options: props.options.filter((option) => !option.member) },
  ].filter((group) => group.options.length > 0),
)

function onChange(event: Event) {
  emit('update:modelValue', Number((event.target as HTMLSelectElement).value))
}
</script>

<template>
  <select data-testid="sprint-team-select" :value="modelValue ?? ''" @change="onChange">
    <option value="" disabled>Choisir une équipe</option>
    <optgroup v-for="group in groups" :key="group.label" :label="group.label">
      <option v-for="option in group.options" :key="option.id" :value="String(option.id)" :disabled="option.hasActiveSprint">
        {{ option.hasActiveSprint ? `${option.name} (sprint en cours)` : option.name }}
      </option>
    </optgroup>
  </select>
</template>
