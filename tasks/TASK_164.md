# TASK 164 — Sélection de sprint : conserver la borne et la revérifier au démarrage

**Origine** :
- Kanbai.md TASK 045 : sélection par borne.
- Kanbai.md TASK 046 : « Le développeur peut revenir à la sélection du backlog. Les valeurs prévisionnelles déjà saisies sont conservées lors du retour ».
- Kanbai.md TASK 049 : « Les règles sont revérifiées au moment réel du démarrage ».

Audit du 2026-11-13.

**Priorité** : mineure.

**Dépend de** : aucune. À coordonner avec la TASK 163 (même service de démarrage).

## Constat

1. **Retour à la sélection.**
   - Les prévisions saisies sont bien conservées.
   - En revanche, le composant de sélection est remonté et la borne repart à vide : l'utilisateur doit recliquer, et « Continuer » reste désactivé en attendant.
   - Références : `frontend/src/views/BacklogView.vue:615-618, 793-798` ; `frontend/src/components/sprint/SprintTaskSelection.vue:21`.
2. **Démarrage réel sans contrôle de la borne.**
   - `POST /api/teams/{id}/sprints` accepte n'importe quel ensemble de tâches Ready du backlog, y compris placées après une tâche non Ready.
   - `src/Service/Sprint/SprintStartValidation.php:65-75` ne vérifie que l'équipe, l'archivage et le statut Done.
   - La règle de borne n'existe que dans les endpoints de prévisualisation et dans le miroir client `selectionBound.ts`.
   - `selectSprintTasks()` (`frontend/src/api/sprints.ts:55`) n'est appelé par aucune vue.
   - Ce cas est atteignable par un réordonnancement concurrent entre la sélection et le démarrage, ou par un appel direct à l'API.

## Travail attendu

1. Conserver la borne, par exemple l'id de la tâche borne, dans l'état de `BacklogView` et la repasser au composant au retour.
2. Au démarrage réel, sous les verrous existants, vérifier avec `SprintSelectionBound` que les tâches envoyées forment bien un préfixe valide du backlog courant :
   - option 1 : envoyer `boundTaskId` au lieu, ou en plus, de la liste ;
   - option 2 : vérifier la liste reçue.
   Refuser avec un message explicite si le backlog a changé.
3. Supprimer `selectSprintTasks()` s'il reste inutilisé, ou l'utiliser.

## DoD

- [ ] Test Vitest : préparation → retour → la borne et la sélection sont toujours actives, et « Continuer » est disponible.
- [ ] Test fonctionnel : démarrer avec une liste qui saute une tâche non Ready est refusé (422 ou 409, à documenter).
