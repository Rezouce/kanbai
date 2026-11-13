# TASK 150 — Rendre consultables les équipes archivées dans l'interface

**Origine** : Kanbai.md :
- TASK 018 : « Les tâches d'une équipe archivée restent consultables et modifiables », « L'équipe archivée reste visible dans les historiques » ;
- TASK 055 : « consulter à tout moment les sprints clôturés ».

Audit du 2026-11-13.

**Priorité** : majeure.

**Dépend de** : la décision produit ci-dessous. Interagit avec la TASK 126 (désélection d'une équipe archivée) et les TASK 157 et 158 (filtres).

## Constat

- **Côté API**, tout est conservé et accessible : `GET /api/teams/{id}/backlog`, `/kanban`, `/closed-sprints` et `/sprint-capacity-history` acceptent une équipe archivée.
- **Côté interface**, aucun écran n'y mène :
  - Le sélecteur d'équipe de l'en-tête ne charge que les équipes actives : `fetchTeams()` appelle `GET /api/teams` sans `includeArchived` (`frontend/src/api/account.ts:66-74`, utilisé par `App.vue:41-44`).
  - La TASK 126 désélectionne une équipe archivée.
  - Backlog, Kanban et Sprints clôturés dépendent de l'équipe sélectionnée (`BacklogView.vue:335`, `ClosedSprintsView.vue:14, 95-96`).
  - Le filtre « équipe » (`frontend/src/components/task/useTaskFilterOptions.ts:27`) ne propose pas non plus les équipes archivées.
- **Conséquence** : après archivage d'une équipe, on ne peut plus lister ses tâches ni ses sprints clôturés. Seule l'URL directe `/tasks/:id` reste utilisable.

## Décision à prendre

Comportement par défaut, si personne ne tranche :
- Le sélecteur propose les équipes archivées dans un groupe séparé « Équipes archivées », en mode consultation.
- Pour une équipe archivée, le backlog et les sprints clôturés sont accessibles et les tâches restent modifiables (DoD 018).
- Les actions « Nouvelle tâche » et « Démarrer un sprint » ne sont pas proposées (DoD 018 : l'équipe archivée « n'est plus proposée pour créer des tâches ou démarrer un sprint »).

Il faut aussi décider du sort de la TASK 126 (désélection automatique d'une équipe archivée), sans quoi elle annulerait le choix fait dans le sélecteur : soit elle ne s'applique plus qu'à une équipe archivée pendant qu'elle était sélectionnée, soit elle est retirée.

Consigner ces choix dans `Kanbai.md` §15.

## Travail attendu

1. Charger aussi les équipes archivées pour le sélecteur, via le paramètre `includeArchived` de `GET /api/teams` (vérifier son existence dans `TeamController`).
2. Afficher le groupe « Équipes archivées ». Pour une équipe archivée, masquer les actions de création de tâche et de démarrage de sprint (le backend les refuse déjà).
3. Vérifier le comportement de `PUT /api/me/selected-team` avec une équipe archivée, et ajuster la TASK 126 en conséquence.
4. Ajouter, dans l'historique d'une tâche (`TaskHistory.vue:34`), un lien vers le sprint clôturé concerné : on accède ainsi aux sprints d'une équipe archivée sans avoir à la sélectionner.

## DoD

- [ ] Test Vitest : une équipe archivée est sélectionnable, son backlog et ses sprints clôturés s'affichent, et « Nouvelle tâche » et « Démarrer un sprint » sont absents.
- [ ] Test fonctionnel : `PUT /api/me/selected-team` avec une équipe archivée produit le comportement décidé.
- [ ] La décision est consignée dans `Kanbai.md` §15.
