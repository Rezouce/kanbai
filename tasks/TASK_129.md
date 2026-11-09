# TASK 129 — Trancher la contradiction entre TASK 021 et TASK 025 sur la dissociation préalable

**Origine** : Kanbai.md, TASK 021 (« la suppression globale nécessite de dissocier le type de toutes les équipes »), TASK 025 (« le type de remplacement est associé automatiquement aux équipes manquantes »). Audit du 2026-11-09. **Décision produit requise** avant implémentation.

**Priorité** : moyenne.

**Dépend de** : aucune. Bloque TASK 128.

## Constat

- TASK 021 exige de dissocier le type de toutes les équipes avant suppression globale.
- TASK 025 exige que le remplacement soit associé automatiquement aux équipes concernées.
- L'implémentation fait les deux : dissociation implicite (`TaskTypeGlobalDeletion.php:96-97`), association automatique du remplacement (`:88-92`). La spec ne dit pas laquelle prime.

## Travail attendu

1. Proposer la règle par défaut : la dissociation est **implicite** à la suppression globale (les équipes sont dissociées dans la même transaction), et l'association du remplacement est automatique (TASK 025 prime sur la dissociation préalable, car elle décrit le cas réel).
2. Écrire cette règle dans `Kanbai.md` §4 (note sous TASK 021 et TASK 025), après validation.
3. Adapter le code si nécessaire pour qu'il corresponde exactement à la règle validée, et les tests associés.

## Définition de « terminé » (DoD)

- [ ] La règle est validée par le responsable produit et écrite dans `Kanbai.md`.
- [ ] Le code et les tests suivent la règle écrite (test d'intégration de la suppression globale).
- [ ] TASK 128 peut être implémentée sur cette base.
