import { computed, inject, ref, shallowRef, type App, type InjectionKey } from 'vue';
import { ApiError, createApiClient, type ApiClient, type ResponseLike } from '../api.js';

/** Injection key of the API client. Tests provide a client with their own `fetch`. */
export const API_CLIENT: InjectionKey<ApiClient> = Symbol('kanbai-api-client');

/** Makes `client` the API client of every `useApi()` of the app. */
export function provideApi(app: App, client: ApiClient): void {
  app.provide(API_CLIENT, client);
}

/** A response of the typed client: `json()` gives the body of the success responses. */
export interface ApiResponse<T> extends ResponseLike {
  readonly ok: boolean;
  json(): Promise<T>;
}

/**
 * The API client with `loading` and `error` state. `call` sends one request and gives its JSON
 * body; when it fails (non-2xx answer, or no answer), the `{ error }` body becomes a typed
 * `ApiError` in `error`, and `call` gives `undefined`. `send` does the same but throws the
 * `ApiError`, for callers that must stop on failure (a `ConfirmDialog` action).
 *
 * ```ts
 * const { call, loading, error } = useApi();
 * const health = await call((api) => api.api.health.$get());
 * ```
 */
export function useApi() {
  const api = inject(API_CLIENT, () => createApiClient(), true);
  const pending = ref(0);
  const error = shallowRef<ApiError | null>(null);

  async function send<T>(request: (api: ApiClient) => Promise<ApiResponse<T>>): Promise<T> {
    pending.value += 1;
    error.value = null;
    try {
      const response = await request(api);
      if (!response.ok) throw await ApiError.fromResponse(response);
      return await response.json();
    } catch (failure) {
      error.value = ApiError.from(failure);
      throw error.value;
    } finally {
      pending.value -= 1;
    }
  }

  async function call<T>(
    request: (api: ApiClient) => Promise<ApiResponse<T>>,
  ): Promise<T | undefined> {
    try {
      return await send(request);
    } catch {
      return undefined;
    }
  }

  return { api, call, send, loading: computed(() => pending.value > 0), error };
}
