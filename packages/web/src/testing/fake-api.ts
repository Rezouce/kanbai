import { createApiClient, type ApiClient } from '../api.js';
import { API_CLIENT } from '../composables/useApi.js';

/**
 * Answers of the fake server, by `"<METHOD> <path>"`, given the request. Unlisted requests get a
 * JSON 404.
 */
export type FakeRoutes = Record<string, (request: Request) => Response | Promise<Response>>;

/** An API client whose `fetch` never reaches the network, and the requests it received. */
export function fakeApi(routes: FakeRoutes): {
  client: ApiClient;
  requests: string[];
  /** For `mount(…, { global: { provide } })`. */
  provide: Record<symbol, ApiClient>;
} {
  const requests: string[] = [];
  const client = createApiClient('http://127.0.0.1:4242', {
    fetch: (input, init) => {
      const request = new Request(input, init);
      const key = `${request.method} ${new URL(request.url).pathname}`;
      requests.push(key);
      const route = routes[key];
      return Promise.resolve(
        route === undefined
          ? Response.json({ error: { code: 'not-found', message: `No ${key}.` } }, { status: 404 })
          : route(request),
      );
    },
  });
  return { client, requests, provide: { [API_CLIENT as symbol]: client } };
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
