import { createRoom, type RoomStore } from './room.js';

/** A real room store, for component tests, with the fields a test replaces. */
export function testRoom(overrides: Partial<RoomStore>): RoomStore {
  return { ...createRoom(), ...overrides };
}
