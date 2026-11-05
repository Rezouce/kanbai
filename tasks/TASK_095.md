# TASK 095 — Actions d'approbation dans l'interface

**Origine** : Kanbai.md, TASK 009 (approvals), TASK 038 (actions d'approbation).

**Dépend de** : TASK 106 (détail de tâche), TASK 094.

## Constat

- Le backend est conforme : `POST/DELETE /api/tasks/{id}/approval`, refus pour le créateur, tâche archivée refusée (`src/Controller/Api/TaskApprovalController.php:38-71`).
- `frontend/src/components/task/TaskDetail.vue:121-124` émet `approve` et `withdraw-approval` sans handler.
- Aucun appel `/api/tasks/{id}/approval` dans `frontend/src/api`.

## Travail attendu

1. Dans le détail de tâche : bouton « Approuver » (masqué pour le créateur) et « Retirer mon approbation » (visible seulement si le développeur a approuvé).
2. Afficher le nombre d'approvals requis et obtenus, et les approbateurs (les comptes désactivés restent comptés, avec leur nom).
3. Après action, mettre à jour immédiatement le compteur et le tag Ready for work (la réponse de l'API doit suffire, ou recharger la tâche).

## Définition de « terminé » (DoD)

- [ ] Un développeur peut approuver une tâche dont il n'est pas le créateur.
- [ ] Le créateur ne voit pas le bouton d'approbation (et le backend le refuse).
- [ ] Un développeur peut retirer son propre approval.
- [ ] Le nombre d'approvals et le tag Ready for work sont actualisés immédiatement.
- [ ] Tests Vitest sur les boutons et tests fonctionnels sur le parcours.
