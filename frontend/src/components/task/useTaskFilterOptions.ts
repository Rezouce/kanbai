import { onMounted, ref, type Ref } from 'vue'
import { fetchTeams } from '../../api/account'
import { fetchDevelopers } from '../../api/developers'
import { listProjects } from '../../api/projects'
import { fetchTaskTypes } from '../../api/taskTypes'
import type { TaskFilterOptions } from './TaskFilterBar.vue'

/**
 * Loads the choices of the filter bar. A failed listing leaves its group empty: it never breaks
 * the view.
 * The team choices (every team, archived included) are loaded only with `{ teams: true }`: the
 * team filter only makes sense on the closed sprints (current team of the task, TASK 157).
 */
export function useTaskFilterOptions(settings: { teams?: boolean } = {}): Ref<TaskFilterOptions> {
  const options = ref<TaskFilterOptions>({
    projects: [],
    types: [],
    assignees: [],
    ...(settings.teams === true ? { teams: [] } : {}),
  })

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
    if (settings.teams === true) {
      pick(() => fetchTeams({ includeArchived: true }), 'teams')
    }
  })

  return options
}
