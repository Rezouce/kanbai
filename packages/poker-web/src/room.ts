import type {
  Avatar,
  Card,
  DetailsState,
  Emote,
  EmoteId,
  Lobby,
  PlayerView,
  Reaction,
  RoomSnapshot,
  TaskSummary,
  Throwable,
} from '@kanbai/poker-server/protocol';
import { computed, inject, ref, watch, type App, type InjectionKey } from 'vue';
import {
  ApiError,
  createPokerClient,
  send,
  type Answer,
  type HostApi,
  type Success,
} from './api.js';
import { readEvent, type ServerEventName, type ServerEvents } from './serverEvents.js';
import { toast, toastError } from './toasts.js';

const STORAGE = {
  token: 'kanbai-poker:token',
  name: 'kanbai-poker:name',
  avatar: 'kanbai-poker:avatar',
  host: 'kanbai-poker:host',
} as const;

const SESSION_INVITE = 'kanbai-poker:invite';

/** How long to wait before opening the event stream again when the browser gave up on it. */
const RETRY_MS = 3_000;

export const REOPEN_FROM_KANBAI = "open Scrum poker from KanbAI's sidebar";

type StorageArea = 'localStorage' | 'sessionStorage';

// Private windows may refuse storage, even reaching it: the room still works, it forgets on reload.
function stored(area: StorageArea, key: string): string | null {
  try {
    return window[area].getItem(key);
  } catch {
    return null;
  }
}

function store(area: StorageArea, key: string, value: string | null): void {
  try {
    if (value === null) window[area].removeItem(key);
    else window[area].setItem(key, value);
  } catch {
    // See `stored`.
  }
}

export function createRoom() {
  const client = createPokerClient();
  const snapshot = ref<RoomSnapshot | null>(null);
  /** The facilitator's queue, read again each time `queueVersion` changes; empty for players. */
  const queue = ref<readonly TaskSummary[]>([]);
  const playerId = ref<string | null>(null);
  const fragment = new URLSearchParams(location.hash.slice(1));
  if (location.hash) history.replaceState(null, '', location.pathname + location.search);
  // Builds of this branch before the cookies kept the seat token and the facilitator key here.
  store('localStorage', STORAGE.token, null);
  store('localStorage', STORAGE.host, null);
  const lobby = ref<Lobby | null>(null);
  const isHost = ref(false);
  /** This tab facilitated: once it no longer does, it points the way back through KanbAI. */
  const facilitated = ref(false);
  /** The team link's invitation. A new link wins over the one this tab kept. */
  const invite = ref(fragment.get('invite') || stored('sessionStorage', SESSION_INVITE));
  if (fragment.get('invite')) store('sessionStorage', SESSION_INVITE, invite.value);
  let voteSequence = 0;
  let stopped = false;
  /** `connecting` until the event stream opens, `lost` while it is down, until it opens again. */
  const connection = ref<'connecting' | 'live' | 'lost'>('connecting');
  // The stream went down since the room last answered: a seat lost meanwhile was not anyone's doing.
  let dropped = false;
  let retry: ReturnType<typeof setTimeout> | null = null;
  const myCard = ref<Card | null>(null);
  const details = ref<DetailsState | null>(null);
  const reactionListeners = new Set<(reaction: Reaction) => void>();
  const emoteListeners = new Set<(emote: Emote) => void>();
  let events: EventSource | null = null;
  // True while this browser leaves by itself: a seat removed otherwise was the facilitator's doing.
  let leaving = false;

  const me = computed<PlayerView | null>(
    () => snapshot.value?.players.find((player) => player.id === playerId.value) ?? null,
  );
  watch(isHost, (facilitating) => {
    if (facilitating) facilitated.value = true;
  });
  watch(
    () => [isHost.value, snapshot.value?.queueVersion] as const,
    async ([facilitating, version], _, onCleanup) => {
      if (!facilitating || version === undefined) {
        queue.value = [];
        return;
      }
      let active = true;
      onCleanup(() => {
        active = false;
      });
      const answer = await host((api) => api.queue.$get());
      if (answer === null) return;
      const body = await answer.json();
      if (active) queue.value = body.queue;
    },
  );
  watch(
    () => [snapshot.value?.round, me.value?.voted] as const,
    ([round, voted], previous) => {
      if (round !== previous?.[0] || (previous[1] === true && voted === false)) myCard.value = null;
    },
  );

  function forgetInvite(): void {
    invite.value = null;
    store('sessionStorage', SESSION_INVITE, null);
  }

  function on<K extends ServerEventName>(
    source: EventSource,
    name: K,
    handle: (value: ServerEvents[K]) => void,
  ): void {
    source.addEventListener(name, (event) => {
      if (!(event instanceof MessageEvent) || typeof event.data !== 'string') return;
      const read = readEvent(name, event.data);
      if (read !== null) handle(read.value);
    });
  }

  function connect(): void {
    events?.close();
    if (retry !== null) clearTimeout(retry);
    retry = null;
    if (connection.value !== 'lost') connection.value = 'connecting';
    const source = new EventSource('/api/events');
    events = source;
    source.addEventListener('open', () => {
      connection.value = 'live';
      // The room may have restarted meanwhile, and forgotten the facilitator.
      if (dropped) void checkSession().catch(() => undefined);
    });
    source.addEventListener('error', () => {
      if (events !== source) return;
      connection.value = 'lost';
      dropped = true;
      // The browser retries by itself, unless the answer was not an event stream.
      if (source.readyState === EventSource.CLOSED && !stopped) {
        retry = setTimeout(connect, RETRY_MS);
      }
    });
    on(source, 'hello', (hello) => {
      playerId.value = hello.playerId;
    });
    on(source, 'lobby', (next) => {
      const before = snapshot.value ?? lobby.value;
      if (snapshot.value) {
        toast(
          dropped
            ? next.open
              ? 'The connection came back, without your seat.'
              : 'The connection came back: the table is closed.'
            : !next.open
              ? isHost.value
                ? 'You ended the session.'
                : 'The facilitator ended the session.'
              : leaving
                ? 'You left the table.'
                : 'The facilitator removed you from the table.',
        );
      }
      if (before?.open === true && !next.open && !dropped) {
        // Ending the session replaced the team link: this tab's invitation no longer works.
        forgetInvite();
        isHost.value = false;
      }
      dropped = false;
      lobby.value = next;
      playerId.value = null;
      snapshot.value = null;
      details.value = null;
    });
    on(source, 'player', (player) => {
      const current = snapshot.value;
      if (current)
        snapshot.value = {
          ...current,
          players: current.players.map((p) => (p.id === player.id ? player : p)),
        };
    });
    on(source, 'state', (state) => {
      snapshot.value = state;
      connection.value = 'live';
      dropped = false;
    });
    on(source, 'details', (state) => {
      details.value = state;
    });
    on(source, 'reaction', (reaction) => {
      for (const listener of reactionListeners) listener(reaction);
    });
    on(source, 'emote', (emote) => {
      for (const listener of emoteListeners) listener(emote);
    });
  }

  async function checkSession(): Promise<void> {
    const session = await send(client.api.host.session.$get());
    isHost.value = (await session.json()).host;
  }

  async function start() {
    try {
      const ticket = fragment.get('launch');
      fragment.delete('launch');
      if (ticket) await send(client.api.launch.$post({ json: { ticket } }));
      await checkSession();
    } catch (error) {
      toastError(error);
    } finally {
      if (!stopped) connect();
    }
  }

  async function teamLink(rotate = false): Promise<string | null> {
    const answer = rotate
      ? await host((api) => api.rotate.$post())
      : await host((api) => api.info.$get());
    return answer === null ? null : (await answer.json()).teamUrl;
  }

  async function copyTeamLink(rotate = false) {
    if (rotate && !window.confirm('Replace the invitation? Existing players keep their seats.'))
      return;
    const link = await teamLink(rotate);
    if (!link) return;
    try {
      await navigator.clipboard.writeText(link);
      toast('Team link copied.', 'success');
    } catch {
      window.prompt('Copy the team link', link);
    }
  }

  async function join(name: string, avatar: Avatar): Promise<void> {
    const facilitating = isHost.value;
    let admission = invite.value;
    if (facilitating) {
      const link = await teamLink();
      if (!link) return;
      admission = new URLSearchParams(new URL(link).hash.slice(1)).get('invite');
    }
    let joined: { playerId: string };
    try {
      const answer = await send(
        client.api.join.$post({ json: { name, avatar, invite: admission ?? '' } }),
      );
      joined = await answer.json();
    } catch (error) {
      if (error instanceof ApiError && error.code === 'invite-required' && !facilitating) {
        forgetInvite();
      }
      throw error;
    }
    // Seated: the seat cookie brings this tab back to the table, the invitation is no longer needed.
    store('sessionStorage', SESSION_INVITE, null);
    store('localStorage', STORAGE.name, name);
    store('localStorage', STORAGE.avatar, avatar);
    playerId.value = joined.playerId;
    connect();
  }

  async function leave(): Promise<void> {
    if (
      isHost.value &&
      !window.confirm(
        `Leave the table? You stop facilitating. To facilitate again, ${REOPEN_FROM_KANBAI}.`,
      )
    )
      return;
    leaving = true;
    try {
      if (isHost.value) {
        await send(client.api.host.logout.$post());
        isHost.value = false;
        forgetInvite();
      }
      await send(client.api.leave.$post());
      playerId.value = null;
      snapshot.value = null;
      details.value = null;
      connect();
    } catch (error) {
      toastError(error);
    } finally {
      leaving = false;
    }
  }

  async function vote(card: Card | null): Promise<void> {
    const round = snapshot.value?.round;
    if (round === undefined) return;
    const sequence = ++voteSequence;
    const previous = myCard.value;
    myCard.value = card;
    try {
      await send(client.api.vote.$post({ json: { card, round } }));
    } catch (error) {
      if (sequence !== voteSequence || snapshot.value?.round !== round) return;
      myCard.value = previous;
      toastError(error);
    }
  }

  async function updateProfile(profile: { name?: string; avatar?: Avatar; spectator?: boolean }) {
    if (profile.name !== undefined) store('localStorage', STORAGE.name, profile.name);
    if (profile.avatar !== undefined) store('localStorage', STORAGE.avatar, profile.avatar);
    await send(client.api.profile.$post({ json: profile })).catch(toastError);
  }

  async function openRoom(roomName: string, name: string, avatar: Avatar): Promise<void> {
    await facilitate((api) => api.open.$post({ json: { name: roomName } }));
    await join(name, avatar);
  }

  async function emote(id: EmoteId): Promise<void> {
    await send(client.api.emote.$post({ json: { emote: id } })).catch(toastError);
  }

  async function react(to: string, item: Throwable): Promise<void> {
    await send(client.api.react.$post({ json: { to, item } })).catch(toastError);
  }

  /** A facilitator call. A `not-host` refusal means this tab no longer facilitates. */
  async function facilitate<R extends Answer>(
    request: (api: HostApi) => Promise<R>,
  ): Promise<Success<R>> {
    try {
      return await send(request(client.api.host));
    } catch (error) {
      if (error instanceof ApiError && error.code === 'not-host') isHost.value = false;
      throw error;
    }
  }

  /** `facilitate`, with a refusal shown as an error and given as null. */
  async function host<R extends Answer>(
    request: (api: HostApi) => Promise<R>,
  ): Promise<Success<R> | null> {
    try {
      return await facilitate(request);
    } catch (error) {
      toastError(error);
      return null;
    }
  }

  function onReaction(listener: (reaction: Reaction) => void): () => void {
    reactionListeners.add(listener);
    return () => reactionListeners.delete(listener);
  }

  function onEmote(listener: (emote: Emote) => void): () => void {
    emoteListeners.add(listener);
    return () => emoteListeners.delete(listener);
  }

  return {
    snapshot,
    queue,
    details,
    playerId,
    lobby,
    copyTeamLink,
    me,
    myCard,
    connection,
    isHost,
    facilitated,
    hasInvite: computed(() => invite.value !== null),
    get savedName() {
      return stored('localStorage', STORAGE.name) ?? '';
    },
    get savedAvatar() {
      return stored('localStorage', STORAGE.avatar);
    },
    start,
    stop() {
      stopped = true;
      if (retry !== null) clearTimeout(retry);
      events?.close();
    },
    join,
    openRoom,
    leave,
    vote,
    updateProfile,
    react,
    emote,
    facilitate,
    host,
    onReaction,
    onEmote,
  };
}

export type RoomStore = ReturnType<typeof createRoom>;

const ROOM: InjectionKey<RoomStore> = Symbol('room');

export function provideRoom(app: App, room: RoomStore): void {
  app.provide(ROOM, room);
}

export function useRoom(): RoomStore {
  const room = inject(ROOM);
  if (room === undefined) throw new Error('useRoom needs provideRoom.');
  return room;
}
