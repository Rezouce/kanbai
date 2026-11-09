/**
 * Consequences announced by the confirmation prompt of each sensitive operation (TASK 071).
 * The server validates everything again: these texts only inform the user before the API call.
 */
export type SensitiveOperation =
  | 'delete'
  | 'archive'
  | 'reassign-type'
  | 'block'
  | 'unblock'
  | 'start-sprint'
  | 'close-sprint'
  | 'anonymization'
  | 'capacity-warning'
  | 'missing-story-points'

export interface SensitiveOperationDetails {
  taskTitle?: string
  archived?: boolean
  typeName?: string
  replacementName?: string
  scope?: 'all' | 'unfinished'
  taskCount?: number
  doneTaskCount?: number
  choice?: 'self' | 'replace_first'
  replacedAssigneeName?: string
  teamName?: string
  sprintName?: string
  remainingTaskCount?: number
  fileName?: string
  deviationPercent?: number
  plannedStoryPoints?: number
  averageDoneStoryPoints?: number
  taskTitles?: string[]
}

export function consequencesOf(operation: SensitiveOperation, details: SensitiveOperationDetails = {}): string[] {
  const task = details.taskTitle ?? 'cette tâche'

  switch (operation) {
    case 'delete':
      return [
        `La tâche « ${task} » sera supprimée définitivement.`,
        'Ses commentaires, ses pièces jointes et son historique de blocage seront supprimés avec elle.',
        'Cette action est irréversible.',
      ]
    case 'archive':
      return [
        `La tâche « ${task} » sera archivée.`,
        'Une tâche archivée ne peut pas être restaurée.',
        "Elle ne sera plus affichée dans les backlogs ni sur le Kanban, mais reste visible dans l'historique des sprints.",
      ]
    case 'reassign-type': {
      const type = details.typeName ?? 'ce type'
      const replacement = details.replacementName ?? 'le type de remplacement'
      const count = details.taskCount ?? 0
      if (details.scope === 'unfinished') {
        return [
          `Les tâches du type « ${type} » en To do ou In progress (${count}) seront associées au type « ${replacement} ».`,
          `Les tâches Done (${details.doneTaskCount ?? 0}) restent sur l'ancien type « ${type} ».`,
        ]
      }
      const lines = [
        `Toutes les tâches du type « ${type} » (${count}) seront réaffectées au type « ${replacement} », y compris les tâches Done (${details.doneTaskCount ?? 0}).`,
      ]
      if (details.scope === undefined) {
        lines.push(`Le type « ${type} » sera ensuite supprimé.`)
      }
      return lines
    }
    case 'block':
      return [
        `La tâche « ${task} » sera bloquée.`,
        'Un commentaire est obligatoire pour expliquer le blocage.',
        'Tant qu\'elle est bloquée, aucun changement de colonne n\'est possible.',
      ]
    case 'unblock':
      if (details.choice === 'replace_first') {
        return [
          `La tâche « ${task} » sera débloquée.`,
          `Vous remplacez le premier assigné${details.replacedAssigneeName ? ` (${details.replacedAssigneeName})` : ''} : il sera retiré des assignés.`,
        ]
      }
      return [`La tâche « ${task} » sera débloquée.`, 'Vous serez assigné à la tâche.']
    case 'start-sprint':
      return [
        `Le sprint de l'équipe « ${details.teamName ?? ''} » va démarrer avec ${details.taskCount ?? 0} tâche(s).`,
        'Un seul sprint actif est possible par équipe.',
      ]
    case 'close-sprint':
      return [
        `Le sprint « ${details.sprintName ?? ''} » sera clôturé.`,
        `${details.doneTaskCount ?? 0} tâche(s) Done seront terminées avec le sprint.`,
        `${details.remainingTaskCount ?? 0} tâche(s) non terminée(s) retourneront au backlog.`,
        'La clôture est définitive : le sprint ne pourra pas être rouvert.',
      ]
    case 'anonymization':
      return [
        `Vous confirmez que le fichier « ${details.fileName ?? ''} » est anonymisé.`,
        "Aucun traitement automatique n'est appliqué : l'anonymisation est de votre responsabilité.",
      ]
    case 'capacity-warning':
      return [
        `La capacité prévue (${details.plannedStoryPoints ?? 0} story points) s'écarte de ${details.deviationPercent ?? 0} % de la moyenne des sprints précédents (${details.averageDoneStoryPoints ?? 0} story points).`,
        'Confirmez pour démarrer le sprint malgré cet écart de capacité.',
      ]
    case 'missing-story-points':
      return [
        'Ces tâches sont sans story points et entreront dans le sprint :',
        ...(details.taskTitles ?? []).map((title) => `${title}`),
        'Confirmez pour démarrer le sprint sans story points sur ces tâches.',
      ]
  }
}
