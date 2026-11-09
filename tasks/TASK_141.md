# TASK 141 — Trancher le statut attendu quand les story points prévus sont absents

**Origine** : Kanbai.md, TASK 058 (« statut attendu = In progress si les story points prévus sont inférieurs au total estimé ; Done sinon »). Audit du 2026-11-09. **Décision produit requise**.

**Priorité** : basse.

**Dépend de** : aucune.

## Constat

- `src/Domain/Sprint/ExpectedStatus.php:21-26` renvoie `Done` quand les story points prévus sont absents.
- La spec ne traite pas ce cas. Une tâche sans story points autorisée par la règle type/équipe reçoit donc `Done` comme statut attendu, ce qui peut être trompeur dans la vue réunion.

## Travail attendu

1. Proposer la règle : si pas de story points prévus, le statut attendu est `In progress` si la tâche n'a pas de total estimé, ou `Done` si elle n'a pas de story points **et** n'est pas renseignée au démarrage. À valider.
2. Documenter la règle retenue dans `Kanbai.md` §15 et ajuster `ExpectedStatus`.

## Définition de « terminé » (DoD)

- [ ] La règle est validée et consignée dans `Kanbai.md` §15.
- [ ] `ExpectedStatus` implémente la règle, avec tests unitaires pour chaque cas (avec et sans total, avec et sans prévision).
- [ ] La vue réunion affiche le statut attendu conforme (test Symfony).
