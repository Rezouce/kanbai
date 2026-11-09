# TASK 112 — Traduire en français les écrans de sprint et de réunion

**Origine** : Kanbai.md, TASK 058 (vue réunion), 071 (confirmations). Audit du 2026-11-09. Interface en français (filtres, menus).

**Priorité** : moyenne.

**Dépend de** : TASK 111 (même fichiers de confirmation).

## Constat

- `frontend/src/components/sprint/SprintStartValidation.vue:48-50, 69, 74-75` : libellés « Start anyway », « Continue anyway », etc.
- `frontend/src/components/sprint/SprintPreparation.vue:80-87` : libellés anglais.
- `frontend/src/components/sprint/MeetingReportView.vue:37-49` : en-têtes « Project », « Title », « Assignees », etc.
- Les filtres (`TaskFilterBar.vue:32-37`) sont en français : l'interface est incohérente.

## Travail attendu

1. Remplacer tous les libellés anglais des écrans sprint et réunion par leur équivalent français.
2. Vérifier les messages d'erreur renvoyés par l'API et affichés dans ces écrans.
3. Ne pas modifier les identifiants techniques ni les clés d'API.

## Définition de « terminé » (DoD)

- [ ] Aucun libellé anglais dans `SprintStartValidation.vue`, `SprintPreparation.vue`, `MeetingReportView.vue`.
- [ ] Les en-têtes de la vue réunion sont en français et conformes aux colonnes de TASK 058.
- [ ] Recherche dans `frontend/src/components/sprint` ne trouve plus de libellé anglais visible (hors commentaires de code).
- [ ] Tests Vitest mis à jour pour les nouveaux libellés.
