<script setup lang="ts">
import { computed } from 'vue'

/**
 * TASK 151: the avatar and the name of a developer, used wherever a developer is shown. The avatar URL
 * comes from the API (versioned with ?v=) and is used as is. Without avatar, the initials are shown.
 * `compact` keeps only the avatar on screen (the name stays available to assistive technologies).
 */
const props = defineProps<{
  developer: { id?: number; name: string; avatar: string | null }
  compact?: boolean
}>()

const initials = computed(() =>
  props.developer.name
    .split(/\s+/)
    .filter((word) => word !== '')
    .slice(0, 2)
    .map((word) => Array.from(word)[0].toUpperCase())
    .join(''),
)

// Stable tint per developer (by id, else by name) so that a person keeps the same color everywhere.
const TINTS = ['blue', 'orange', 'violet', 'magenta', 'aqua', 'yellow'] as const
const tint = computed(() => {
  const seed = props.developer.id ?? Array.from(props.developer.name).reduce((sum, char) => sum + char.charCodeAt(0), 0)
  return TINTS[Math.abs(seed) % TINTS.length]
})
</script>

<template>
  <span class="developer-badge" :class="{ 'developer-badge--compact': compact }" data-testid="developer-badge" :title="developer.name">
    <img
      v-if="developer.avatar"
      class="developer-badge__avatar"
      data-testid="developer-badge-avatar"
      :src="developer.avatar"
      alt=""
      width="24"
      height="24"
    />
    <span
      v-else
      class="developer-badge__avatar developer-badge__initials"
      :class="`developer-badge__initials--${tint}`"
      data-testid="developer-badge-initials"
      aria-hidden="true"
    >{{ initials }}</span>
    <span class="developer-badge__name" data-testid="developer-badge-name">{{ developer.name }}</span>
  </span>
</template>

<style scoped>
.developer-badge {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  vertical-align: middle;
}
.developer-badge__avatar {
  width: 24px;
  height: 24px;
  border-radius: 50%;
  object-fit: cover;
  flex: none;
}
.developer-badge__initials {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  font-size: 10px;
  font-weight: 600;
  letter-spacing: 0.02em;
}
.developer-badge__initials--blue { background: var(--tint-blue-bg); color: var(--tint-blue-fg); }
.developer-badge__initials--orange { background: var(--tint-orange-bg); color: var(--tint-orange-fg); }
.developer-badge__initials--violet { background: var(--tint-violet-bg); color: var(--tint-violet-fg); }
.developer-badge__initials--magenta { background: var(--tint-magenta-bg); color: var(--tint-magenta-fg); }
.developer-badge__initials--aqua { background: var(--tint-aqua-bg); color: var(--tint-aqua-fg); }
.developer-badge__initials--yellow { background: var(--tint-yellow-bg); color: var(--tint-yellow-fg); }
.developer-badge--compact .developer-badge__avatar {
  box-shadow: 0 0 0 2px var(--surface);
}
.developer-badge--compact .developer-badge__name {
  position: absolute;
  width: 1px;
  height: 1px;
  overflow: hidden;
  clip: rect(0 0 0 0);
  white-space: nowrap;
}
</style>
