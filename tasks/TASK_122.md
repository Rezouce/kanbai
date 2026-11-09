# TASK 122 — Renseigner le statut d'entrée des tâches ajoutées en cours de sprint

**Origine** : Kanbai.md, TASK 051 (ajout en cours de sprint : le statut courant est conservé ou la tâche entre en To do), 056 (historique : statut initial conservé par sprint), règle transverse 14. Audit du 2026-11-09.

**Priorité** : moyenne.

**Dépend de** : aucune.

## Constat

- `src/Entity/SprintOccurrence.php:112` passe `null` comme statut initial pour les occurrences créées en cours de sprint.
- Pour une tâche jamais sprintée, la tâche passe pourtant en To do (`SprintTaskAddition.php:155-157`) sans que ce To do soit enregistré dans l'occurrence.
- Conséquence : `SprintOccurrenceViewFactory.php:132` renvoie `statusAtStart: null` dans l'historique et la consultation.
- Le test `SprintOccurrenceTest.php:122` fige ce `null`.

## Travail attendu

1. Renseigner `statusAtStart` avec le statut **effectivement** entré dans le sprint (statut courant pour une tâche déjà sprintée, To do pour une tâche jamais sprintée).
2. Vérifier que `statusAtEnd` et les autres champs de l'occurrence restent cohérents.
3. Ne pas modifier les occurrences déjà créées en base sauf via une migration de données explicite, documentée, si des occurrences existent en production (à vérifier).
4. Mettre à jour `SprintOccurrenceTest` pour attendre la valeur réelle.

## Définition de « terminé » (DoD)

- [ ] Une tâche jamais sprintée ajoutée en cours de sprint a `statusAtStart = To do` (test Symfony).
- [ ] Une tâche déjà sprintée ajoutée en cours de sprint a son statut courant (test Symfony).
- [ ] L'historique et la consultation renvoient la valeur (test d'intégration `SprintOccurrenceViewFactory`).
- [ ] La migration éventuelle est réversible et documentée.
