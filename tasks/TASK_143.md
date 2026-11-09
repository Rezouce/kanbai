# TASK 143 — Corriger le suivi d'avancement : statuts vérifiés et traçabilité

**Origine** : audit du 2026-11-09. `PROGRESS.md` marque ✅ des tâches qui contiennent des écarts connus (notes « Ouvert », « choix orchestrateur ») et des tâches 078 à 107 sans hash de commit.

**Priorité** : moyenne (processus).

**Dépend de** : TASK 142 (pour avoir un résultat de tests réel).

## Constat

- Le ✅ de `PROGRESS.md` signifie « commits et tests écrits par le pipeline », pas « conforme à la DoD de Kanbai.md ».
- Des notes « Ouvert » ou « choix » non validés sont présentes alors que la tâche reste ✅.
- Les tâches 078 à 107 n'ont ni hash de commit ni détail de validation.

## Travail attendu

1. Ajouter une colonne ou une légende « Vérifiée » distincte du statut d'implémentation.
2. Repasser en ⚠️ les tâches qui ont une note « Ouvert » ou une décision non validée, avec référence à la tâche de correction (110 à 141).
3. Compléter les hash de commit ou marquer « non tracé » pour les tâches 078 à 107.
4. Ajouter une étape de revue de DoD (par une personne ou un agent qui n'a pas écrit les tests) avant ✅.

## Définition de « terminé » (DoD)

- [ ] La légende de `PROGRESS.md` distingue « implémenté » et « vérifié ».
- [ ] Toute tâche avec une note « Ouvert » est en ⚠️ et renvoie à une tâche 110–141.
- [ ] Les tâches 078 à 107 ont un hash de commit ou la mention « non tracé ».
- [ ] La procédure de revue de DoD est écrite dans la section « Processus » de `PROGRESS.md`.
