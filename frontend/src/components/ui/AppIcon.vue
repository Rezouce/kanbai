<script setup lang="ts">
/** Decorative stroke icon (24×24 grid); always hidden from assistive technologies. */
const PATHS = {
  backlog: ['M9 6h11', 'M9 12h11', 'M9 18h11', 'M4 6h1', 'M4 12h1', 'M4 18h1'],
  kanban: ['M4 5h4v14H4z', 'M10 5h4v9h-4z', 'M16 5h4v12h-4z'],
  sprints: ['M12 8v4l3 2', 'M12 3a9 9 0 1 0 0 18a9 9 0 0 0 0-18'],
  teams: ['M9 11a3 3 0 1 0 0-6a3 3 0 0 0 0 6', 'M3 20v-1a5 5 0 0 1 10 0v1', 'M16 4a3 3 0 0 1 0 6', 'M18 20v-1a5 5 0 0 0-3-4.6'],
  developers: ['M12 11a4 4 0 1 0 0-8a4 4 0 0 0 0 8', 'M5 21v-2a5 5 0 0 1 5-5h4a5 5 0 0 1 5 5v2'],
  projects: ['M4 6a2 2 0 0 1 2-2h4l2 2h6a2 2 0 0 1 2 2v9a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2z'],
  types: ['M7 7h.01', 'M3 5v5.6a2 2 0 0 0 .6 1.4l8.4 8.4a2 2 0 0 0 2.8 0l5.6-5.6a2 2 0 0 0 0-2.8L12 3.6A2 2 0 0 0 10.6 3H5a2 2 0 0 0-2 2'],
  settings: ['M4 6h8', 'M16 6h4', 'M4 12h2', 'M10 12h10', 'M4 18h11', 'M19 18h1', 'M14 4v4', 'M8 10v4', 'M17 16v4'],
  invite: ['M9 11a4 4 0 1 0 0-8a4 4 0 0 0 0 8', 'M3 21v-2a5 5 0 0 1 5-5h2', 'M17 14v6', 'M14 17h6'],
  logout: ['M14 8V6a2 2 0 0 0-2-2H5a2 2 0 0 0-2 2v12a2 2 0 0 0 2 2h7a2 2 0 0 0 2-2v-2', 'M9 12h12', 'M18 9l3 3l-3 3'],
  plus: ['M12 5v14', 'M5 12h14'],
  dots: ['M5 12h.01', 'M12 12h.01', 'M19 12h.01'],
  lock: ['M6 11h12v9H6z', 'M8 11V7a4 4 0 1 1 8 0v4'],
  check: ['M5 12l5 5L20 7'],
  meeting: ['M3 4h18', 'M4 4v10a1 1 0 0 0 1 1h14a1 1 0 0 0 1-1V4', 'M12 15v4', 'M9 21l3-2l3 2'],
  grip: ['M9 5h.01', 'M9 12h.01', 'M9 19h.01', 'M15 5h.01', 'M15 12h.01', 'M15 19h.01'],
  layout: ['M4 5h4v14H4z', 'M10 5h4v9h-4z', 'M16 5h4v12h-4z'],
  edit: ['M4 20h4L19 9l-4-4L4 16z', 'M13.5 6.5l4 4'],
  archive: ['M3 4h18v4H3z', 'M5 8v11a1 1 0 0 0 1 1h12a1 1 0 0 0 1-1V8', 'M10 12h4'],
  restore: ['M3 12a9 9 0 1 0 3-6.7', 'M3 4v5h5'],
  'user-remove': ['M9 11a4 4 0 1 0 0-8a4 4 0 0 0 0 8', 'M3 21v-2a5 5 0 0 1 5-5h2', 'M15 17h6'],
  trash: ['M4 7h16', 'M10 11v6', 'M14 11v6', 'M5 7l1 12a2 2 0 0 0 2 2h8a2 2 0 0 0 2-2l1-12', 'M9 7V4h6v3'],
} as const

export type IconName = keyof typeof PATHS

defineProps<{ name: IconName; size?: number }>()
</script>

<template>
  <svg
    class="app-icon"
    :width="size ?? 16"
    :height="size ?? 16"
    viewBox="0 0 24 24"
    fill="none"
    stroke="currentColor"
    stroke-width="1.8"
    stroke-linecap="round"
    stroke-linejoin="round"
    aria-hidden="true"
    focusable="false"
  >
    <path v-for="d in PATHS[name]" :key="d" :d="d" />
  </svg>
</template>

<style scoped>
.app-icon {
  flex: none;
}
</style>
