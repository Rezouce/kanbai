import { createRouter, createWebHistory, type RouterHistory } from 'vue-router'

import BacklogView from './views/BacklogView.vue'
import KanbanView from './views/KanbanView.vue'
import ClosedSprintsView from './views/ClosedSprintsView.vue'
import SprintMeetingView from './views/SprintMeetingView.vue'
import SprintClosingView from './views/SprintClosingView.vue'
import TaskDetailView from './views/TaskDetailView.vue'
import TeamsView from './views/TeamsView.vue'
import ProjectsView from './views/ProjectsView.vue'
import TaskTypesView from './views/TaskTypesView.vue'
import DevelopersView from './views/DevelopersView.vue'
import AccountView from './views/AccountView.vue'
import LoginView from './views/LoginView.vue'
import InviteView from './views/InviteView.vue'
import AcceptInvitationView from './views/AcceptInvitationView.vue'
import ForgotPasswordView from './views/ForgotPasswordView.vue'
import ResetPasswordView from './views/ResetPasswordView.vue'

export const SECTIONS = [
  { key: 'backlog', label: 'Backlog', path: '/backlog' },
  { key: 'kanban', label: 'Kanban', path: '/kanban' },
  { key: 'closed-sprints', label: 'Sprints clôturés', path: '/sprints/closed' },
  { key: 'teams', label: 'Équipes', path: '/teams' },
  { key: 'developers', label: 'Développeurs', path: '/developers' },
  { key: 'projects', label: 'Projets', path: '/projects' },
  { key: 'task-types', label: 'Types', path: '/types' },
  { key: 'account', label: 'Paramètres du compte', path: '/account' },
  { key: 'invite', label: 'Inviter un développeur', path: '/invite' },
] as const

export function createAppRouter(history: RouterHistory = createWebHistory('/')) {
  return createRouter({
    history,
    routes: [
      { path: '/', redirect: '/backlog' },
      { path: '/backlog', name: 'backlog', component: BacklogView },
      { path: '/kanban', name: 'kanban', component: KanbanView },
      { path: '/sprints/closed', name: 'closed-sprints', component: ClosedSprintsView },
      { path: '/sprints/:id(\\d+)/meeting', name: 'sprint-meeting', component: SprintMeetingView },
      { path: '/teams/:id(\\d+)/sprint-closing', name: 'sprint-closing', component: SprintClosingView },
      { path: '/tasks/:id', name: 'task-detail', component: TaskDetailView },
      { path: '/teams', name: 'teams', component: TeamsView },
      { path: '/developers', name: 'developers', component: DevelopersView },
      { path: '/projects', name: 'projects', component: ProjectsView },
      { path: '/types', name: 'task-types', component: TaskTypesView },
      { path: '/account', name: 'account', component: AccountView },
      { path: '/invite', name: 'invite', component: InviteView },
      { path: '/login', name: 'login', component: LoginView, meta: { public: true } },
      { path: '/forgot-password', name: 'forgot-password', component: ForgotPasswordView, meta: { public: true } },
      { path: '/reset-password/:token', name: 'reset-password', component: ResetPasswordView, meta: { public: true } },
      { path: '/invitations/:token', name: 'accept-invitation', component: AcceptInvitationView, meta: { public: true } },
    ],
  })
}
