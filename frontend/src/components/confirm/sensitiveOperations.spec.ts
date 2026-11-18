import { describe, expect, it } from 'vitest'
import { consequencesOf } from './sensitiveOperations'

/**
 * TASK 071: the consequences announced by the confirmation prompt of each sensitive operation.
 *
 * consequencesOf(operation, details) returns the list of sentences shown to the user before the
 * API is called. Each sentence is plain text (no HTML). The tests check the facts that must be
 * announced, not the exact wording. Data below is explicit on purpose.
 */

const joined = (operation: Parameters<typeof consequencesOf>[0], details: Parameters<typeof consequencesOf>[1]): string =>
  consequencesOf(operation, details).join('\n')

describe('consequencesOf', () => {
  it('announces a physical deletion as definitive', () => {
    const text = joined('delete', { taskTitle: 'Login page', archived: false })

    expect(text).toMatch(/définitiv/i)
    expect(text).toMatch(/commentaires/i)
    expect(text).toMatch(/pièces jointes/i)
    expect(text).toMatch(/historique de blocage/i)
    expect(text).not.toMatch(/archiv/i)
  })

  it('announces an archiving as irreversible and kept in the sprint history', () => {
    const text = joined('archive', { taskTitle: 'Login page', archived: true })

    expect(text).toMatch(/archiv/i)
    expect(text).toMatch(/ne peut pas être restaurée/i)
    expect(text).toMatch(/historiques? des sprints?/i)
    expect(text).toMatch(/ne (sera|seront) plus (affichée|visible)|backlogs?|Kanban/i)
  })

  it('announces that every task of a removed type is reassigned, Done included', () => {
    const text = joined('reassign-type', {
      typeName: 'Bug',
      replacementName: 'Feature',
      taskCount: 4,
      doneTaskCount: 1,
    })

    expect(text).toContain('Bug')
    expect(text).toContain('Feature')
    expect(text).toContain('4')
    expect(text).toMatch(/toutes les tâches/i)
    expect(text).toMatch(/Done/)
    expect(text).toMatch(/supprimé|suppression/i)
  })

  it('announces the scope of a dissociation: all tasks', () => {
    const text = joined('reassign-type', {
      typeName: 'Bug',
      replacementName: 'Feature',
      scope: 'all',
      taskCount: 4,
      doneTaskCount: 1,
    })

    expect(text).toContain('Feature')
    expect(text).toMatch(/toutes les tâches/i)
  })

  it('announces the scope of a dissociation: unfinished tasks only, Done tasks stay on the old type', () => {
    const text = joined('reassign-type', {
      typeName: 'Bug',
      replacementName: 'Feature',
      scope: 'unfinished',
      taskCount: 3,
      doneTaskCount: 1,
    })

    expect(text).toContain('Feature')
    expect(text).toContain('3')
    expect(text).toMatch(/To do/)
    expect(text).toMatch(/In progress/)
    expect(text).toMatch(/Done/)
    expect(text).toMatch(/restent? (sur|associée? à) (l'ancien|le) type|conserv/i)
  })

  it('announces the blocking, the comment and the column rule', () => {
    const text = joined('block', { taskTitle: 'Login page' })

    expect(text).toContain('Login page')
    expect(text).toMatch(/bloqu/i)
    expect(text).toMatch(/changement de colonne|colonne/i)
    expect(text).toMatch(/commentaire/i)
  })

  // TASK 194: the consequences depend on the case (exact wording).
  it('announces a simple unblocking without any assignment (caller already assigned)', () => {
    expect(consequencesOf('unblock', { taskTitle: 'Login page' })).toEqual(['La tâche « Login page » sera débloquée.'])
  })

  it('announces that an unblocking by self adds the caller to the assignees', () => {
    expect(consequencesOf('unblock', { taskTitle: 'Login page', choice: 'self' })).toEqual([
      'La tâche « Login page » sera débloquée.',
      'Vous serez ajouté aux assignés.',
    ])
  })

  it('announces that an unblocking by replacement removes the named first assignee', () => {
    expect(consequencesOf('unblock', { taskTitle: 'Login page', choice: 'replace_first', replacedAssigneeName: 'Bob' })).toEqual([
      'La tâche « Login page » sera débloquée.',
      'Bob sera retiré des assignés et remplacé par vous.',
    ])
  })

  it('announces a replacement of an unnamed first assignee', () => {
    expect(consequencesOf('unblock', { taskTitle: 'Login page', choice: 'replace_first' })).toEqual([
      'La tâche « Login page » sera débloquée.',
      'Le premier assigné sera retiré des assignés et remplacé par vous.',
    ])
  })

  it('announces the start of the sprint with the number of tasks', () => {
    const text = joined('start-sprint', { teamName: 'Core', taskCount: 5 })

    expect(text).toContain('Core')
    expect(text).toContain('5')
    expect(text).toMatch(/démarr/i)
  })

  it('announces the closing of the sprint with its Done and remaining tasks', () => {
    const text = joined('close-sprint', { sprintName: 'Sprint 3', doneTaskCount: 4, remainingTaskCount: 1 })

    expect(text).toContain('Sprint 3')
    expect(text).toContain('4')
    expect(text).toContain('1')
    expect(text).toMatch(/clôtur/i)
  })

  it('announces the anonymization that must be confirmed before the file is added', () => {
    const text = joined('anonymization', { fileName: 'capture.png' })

    expect(text).toContain('capture.png')
    expect(text).toMatch(/anonymis/i)
  })

  it('asks whether the named file is anonymized, in French (TASK 198)', () => {
    expect(consequencesOf('anonymization', { fileName: 'rapport.pdf' })).toEqual([
      'Le contenu de « rapport.pdf » est-il anonymisé ?',
      "Kanbai n'anonymise rien automatiquement.",
    ])
  })

  it('announces the capacity warning with the deviation and both averages', () => {
    const text = joined('capacity-warning', { deviationPercent: 20, plannedStoryPoints: 12, averageDoneStoryPoints: 10 })

    expect(text).toContain('20')
    expect(text).toContain('12')
    expect(text).toContain('10')
    expect(text).toMatch(/capacité/i)
  })

  it('lists every task without story points that the sprint would contain', () => {
    const text = joined('missing-story-points', { taskTitles: ['Task A', 'Task B'] })

    expect(text).toContain('Task A')
    expect(text).toContain('Task B')
    expect(text).toMatch(/story points/i)
  })

  it('never returns an empty list for a sensitive operation', () => {
    expect(consequencesOf('delete', { taskTitle: 'Login page', archived: false }).length).toBeGreaterThan(0)
    expect(consequencesOf('block', { taskTitle: 'Login page' }).length).toBeGreaterThan(0)
  })
})
