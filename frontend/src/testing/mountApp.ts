import { flushPromises, mount, type VueWrapper } from '@vue/test-utils'
import { createMemoryHistory, type Router } from 'vue-router'
import App from '../App.vue'
import { createAppRouter } from '../router'

/**
 * Mounts the SPA the way main.ts does (App.vue + the application router), on an in-memory
 * history opened at `path` (a page load or reload of that URL), then waits for the initial requests.
 */
export async function mountApp(path = '/'): Promise<{ wrapper: VueWrapper; router: Router }> {
  const router = createAppRouter(createMemoryHistory())
  await router.push(path)
  await router.isReady()

  const wrapper = mount(App, { global: { plugins: [router] } })
  await flushPromises()

  return { wrapper, router }
}
