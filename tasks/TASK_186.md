# TASK 186 — Backlog et Kanban : ne pas laisser de listes ni de messages périmés

**Origine** : Kanbai.md TASK 036 (« Les autres utilisateurs voient le même ordre »), 045 (réordonner avant sélection), 052 à 054 (clôture), §15 TASK 164. Audit complémentaire TASK 182 du 2026-11-17.

**Priorité** : mineure.

**Dépend de** : aucune.

## Constat

Dans `frontend/src/views/BacklogView.vue` et `frontend/src/views/KanbanView.vue` :

1. **Réordonnancement pendant la sélection du sprint**
   - `moveSprintTask` (vers les lignes 605 à 616) ne recharge que `sprintTasks`. Le backlog principal, visible sous le panneau, garde l'ancien ordre.
   - À l'inverse, `move()` (vers les lignes 167 à 176) ne recharge pas `sprintTasks` quand le panneau de sélection est ouvert.
2. **Refus 409 « sélection changée » au démarrage** (TASK 164, vers les lignes 703 à 705)
   - Seul le message s'affiche. Il demande de « sélectionner à nouveau ».
   - Revenir à la sélection montre pourtant l'ancienne liste, non rechargée.
3. **Aucun rechargement après un refus**
   - Cas concernés : un déplacement refusé (`BacklogView.vue`, vers les lignes 171 à 173) et un changement de statut refusé dans le Kanban (`KanbanView.vue`, vers les lignes 113 à 115).
   - La vue garde l'état périmé qui a causé le refus, par exemple une tâche entrée entre-temps dans un sprint, ou un statut changé par un autre utilisateur.
4. **Messages de clôture persistants**
   - `closingEdited` (vers les lignes 741 à 757) et le bouton « Retour » (`closeClosing`, vers les lignes 775 à 780) n'effacent pas `closingError` ni `closingViolations`.
   - Exemple : après un « Vérifier » en échec, « La page de clôture comporte des erreurs. » reste affiché, même une fois les saisies corrigées.
5. **Changement d'équipe dans l'en-tête** (watcher, vers les lignes 835 à 844)
   - Le panneau de clôture (`closing`) et les messages de l'ancienne équipe restent affichés : `sprintAddMessage`, `sprintAddError`, `moveError`, `sprintStartedName`, `sprintClosedName`.

## Travail attendu

- Recharger les deux listes après chaque déplacement.
- Sur le 409 « sélection changée », recharger la sélection et revenir à l'étape de sélection.
- Recharger aussi après un refus.
- Vider les erreurs de clôture à chaque modification réussie et au retour.
- Réinitialiser l'état de sprint et les messages au changement d'équipe.

## DoD

- [ ] Un test Vitest par point, qui monte la vue avec les faux backends.
