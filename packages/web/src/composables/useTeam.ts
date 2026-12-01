import { shallowRef, type ShallowRef } from 'vue';
import type { ApiClient } from '../api.js';
import { useApi } from './useApi.js';

interface TeamState {
  /** Undefined until `GET /api/team` answered. */
  readonly team: ShallowRef<string | null | undefined>;
  loaded: boolean;
}

/** One state per API client: the app has one; each test has its own, so tests stay apart. */
const states = new WeakMap<ApiClient, TeamState>();

function stateOf(api: ApiClient): TeamState {
  let state = states.get(api);
  if (state === undefined) {
    state = { team: shallowRef(undefined), loaded: false };
    states.set(api, state);
  }
  return state;
}

/**
 * The team of the user (set on the Repositories screen), read once from `GET /api/team` and
 * shared by every screen. In a repository shared by several teams, the backlog and the sprints
 * show the tasks of that team, and new tasks get its label.
 */
export function useTeam() {
  const { api, call } = useApi();
  const state = stateOf(api);
  if (!state.loaded) {
    state.loaded = true;
    void call((client) => client.api.team.$get()).then((body) => {
      if (body === undefined) {
        state.loaded = false;
        return;
      }
      state.team.value = body.team;
    });
  }
  return {
    /** The team key, null without team, undefined while unknown. */
    team: state.team,
    /** Saves a team changed on the Repositories screen, so that every screen uses it. */
    setTeam: (team: string | null): void => {
      state.team.value = team;
    },
  };
}
