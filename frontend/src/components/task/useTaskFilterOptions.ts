import { onMounted, ref, type Ref } from 'vue'
import { fetchTeams } from '../../api/account'
import { fetchDevelopers } from '../../api/developers'
import { listProjects } from '../../api/projects'
import { fetchTaskTypes } from '../../api/taskTypes'
import type { TaskFilterOptions } from './TaskFilterBar.vue'

/**
 * Loads the choices of the filter bar. A failed listing leaves its group empty: it never breaks
 * the view.
 */
export function useTaskFilterOptions(): Ref<TaskFilterOptions> {
  const options = ref<TaskFilterOptions>({ projects: [], types: [], assignees: [], teams: [] })

  function pick(load: () => Promise<Array<{ id: number; name: string }>>, key: keyof TaskFilterOptions): void {
    void load()
      .then((list) => {
        options.value = { ...options.value, [key]: list.map(({ id, name }) => ({ id, name })) }
      })
      .catch(() => undefined)
  }

  onMounted(() => {
    pick(() => listProjects(), 'projects')
    pick(fetchTaskTypes, 'types')
    pick(fetchDevelopers, 'assignees')
    pick(fetchTeams, 'teams')
  })

  return options
}
