import { createApiClient, type ApiClient } from '../api.js';
import { API_CLIENT } from '../composables/useApi.js';

/**
 * Answers of the fake server, by `"<METHOD> <path>"`, given the request. Unlisted requests get a
 * JSON 404.
 */
export type FakeRoutes = Record<string, (request: Request) => Response | Promise<Response>>;

/** Read by every screen (`useRepoNames`). */
const NAMES = 'GET /api/repos/names';
/** Read by `TaskDetailView` to resolve a task reference from local configuration. */
const FOLLOWED = 'GET /api/repos/followed';

/** An API client whose `fetch` never reaches the network, and the requests it received. */

export function fakeApi(routes: FakeRoutes): {
  client: ApiClient;
  requests: string[];
  /** For `mount(…, { global: { provide } })`. */
  provide: Record<symbol, ApiClient>;
  /** Requests whose route has not answered yet (a route may hold its answer on purpose). */
  pending(): number;
  /** Resolves once the next pending request is answered. Resolves at once when none is pending. */
  nextAnswer(): Promise<void>;
  /** Resolves once every request, including the ones sent meanwhile, is answered. */
  idle(): Promise<void>;
} {
  const requests: string[] = [];
  const inFlight = new Set<Promise<unknown>>();
  const client = createApiClient('http://127.0.0.1:4242', {
    fetch: (input, init) => {
      const request = new Request(input, init);
      const key = `${request.method} ${new URL(request.url).pathname}`;
      // Every screen reads the repository names (`useRepoNames`): not listed, answered with none
      // unless the test gives the route.
      const names = key === NAMES;
      const followedFallback =
        key === FOLLOWED && routes[key] === undefined && routes['GET /api/repos'] !== undefined;
      if (!names || routes[key] !== undefined) {
        if (!followedFallback) requests.push(key);
      }
      const route =
        routes[key] ??
        (names
          ? () => Response.json({ names: [] })
          : followedFallback
            ? async (req: Request) => {
                const res = await routes['GET /api/repos']!(req);
                if (!res.ok) return res;
                const data = (await res.json()) as { repos?: { repo: unknown }[] };
                return Response.json({ repos: (data.repos ?? []).map((entry) => entry.repo) });
              }
            : undefined);
      const answer = (async () => {
        const response = await (route === undefined
          ? Response.json({ error: { code: 'not-found', message: `No ${key}.` } }, { status: 404 })
          : route(request));
        // Read here, so that the caller's `json()` takes microtasks only: a test then waits for
        // an answer with `idle()` / `nextAnswer()` and `flushPromises()`, never with a clock.
        const text = await response.text();
        const read = new Response(text, response);
        Object.defineProperty(read, 'json', {
          value: () => Promise.resolve().then(() => JSON.parse(text) as unknown),
        });
        Object.defineProperty(read, 'text', { value: () => Promise.resolve(text) });
        return read;
      })();
      inFlight.add(answer);
      const settled = (): void => {
        inFlight.delete(answer);
      };
      answer.then(settled, settled);
      return answer;
    },
  });
  return {
    client,
    requests,
    provide: { [API_CLIENT as symbol]: client },
    pending: () => inFlight.size,
    nextAnswer: async () => {
      if (inFlight.size > 0) await Promise.race([...inFlight].map((p) => p.catch(() => undefined)));
    },
    idle: async () => {
      while (inFlight.size > 0) await Promise.allSettled([...inFlight]);
    },
  };
}

/** The `GET /api/me` body of one signed-in GitHub user. */
export function meBody(login = 'alice', name: string | null = 'Alice Martin') {
  return {
    hosts: [
      {
        ok: true,
        forge: 'github',
        host: 'github.com',
        user: { login, name, avatarUrl: `https://avatars.example/${login}` },
      },
    ],
  };
}
