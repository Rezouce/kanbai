# TASK 123 — Exiger un commentaire pour toute modification de story points à la clôture

**Origine** : Kanbai.md, TASK 053 (commentaire obligatoire pour toute modification des story points lors de la clôture), 052. Audit du 2026-11-09.

**Priorité** : moyenne.

**Dépend de** : aucune.

## Constat

- `src/Domain/Sprint/SprintClosingRule.php:52-56` détecte une modification uniquement sur le **total** (réalisé + restant).
- Un déplacement de points entre « réalisé » et « restant » à total constant ne demande donc aucun commentaire, alors que la spec dit « toute modification ».

## Travail attendu

1. Détecter toute modification d'une des trois valeurs (réalisé, restant, total) par rapport aux valeurs initiales de l'occurrence, pas seulement le total.
2. Si l'une change sans commentaire : refus avec erreur `closing_comment_required` (code existant ou nouveau).
3. Garder le comportement actuel quand aucune valeur ne change.

## Définition de « terminé » (DoD)

- [ ] Réalisé modifié, total inchangé, sans commentaire → refus (test Symfony).
- [ ] Restant modifié seul, sans commentaire → refus (test).
- [ ] Aucune modification, sans commentaire → accepté (non-régression).
- [ ] Modification avec commentaire → accepté et commentaire lié à l'occurrence (non-régression).
- [ ] Règle documentée dans `docs/api.md`.
