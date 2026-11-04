import { describe, expect, it } from 'vitest'
import { selectUpTo } from './selectionBound'

/**
 * TASK 045: selectUpTo(items, boundId) in selectionBound.ts, the client-side mirror of
 * App\Domain\Sprint\SprintSelectionBound (the server stays the reference).
 *
 * - items: backlog tasks in order, { id, readyForWork, status }.
 * - Returns the ids from the top down to the bound (included), stopping before the first task
 *   not Ready for work. Done tasks are skipped (never selected, never stopping the selection).
 * - A bound that is not in the items, or a Done bound, selects nothing.
 */

const task = (id: number, readyForWork: boolean, status = 'todo') => ({ id, readyForWork, status })

const example = [task(1, true), task(2, true), task(3, true), task(4, false), task(5, true), task(6, false)]

describe('selectUpTo', () => {
  it('selects tasks 1, 2 and 3 when clicking task 6 of the example', () => {
    expect(selectUpTo(example, 6)).toEqual([1, 2, 3])
  })

  it('selects the bound and the ready tasks above it', () => {
    expect(selectUpTo(example, 2)).toEqual([1, 2])
  })

  it('stops at the first task not Ready for work', () => {
    expect(selectUpTo(example, 5)).toEqual([1, 2, 3])
  })

  it('selects nothing when the first task is not ready', () => {
    expect(selectUpTo([task(7, false), task(8, true)], 8)).toEqual([])
  })

  it('skips Done tasks', () => {
    expect(selectUpTo([task(1, true), task(2, false, 'done'), task(3, true)], 3)).toEqual([1, 3])
  })

  it('selects nothing for an unknown or Done bound', () => {
    expect(selectUpTo(example, 99)).toEqual([])
    expect(selectUpTo([task(1, true), task(2, true, 'done')], 2)).toEqual([])
  })
})
