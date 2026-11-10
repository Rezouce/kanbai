import { existsSync, readdirSync, readFileSync, statSync } from 'node:fs'
import { join, relative, resolve } from 'node:path'
import { describe, expect, it } from 'vitest'
import { consequencesOf } from './sensitiveOperations'

/**
 * TASK 111: every sensitive operation of sensitiveOperations.ts is wired to a confirmation, or
 * removed; plus the consequences the sprint start and the type reassignment must announce.
 *
 * - The operations are read from the source of sensitiveOperations.ts (the `case '<op>':` of
 *   consequencesOf). An operation is "called" when a non-test source file of src (.vue or .ts,
 *   outside src/testing, sensitiveOperations.ts excluded) that uses consequencesOf contains the
 *   literal '<op>'.
 * - consequencesOf('start-sprint', {teamName, sprintName, taskCount, plannedStoryPoints,
 *   startsAt: Date}) announces the generated name, the number of tasks, the planned total and
 *   the start date (dd/mm/yyyy) and time (hh:mm, French format).
 * - reassign-type never shows an unknown count as 0: a count missing from the details
 *   (taskCount, doneTaskCount) is not announced as "(0)".
 */

// Resolved from the working directory (frontend/, where vitest runs): under jsdom the module URL
// is not a file: URL.
const SRC = [resolve(process.cwd(), 'src'), resolve(process.cwd(), 'frontend', 'src')].find((dir) =>
  existsSync(join(dir, 'components', 'confirm', 'sensitiveOperations.ts')),
)!
const OPERATIONS_FILE = join(SRC, 'components', 'confirm', 'sensitiveOperations.ts')

function sourceFiles(dir: string): string[] {
  return readdirSync(dir).flatMap((name) => {
    const path = join(dir, name)
    if (statSync(path).isDirectory()) {
      return name === 'testing' || name === 'node_modules' ? [] : sourceFiles(path)
    }
    return /\.(vue|ts)$/.test(name) && !/\.(spec|test)\.ts$/.test(name) && !name.endsWith('.d.ts') ? [path] : []
  })
}

function declaredOperations(): string[] {
  const source = readFileSync(OPERATIONS_FILE, 'utf-8')
  return [...source.matchAll(/case '([a-z-]+)':/g)].map((match) => match[1])
}

function callers(operation: string): string[] {
  return sourceFiles(SRC)
    .filter((path) => path !== OPERATIONS_FILE)
    .filter((path) => {
      const source = readFileSync(path, 'utf-8')
      return source.includes('consequencesOf') && (source.includes(`'${operation}'`) || source.includes(`"${operation}"`))
    })
    .map((path) => relative(SRC, path).replace(/\\/g, '/'))
}

describe('sensitive operations wiring (TASK 111)', () => {
  it('reads the declared operations', () => {
    expect(declaredOperations().length).toBeGreaterThan(0)
  })

  it('calls every declared operation from at least one component', () => {
    const unused = declaredOperations().filter((operation) => callers(operation).length === 0)

    expect(unused).toEqual([])
  })

  it.each(['start-sprint', 'missing-story-points', 'capacity-warning', 'reassign-type'])(
    'wires %s from a component',
    (operation) => {
      expect(declaredOperations()).toContain(operation)
      expect(callers(operation).length).toBeGreaterThan(0)
    },
  )
})

describe('consequences of the sprint start and of the type reassignment (TASK 111)', () => {
  it('announces the generated name, the tasks, the planned total and the start date and time', () => {
    const text = consequencesOf('start-sprint', {
      teamName: 'Core',
      sprintName: 'Sprint 4 - Core',
      taskCount: 5,
      plannedStoryPoints: 21,
      startsAt: new Date(2026, 10, 10, 14, 30),
    }).join('\n')

    expect(text).toContain('Sprint 4 - Core')
    expect(text).toContain('5')
    expect(text).toContain('21')
    expect(text).toMatch(/10\/11\/2026/)
    expect(text).toMatch(/14[:h]30/)
    expect(text).toMatch(/démarr/i)
  })

  it('does not announce an unknown number of Done tasks as 0', () => {
    const text = consequencesOf('reassign-type', { typeName: 'Bug', replacementName: 'Feature', taskCount: 4 }).join('\n')

    expect(text).toContain('Bug')
    expect(text).toContain('Feature')
    expect(text).toContain('4')
    expect(text).not.toContain('(0)')
  })

  it('does not announce an unknown number of reassigned tasks as 0', () => {
    const text = consequencesOf('reassign-type', { typeName: 'Bug', replacementName: 'Feature', scope: 'unfinished' }).join('\n')

    expect(text).toContain('Bug')
    expect(text).toContain('Feature')
    expect(text).toMatch(/To do/)
    expect(text).not.toContain('(0)')
  })
})
