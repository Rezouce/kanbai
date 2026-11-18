import { readFileSync, readdirSync, statSync } from 'node:fs'
import { join, relative, resolve } from 'node:path'
import { describe, expect, it } from 'vitest'
import { anonymizationMessage } from '../../api/attachments'
import { consequencesOf } from './sensitiveOperations'

/**
 * TASK 198: the anonymization confirmation is in French, names the file, and is defined once.
 *
 * - anonymizationMessage(fileName) (api/attachments.ts) is consequencesOf('anonymization',
 *   { fileName }) joined by a space: the window.confirm text and the ConfirmedAction dialog say
 *   the same thing.
 * - No production source (comments, specs and src/testing excluded) keeps the English texts of
 *   the former ANONYMIZATION_MESSAGE / AnonymizationRefusedError, nor that constant.
 */

const SRC_DIR = resolve(process.cwd(), 'src')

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

describe('anonymization confirmation in French (TASK 198)', () => {
  it('is the anonymization consequences, naming the file', () => {
    expect(anonymizationMessage('rapport.pdf')).toBe(consequencesOf('anonymization', { fileName: 'rapport.pdf' }).join(' '))
    expect(anonymizationMessage('rapport.pdf')).toBe(
      "Le contenu de « rapport.pdf » est-il anonymisé ? Kanbai n'anonymise rien automatiquement.",
    )
  })

  it('leaves no English anonymization text in the production sources', () => {
    const offenders: string[] = []
    for (const file of productionSources(SRC_DIR)) {
      const code = withoutComments(readFileSync(file, 'utf-8'))
      if (/ANONYMIZATION_MESSAGE|Confirm that the content|is anonymized|does not anonymize|anonymization was not confirmed/i.test(code)) {
        offenders.push(relative(SRC_DIR, file))
      }
    }
    expect(offenders).toEqual([])
  })
})
