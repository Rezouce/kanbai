import {
  createRouter,
  createWebHistory,
  type RouteRecordRaw,
  type RouterHistory,
} from 'vue-router';
import BacklogView from './views/BacklogView.vue';
import KanbanView from './views/KanbanView.vue';
import NotFoundView from './views/NotFoundView.vue';
import RepositoriesView from './views/RepositoriesView.vue';
import ReviewsView from './views/ReviewsView.vue';
import SprintCloseView from './views/SprintCloseView.vue';
import SprintReportView from './views/SprintReportView.vue';
import SprintStartView from './views/SprintStartView.vue';
import SprintsView from './views/SprintsView.vue';
import SprintView from './views/SprintView.vue';
import TaskDetailView from './views/TaskDetailView.vue';

/** A section of the side navigation. */
export type SectionKey = 'backlog' | 'kanban' | 'sprints' | 'reviews' | 'repositories';

declare module 'vue-router' {
  interface RouteMeta {
    /** Title of the screen, shown in the header and the browser tab. */
    title: string;
    /** Navigation section the screen belongs to, highlighted in the side navigation. */
    section?: SectionKey;
  }
}

/**
 * Routes of the web app. `/tasks/…`
 * takes a task reference with its `#` percent-encoded (`/tasks/acme/api%2312`), since a raw `#`
 * starts the URL fragment.
 */
export const routes: RouteRecordRaw[] = [
  { path: '/', redirect: '/backlog' },
  {
    path: '/backlog',
    component: BacklogView,
    meta: { title: 'Backlog', section: 'backlog' },
  },
  { path: '/kanban', component: KanbanView, meta: { title: 'Kanban', section: 'kanban' } },
  { path: '/sprints', component: SprintsView, meta: { title: 'Sprints', section: 'sprints' } },
  {
    path: '/sprints/start',
    component: SprintStartView,
    meta: { title: 'Start a sprint', section: 'sprints' },
  },
  {
    path: '/sprints/close',
    component: SprintCloseView,
    meta: { title: 'Close the sprint', section: 'sprints' },
  },
  {
    path: '/sprints/:number([1-9]\\d*)',
    component: SprintView,
    meta: { title: 'Sprint', section: 'sprints' },
  },
  {
    path: '/sprints/:number([1-9]\\d*)/report',
    component: SprintReportView,
    meta: { title: 'Sprint report', section: 'sprints' },
  },
  { path: '/reviews', component: ReviewsView, meta: { title: 'Reviews', section: 'reviews' } },
  { path: '/tasks/:ref(.*)', component: TaskDetailView, meta: { title: 'Task' } },
  {
    path: '/repositories',
    component: RepositoriesView,
    meta: { title: 'Repositories', section: 'repositories' },
  },
  { path: '/:unknown(.*)*', component: NotFoundView, meta: { title: 'Page not found' } },
];

/** The router of the app. Tests pass a memory history. */
export function createAppRouter(history: RouterHistory = createWebHistory()) {
  const router = createRouter({ history, routes });
  router.afterEach((to) => {
    document.title = `${to.meta.title} · KanbAI`;
  });
  return router;
}
