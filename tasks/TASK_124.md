# TASK 124 — Filtrer le rapport de réunion et les sprints clôturés par l'équipe d'origine

**Origine** : Kanbai.md, TASK 058 (la vue représente le sprint sélectionné), 055 (sprints clôturés consultables), 057 (filtres équipe). Audit du 2026-11-09.

**Priorité** : moyenne.

**Dépend de** : TASK 117 (si les tâches Done clôturées deviennent figées, le risque baisse mais ne disparaît pas).

## Constat

- `src/Service/Sprint/ClosedSprintConsultation.php:86` filtre par l'équipe **courante** de la tâche.
- `TaskTeamChange.php:24-25` permet de déplacer une tâche dont les sprints sont clôturés.
- Reproduction : tâche T dans le sprint S (équipe A), S clôturé ; déplacer T vers l'équipe B ; `GET /api/sprints/S/meeting-report?team=A` ne retourne pas T alors que `?team=B` retourne T dans le rapport de S.

## Travail attendu

1. Le filtre équipe doit porter sur l'équipe du **sprint** (`sprint.team`), pas sur l'équipe actuelle de la tâche.
2. Vérifier la requête de la vue réunion et des sprints clôturés : tous deux doivent utiliser l'équipe de l'occurrence/du sprint.
3. Ne pas modifier les données historiques.

## Définition de « terminé » (DoD)

- [ ] Après déplacement de T vers B, `?team=A` sur le sprint S clôturé retourne T (test Symfony).
- [ ] `?team=B` ne retourne pas T dans le rapport de S (test Symfony).
- [ ] Même comportement sur la consultation des sprints clôturés (test d'intégration).
- [ ] Test Vitest : les filtres d'équipe de la vue réunion envoient le bon paramètre.
