<script setup lang="ts">
import { ref } from 'vue'
import { apiErrorLabel } from '../display/frenchDisplay'
import AppIcon, { type IconName } from '../ui/AppIcon.vue'

/**
 * Wraps one sensitive operation: the trigger only opens a prompt listing the consequences, the
 * action (API call) runs once, on confirmation. Cancelling calls nothing. A failure is shown
 * explicitly. The server validates the operation again anyway.
 */
const props = defineProps<{
  triggerLabel: string
  title: string
  consequences: string[]
  confirmLabel: string
  action: () => Promise<unknown> | unknown
  triggerTestId?: string
  /** Keeps the confirmation disabled (e.g. a mandatory field of the slot is empty). */
  confirmDisabled?: boolean
  /** Disables the trigger itself: the prompt cannot be opened. */
  triggerDisabled?: boolean
  /** Shows this icon instead of the label (kept for assistive technologies and as a tooltip). */
  triggerIcon?: IconName
  /** Extra classes of the trigger button. */
  triggerClass?: string
}>()

const emit = defineEmits<{ opened: [] }>()

const open = ref(false)
const pending = ref(false)
const error = ref<string | null>(null)

function show(): void {
  error.value = null
  open.value = true
  emit('opened')
}

// Lets a parent open the prompt from another control (e.g. a context menu item).
defineExpose({ show })

function cancel(): void {
  open.value = false
}

async function confirm(): Promise<void> {
  if (pending.value || props.confirmDisabled) {
    return
  }
  pending.value = true
  error.value = null
  try {
    await props.action()
    open.value = false
  } catch (e) {
    error.value = apiErrorLabel(e, String(e))
  } finally {
    pending.value = false
  }
}
</script>

<template>
  <div class="confirmed-action" style="display: inline-block">
    <button
      type="button"
      :class="triggerClass"
      :title="triggerIcon ? triggerLabel : undefined"
      :data-testid="triggerTestId ?? 'confirmed-action-trigger'"
      :disabled="triggerDisabled || pending"
      @click="show"
    >
      <template v-if="triggerIcon"><AppIcon :name="triggerIcon" /><span class="visually-hidden">{{ triggerLabel }}</span></template>
      <template v-else>{{ triggerLabel }}</template>
    </button>
    <p v-if="error && !open" role="alert" data-testid="confirmed-action-error">{{ error }}</p>
    <div v-if="open" role="dialog" aria-modal="true" :aria-label="title" data-testid="confirm-dialog">
      <h2>{{ title }}</h2>
      <ul>
        <li v-for="(consequence, index) in consequences" :key="index" data-testid="confirm-dialog-consequence">{{ consequence }}</li>
      </ul>
      <slot />
      <p v-if="error" role="alert" data-testid="confirmed-action-error">{{ error }}</p>
      <button type="button" data-testid="confirm-dialog-cancel" :disabled="pending" @click="cancel">Annuler</button>
      <button type="button" class="btn-primary" data-testid="confirm-dialog-confirm" :disabled="pending || confirmDisabled" @click="confirm">{{ confirmLabel }}</button>
    </div>
  </div>
</template>
