# TASK 166 — Champ story points de l'édition : décimales et message d'erreur

**Origine** : Kanbai.md TASK 028 (« Les valeurs décimales sont acceptées », « Aucun incrément imposé n'est appliqué », « Les valeurs négatives sont refusées »). Audit du 2026-11-13.

**Priorité** : mineure. Non vérifié dans un navigateur, déduit du code.

**Dépend de** : aucune. À coordonner avec les TASK 148 et 153, qui touchent le même composant.

## Constat

1. **Les décimales sont refusées dans le formulaire d'édition.**
   - Le champ est déclaré `type="number" min="0"` sans `step` (`frontend/src/components/task/TaskContentEditor.vue:56`).
   - Le pas par défaut vaut donc 1 : une valeur comme 2.5 est marquée invalide par le navigateur, et la soumission par Entrée peut être bloquée par la validation native (`@submit.prevent` sans `novalidate`).
   - Le formulaire de création a bien `step="any"` (`BacklogView.vue:872`).
2. **Le message d'erreur d'une valeur négative est générique.**
   - Le serveur renvoie un 422 au format problem+json (validation `#[MapRequestPayload]`).
   - `updateTask` (`frontend/src/api/tasks.ts:84-94`) ne lit que `body.error`, qui n'existe pas dans ce format.
   - Le message affiché est donc générique : « HTTP 422 ».

## Travail attendu

1. Ajouter `step="any"` au champ d'édition.
2. Dans le client API, lire aussi les erreurs problem+json : `violations[].title` ou `detail`. Le mieux est de passer par un utilitaire commun aux modules `api/*`, si l'un d'eux sait déjà le faire (cf. clé `field` sur les erreurs 422 de création, TASK 085).

## DoD

- [ ] Test Vitest : saisir 2.5 puis enregistrer envoie `storyPoints: 2.5`.
- [ ] Test Vitest : un 422 problem+json affiche le message de la violation.
