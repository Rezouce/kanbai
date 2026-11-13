import { existsSync, readFileSync, readdirSync, statSync } from 'node:fs'
import { join, relative, resolve } from 'node:path'
import { describe, expect, it } from 'vitest'

/**
 * TASK 175 (after TASK 138): no business rule already centralised on the server is copied in the
 * frontend (Kanbai.md §13, TASK 072). The views show the results of the server.
 *
 * - plannedStoryPoints.ts (copy of App\Domain\Sprint\PlannedStoryPoints) and selectionBound.ts
 *   (copy of SprintSelectionBound) no longer exist.
 * - closingEntry.ts, if kept, has no rule left (copy of SprintClosingRule): no closingViolations,
 *   storyPointsModified, commentRequired nor revisedTotal; only the display of the violations.
 * - No production source (src/**, specs and src/testing fakes excluded) defines or calls those
 *   rule functions (checkPlanned, initialPlanned, plannedTotal, selectUpTo, closingViolations,
 *   storyPointsModified, commentRequired, revisedTotal).
 * - SprintTaskSelection.vue does not gate the bound on readyForWork in its script (the server
 *   refuses it); SprintPreparation.vue knows no storyPointsRequired.
 * - TaskDetail.vue and TaskDetailView.vue do not recompute the archiving rule from the history
 *   (no `sprints.length`): they read actions.delete ("archive" | "delete" | false).
 */

const SRC_DIR = resolve(process.cwd(), 'src')
const SPRINT_DIR = join(SRC_DIR, 'components', 'sprint')

function withoutComments(source: string): string {
  return source
    .replace(/<!--[\s\S]*?-->/g, '')
    .replace(/\/\*[\s\S]*?\*\//g, '')
    .replace(/(^|[^:\\])\/\/[^\n]*/g, '$1')
}

function productionSources(dir: string): string[] {
  const files: string[] = []
  for (const entry of readdirSync(dir)) {
    const path = join(dir, entry)
    if (statSync(path).isDirectory()) {
      if (entry !== 'testing' && entry !== 'node_modules') {
        files.push(...productionSources(path))
      }
    } else if (/\.(ts|vue)$/.test(entry) && !/\.(spec|test)\.ts$/.test(entry) && !entry.endsWith('.d.ts')) {
      files.push(path)
    }
  }
  return files
}

function source(path: string): string {
  return withoutComments(readFileSync(join(SRC_DIR, path), 'utf-8'))
}

/** The <script> part of a single-file component. */
function script(path: string): string {
  return /<script[^>]*>([\s\S]*?)<\/script>/.exec(source(path))?.[1] ?? ''
}

const RULE_FUNCTIONS = [
  'checkPlanned',
  'initialPlanned',
  'plannedTotal',
  'selectUpTo',
  'closingViolations',
  'storyPointsModified',
  'commentRequired',
  'revisedTotal',
]

describe('no client copy of the sprint rules (TASK 175)', () => {
  it('removed the copies of PlannedStoryPoints and SprintSelectionBound', () => {
    expect(existsSync(join(SPRINT_DIR, 'plannedStoryPoints.ts'))).toBe(false)
    expect(existsSync(join(SPRINT_DIR, 'selectionBound.ts'))).toBe(false)
  })

  it('keeps no rule of SprintClosingRule in closingEntry.ts', () => {
    if (!existsSync(join(SPRINT_DIR, 'closingEntry.ts'))) {
      return
    }
    const code = source('components/sprint/closingEntry.ts')
    for (const name of ['closingViolations', 'storyPointsModified', 'commentRequired', 'revisedTotal']) {
      expect(code, name).not.toMatch(new RegExp(`\\b${name}\\b`))
    }
  })

  const sources = productionSources(SRC_DIR).map((path) => ({
    file: relative(SRC_DIR, path).replace(/\\/g, '/'),
    code: withoutComments(readFileSync(path, 'utf-8')),
  }))

  it('scans the production sources', () => {
    expect(sources.map((entry) => entry.file)).toEqual(
      expect.arrayContaining([
        'components/sprint/SprintPreparation.vue',
        'components/sprint/SprintTaskSelection.vue',
        'components/sprint/SprintClosingPreparation.vue',
        'components/task/TaskDetail.vue',
        'views/TaskDetailView.vue',
        'views/BacklogView.vue',
      ]),
    )
  })

  it.each(RULE_FUNCTIONS)('defines or calls no rule function named %s', (name) => {
    const offenders = sources
      .filter((entry) => new RegExp(`\\b${name}\\s*\\(|function\\s+${name}\\b|import\\s*{[^}]*\\b${name}\\b`).test(entry.code))
      .map((entry) => entry.file)
    expect(offenders).toEqual([])
  })

  it('does not gate the selection bound on Ready for work in SprintTaskSelection.vue', () => {
    expect(script('components/sprint/SprintTaskSelection.vue')).not.toMatch(/\.readyForWork\b/)
  })

  it('knows no "story points required" rule input in SprintPreparation.vue', () => {
    expect(source('components/sprint/SprintPreparation.vue')).not.toMatch(/\bstoryPointsRequired\b/)
  })

  it.each(['components/task/TaskDetail.vue', 'views/TaskDetailView.vue'])(
    '%s does not recompute the archiving rule from the history',
    (file) => {
      expect(source(file)).not.toMatch(/\bsprints\s*\??\.\s*length\b/)
    },
  )
})
