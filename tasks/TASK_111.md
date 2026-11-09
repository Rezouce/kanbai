# TASK 111 — Câbler les confirmations de démarrage de sprint et des opérations sensibles

**Origine** : Kanbai.md, TASK 071 (menus contextuels et confirmations), 048 (avertissement de capacité), 049 (story points manquants), 025 (réaffectation de type). Audit du 2026-11-09.

**Priorité** : haute.

**Dépend de** : TASK 110 (pour la vue détail, si besoin).

## Constat

- `frontend/src/components/sprint/SprintStartValidation.vue:79` lance le démarrage du sprint sans prompt de conséquences.
- `frontend/src/components/confirm/sensitiveOperations.ts:53-111` définit les opérations `start-sprint`, `capacity-warning`, `missing-story-points` et `reassign-type`, mais aucune n'est appelée (vérifié par recherche).
- Le backend exige bien une confirmation (`SprintStart.php:185-187`) : l'absence de prompt se traduit par une erreur brute ou un envoi sans confirmation explicite.

## Travail attendu

1. Avant le démarrage d'un sprint, afficher une confirmation via `ConfirmedAction` listant : le nom du sprint généré, le nombre de tâches, le total prévisionnel, et la date/heure de démarrage.
2. Si des tâches sans story points sont autorisées par la règle type/équipe, utiliser `missing-story-points` avec la liste des tâches concernées.
3. Si l'avertissement de capacité est déclenché, utiliser `capacity-warning` avec l'écart en pourcentage ; la confirmation doit être explicite (TASK 048).
4. Pour la réaffectation d'un type (TASK 024/025), utiliser `reassign-type` avec le périmètre choisi et le nombre de tâches touchées.
5. Supprimer les entrées de `sensitiveOperations.ts` qui ne seraient pas utilisées après cette tâche.
6. Ne pas envoyer la confirmation au backend tant que l'utilisateur n'a pas validé ; annulation = aucune requête.

## Définition de « terminé » (DoD)

- [ ] Le démarrage d'un sprint affiche une confirmation avec les conséquences (tâches, total, nom du sprint).
- [ ] Une tâche sans story points autorisée déclenche `missing-story-points` avec la liste.
- [ ] Un avertissement de capacité déclenche `capacity-warning` et n'envoie la requête qu'après confirmation.
- [ ] La réaffectation de type affiche `reassign-type` avant envoi.
- [ ] Annuler ne modifie aucune donnée (test : aucune requête `POST` émise).
- [ ] Chaque opération de `sensitiveOperations.ts` est appelée depuis au moins un composant, ou supprimée (test qui vérifie la liste).
- [ ] Tests Vitest sur `SprintStartValidation.vue` et `ConfirmedAction` pour chaque cas.
