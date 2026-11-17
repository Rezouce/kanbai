# TASK 196 — Concurrence : verrous manquants (blocage, création, édition)

**Origine** : Kanbai.md TASK 075 (« Les règles métier sont revérifiées au moment de l'écriture », « Les erreurs de conflit sont retournées de manière explicite »), TASK 027 et 029 (images et pièces jointes du contenu riche), TASK 020 et 026 (projet de la tâche). Audit de conformité du 2026-11-17.

**Priorité** : mineure (fenêtres étroites).

**Dépend de** : aucune. Même famille que TASK 183 (point 2).

## Constat

1. **Bloquer une tâche supprimée en parallèle répond 500**
   - Où : `src/Service/Task/TaskBlocking.php` (vers la ligne 60) verrouille par `EntityManager::refresh($task, PESSIMISTIC_WRITE)`, qui lève une `EntityNotFoundException` de Doctrine si la ligne a disparu ; `src/Controller/Api/TaskBlockingController.php` (vers les lignes 56 à 70) ne l'attrape pas.
   - Les autres cas d'usage (transition, commentaire, approbation depuis TASK 183) passent par `TaskRepository::lockById()` et répondent 404.
   - Scénario : une tâche de backlog est supprimée physiquement pendant qu'un `POST /api/tasks/{id}/block` attend le verrou de l'équipe.
   - Vérifier aussi les autres usages de `refresh(..., PESSIMISTIC_WRITE)` sur une tâche (`grep -rn "refresh(" src/Service`).
2. **Création de tâche concurrente à la suppression ou à l'archivage de son projet**
   - Où : `src/Service/Task/TaskCreation.php`, `activeProjectById()` (vers la ligne 328) lit le projet sans verrou ; `src/Service/Project/ProjectManagement.php`, `delete()` (vers les lignes 177 à 199) et `archive()` (vers les lignes 202 à 206, sans verrou).
   - Scénario 1 : suppression d'un projet sans tâche pendant qu'une création le vise par `projectId`. L'insertion échoue sur la clé étrangère : 500 et EntityManager fermé, au lieu d'un 422 « unknown project ».
   - Scénario 2 : un archivage concurrent laisse créer la tâche sur un projet tout juste archivé (DoD 020 : « Les projets archivés ne sont pas proposés pour les nouvelles tâches »).
   - À vérifier : une suppression d'équipe concurrente fait probablement échouer le `refresh` de l'équipe à la création (vers les lignes 291 à 298), donc un 500.
   - Même question pour le changement de projet d'une tâche (`PATCH /api/tasks/{id}` avec `projectId`, TASK 148).
3. **Contenu riche validé hors verrou**
   - Où : `src/Service/Task/TaskEditing.php` valide la description et le DoD (`RichTextValidator`, vers les lignes 91 à 96) avant la transaction et les verrous (vers les lignes 118 à 123). `TaskAttachments::delete()` (`src/Service/Attachment/TaskAttachments.php`, vers les lignes 97 à 115) ne vérifie les références que dans l'état enregistré.
   - Scénario : A téléverse l'image X dans la description et enregistre. Le PATCH valide X. Pendant ce temps, B supprime X (pas encore référencée, donc autorisé, fichier effacé). Le PATCH de A prend ensuite les verrous et enregistre une description qui pointe vers un `attachmentId` disparu : image cassée.
   - Vérifier le même schéma pour la création de tâche et les commentaires (validation avant verrou).

## Travail attendu

1. Point 1 : verrouiller par `TaskRepository::lockById()` dans `TaskBlocking` (et les autres usages relevés) et convertir `TaskNotFoundException` en 404 dans le contrôleur.
2. Point 2 : verrouiller la ligne du projet (`PESSIMISTIC_WRITE` ou `PESSIMISTIC_READ`) à la création et au changement de projet, puis revérifier existence et archivage sous ce verrou ; faire de même dans `ProjectManagement::archive()`. Une disparition concurrente répond 422 (projet inconnu) ou 409, jamais 500.
3. Point 3 : refaire la validation du contenu riche sous les verrous (ou la déplacer entièrement sous les verrous), et faire prendre à `TaskAttachments::delete()` le même verrou de tâche que l'édition.

## DoD

- [ ] Test fonctionnel ou d'intégration par point, sur le modèle des tests de `tests/Functional/Concurrency` : suppression concurrente pendant un blocage → 404 ; suppression ou archivage concurrent du projet pendant une création → 422/409 et aucune tâche créée ; suppression concurrente d'une pièce jointe pendant une édition qui la référence → refus explicite, description inchangée.
- [ ] `docs/api.md` à jour pour les codes de réponse.
