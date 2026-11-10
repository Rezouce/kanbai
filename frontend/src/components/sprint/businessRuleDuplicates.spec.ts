import { existsSync, readdirSync, readFileSync, statSync } from 'node:fs'
import { join, relative, resolve } from 'node:path'
import { describe, expect, it } from 'vitest'

/**
 * TASK 138: automated review — no business rule of the sprint start is duplicated in the
 * frontend. The server computes the capacity deviation (App\Domain\Sprint\CapacityDeviation) and
 * the start violations (App\Domain\Sprint\SprintStartRule) and returns them
 * (tests/Functional/SprintRuleResults/SprintRuleResultsApiTest.php); the frontend only formats
 * and displays them.
 *
 * - capacityWarning.ts and startValidation.ts keep only formatting: no rule function
 *   (capacityDeviation, isCapacityWarning, CAPACITY_WARNING_THRESHOLD, isMissingStoryPoints,
 *   startViolation, warnsMissingStoryPoints), no comparison, no arithmetic, no null check of story
 *   points, no Ready for work or "story points required" input (comments excluded).
 * - No production source of the frontend (src/**\/*.ts and *.vue, specs and src/testing fakes
 *   excluded) uses those rule functions or hard-codes the capacity threshold (0.1, "10 %").
 */

// Resolved from the working directory (frontend/, where vitest runs), not from the module URL.
const SRC_DIR = resolve(process.cwd(), 'src')
const SPRINT_DIR = join(SRC_DIR, 'components', 'sprint')

/** Removes block, line and HTML comments (a "//" inside a string may hide the rest of its line). */
function withoutComments(source: string): string {
  return source
    .replace(/<!--[\s\S]*?-->/g, '')
    .replace(/\/\*[\s\S]*?\*\//g, '')
    .replace(/(^|[^:\\])\/\/[^\n]*/g, '$1')
}

function code(file: string): string {
  return withoutComments(readFileSync(join(SPRINT_DIR, file), 'utf-8'))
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

/** Names of the former rule functions and constant of the frontend mirror. */
const RULE_NAMES = [
  'capacityDeviation',
  'isCapacityWarning',
  'CAPACITY_WARNING_THRESHOLD',
  'isMissingStoryPoints',
  'warnsMissingStoryPoints',
]

/** Patterns of a rule computation, forbidden in both files. */
const COMPUTATION: { name: string; pattern: RegExp }[] = [
  { name: 'Math call', pattern: /\bMath\./ },
  { name: 'comparison >, >=', pattern: /[\w)\]]\s*>=?\s*[\w(.-]/ },
  { name: 'comparison <, <=', pattern: /[\w)\]]\s+<=?\s+[\w(.-]/ },
  { name: 'subtraction', pattern: /[\w)\]]\s+-\s+[\w(]/ },
  { name: 'division', pattern: /[\w)\]]\s*\/\s*[\w(]/ },
  { name: 'multiplication', pattern: /[\w)\]]\s*\*\s*[\w(]/ },
  { name: 'threshold literal', pattern: /\b0?\.1\b|\b10\s*%|\b100\b/ },
  { name: 'THRESHOLD constant', pattern: /THRESHOLD/ },
]

describe('capacityWarning.ts contains no business rule (TASK 138)', () => {
  const source = code('capacityWarning.ts')

  it('still exists (formatting only)', () => {
    expect(existsSync(join(SPRINT_DIR, 'capacityWarning.ts'))).toBe(true)
  })

  it.each(RULE_NAMES.slice(0, 3))('does not define %s', (name) => {
    expect(source).not.toMatch(new RegExp(`\\b${name}\\b`))
  })

  it.each(COMPUTATION)('has no $name', ({ pattern }) => {
    expect(source).not.toMatch(pattern)
  })

  it('reads no average to compare it', () => {
    expect(source).not.toMatch(/\baverage\w*\s*(===?|!==?)\s*(0|null)\b/)
    expect(source).not.toMatch(/\bMath\.abs\b/)
  })
})

describe('startValidation.ts contains no business rule (TASK 138)', () => {
  const source = code('startValidation.ts')

  it('still exists (formatting only)', () => {
    expect(existsSync(join(SPRINT_DIR, 'startValidation.ts'))).toBe(true)
  })

  it.each(['isMissingStoryPoints', 'warnsMissingStoryPoints'])('does not define %s', (name) => {
    expect(source).not.toMatch(new RegExp(`\\b${name}\\b`))
  })

  it('does not define the startViolation rule', () => {
    expect(source).not.toMatch(/\bstartViolation\s*[(=:]/)
    expect(source).not.toMatch(/function\s+startViolation\b(?!\w)/)
  })

  it('takes none of the rule inputs', () => {
    expect(source).not.toMatch(/\breadyForWork\b/)
    expect(source).not.toMatch(/\bstoryPointsRequired\b/)
    expect(source).not.toMatch(/\b(estimated|planned)\w*\s*(===?|!==?)\s*null\b/)
  })

  it.each(COMPUTATION)('has no $name', ({ pattern }) => {
    expect(source).not.toMatch(pattern)
  })
})

describe('no capacity or start rule in the frontend sources (TASK 138)', () => {
  const sources = productionSources(SRC_DIR).map((path) => ({
    file: relative(SRC_DIR, path).replace(/\\/g, '/'),
    source: withoutComments(readFileSync(path, 'utf-8')),
  }))

  it('scans the production sources', () => {
    const files = sources.map((entry) => entry.file)
    expect(files).toEqual(
      expect.arrayContaining([
        'components/sprint/capacityWarning.ts',
        'components/sprint/startValidation.ts',
        'components/sprint/SprintPreparation.vue',
        'components/sprint/SprintStartValidation.vue',
        'views/BacklogView.vue',
      ]),
    )
    expect(files.some((file) => file.startsWith('testing/') || file.endsWith('.spec.ts'))).toBe(false)
  })

  it.each(RULE_NAMES)('uses no rule function or constant named %s', (name) => {
    const offenders = sources.filter((entry) => new RegExp(`\\b${name}\\b`).test(entry.source)).map((entry) => entry.file)
    expect(offenders).toEqual([])
  })

  it('never calls the startViolation rule', () => {
    const offenders = sources.filter((entry) => /\bstartViolation\s*\(/.test(entry.source)).map((entry) => entry.file)
    expect(offenders).toEqual([])
  })

  it('hard-codes no capacity threshold (0.1, "10 %")', () => {
    const offenders = sources
      .filter((entry) => /(?<![\w.])0?\.1(?![\d])|\b10\s*%/.test(entry.source))
      .map((entry) => entry.file)
    expect(offenders).toEqual([])
  })

  it('computes no capacity deviation (abs of a difference to the average)', () => {
    const offenders = sources
      .filter((entry) => /Math\.abs\([^)]*average/i.test(entry.source) || /deviation\s*\*\s*100/.test(entry.source))
      .map((entry) => entry.file)
    expect(offenders).toEqual([])
  })
})
