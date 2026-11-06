import { createRouter, createWebHistory, type RouterHistory } from 'vue-router'

import BacklogView from './views/BacklogView.vue'
import KanbanView from './views/KanbanView.vue'
import ClosedSprintsView from './views/ClosedSprintsView.vue'
import TeamsView from './views/TeamsView.vue'
import ProjectsView from './views/ProjectsView.vue'
import TaskTypesView from './views/TaskTypesView.vue'
import AccountView from './views/AccountView.vue'

export const SECTIONS = [
  { key: 'backlog', label: 'Backlog', path: '/backlog' },
  { key: 'kanban', label: 'Kanban', path: '/kanban' },
  { key: 'closed-sprints', label: 'Sprints clôturés', path: '/sprints/closed' },
  { key: 'teams', label: 'Équipes', path: '/teams' },
  { key: 'projects', label: 'Projets', path: '/projects' },
  { key: 'task-types', label: 'Types', path: '/types' },
  { key: 'account', label: 'Paramètres du compte', path: '/account' },
] as const

export function createAppRouter(history: RouterHistory = createWebHistory('/')) {
  return createRouter({
    history,
    routes: [
      { path: '/', redirect: '/backlog' },
      { path: '/backlog', name: 'backlog', component: BacklogView },
      { path: '/kanban', name: 'kanban', component: KanbanView },
      { path: '/sprints/closed', name: 'closed-sprints', component: ClosedSprintsView },
      { path: '/teams', name: 'teams', component: TeamsView },
      { path: '/projects', name: 'projects', component: ProjectsView },
      { path: '/types', name: 'task-types', component: TaskTypesView },
      { path: '/account', name: 'account', component: AccountView },
    ],
  })
}
