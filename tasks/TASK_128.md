# TASK 128 — Lister dans l'avertissement de suppression globale les équipes qui recevront le remplacement

**Origine** : Kanbai.md, TASK 025 (l'utilisateur est averti que toutes les tâches seront affectées ; le type de remplacement est associé automatiquement aux équipes manquantes). Audit du 2026-11-09.

**Priorité** : moyenne.

**Dépend de** : TASK 129 (règle de dissociation préalable).

## Constat

- `src/Service/TaskType/TaskTypeGlobalDeletion.php:50-53` construit l'impact avec `findTeamsForType` (`src/Repository/TeamTaskTypeRepository.php:90-103`), qui ne renvoie que les équipes ayant une **association** avec le type.
- `:88-92` crée pourtant une association du remplacement pour les équipes qui n'ont que des **tâches** de ce type.
- Ces équipes ne sont donc pas listées dans l'avertissement (`TaskTypeController.php:100-108`, `TaskTypesView.vue:267-274`), alors qu'elles reçoivent le remplacement.
- Reproduction : type utilisé par une tâche de l'équipe B sans association à B ; l'impact n'affiche pas B, mais B reçoit le remplacement.

## Travail attendu

1. Calculer l'impact sur l'union des équipes ayant une association **ou** une tâche de ce type.
2. Retourner dans la réponse d'impact la liste des équipes qui recevront une association automatique, et le nombre de tâches par équipe.
3. Afficher cette liste dans `TaskTypesView.vue` avant confirmation.

## Définition de « terminé » (DoD)

- [ ] L'impact liste les équipes avec association et les équipes avec tâches sans association (test Symfony).
- [ ] L'interface affiche ces équipes et le nombre de tâches réaffectées (test Vitest).
- [ ] Le total des tâches affichées égale le nombre réellement réaffecté après suppression (test d'intégration).
