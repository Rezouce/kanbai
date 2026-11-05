# TASK 087 — Pièces jointes : interface, confirmation d'anonymisation et verrou de sprint actif

**Origine** : Kanbai.md, TASK 029 (gestion des pièces jointes), TASK 031 (règles de réinitialisation des approvals), section 14 règles 11 et 18.

## Constat

1. **Interface absente** : `frontend/src/api/attachments.ts` contient la garde de confirmation (`:46`), mais `uploadTaskAttachment` (`:79`) et `replaceAttachment` (`:98`) ne sont appelés nulle part. `ConfirmedAction.vue` n'est utilisé nulle part.
2. **Verrou de sprint actif manquant** : `src/Service/Attachment/TaskAttachments.php` n'applique pas le verrou sprint actif lors de l'ajout (`:44-54`), de la suppression (`:61-70`) ni du remplacement (`:80-108`). `TaskEditing.php:113-115` le fait pour les champs de la tâche. La règle 11 dit « une tâche dans un sprint actif est verrouillée, sauf les exceptions définies » ; les seules exceptions listées (spec l.654 et l.902) concernent les pièces jointes via commentaire.

## Travail attendu

1. Ajouter dans l'interface (panneau de détail, voir TASK 106) : ajout, remplacement et suppression de pièces jointes. Chaque ajout passe par la confirmation d'anonymisation (`ConfirmedAction`) ; une réponse négative annule l'ajout.
2. Backend : vérifier `occurrences->isInActiveSprint()` dans add, delete et replace, et lever `TaskLockedInActiveSprintException` (409). Les pièces jointes via commentaire restent autorisées.
3. Règle d'approvals : l'ajout direct ne réinitialise pas les approvals ; la suppression ou le remplacement les réinitialise seulement si la tâche est Ready for work hors sprint actif (inchangé).
4. Vérifier l'absence de traitement d'anonymisation automatique et l'absence de limite de format.

## Définition de « terminé » (DoD)

- [ ] Une pièce jointe peut être ajoutée à une tâche depuis l'interface.
- [ ] Chaque ajout exige la confirmation d'anonymisation ; une réponse négative empêche l'ajout.
- [ ] Une pièce jointe peut être supprimée ou remplacée depuis l'interface selon les règles de modification.
- [ ] Dans un sprint actif, ajout, suppression et remplacement sont refusés côté backend (409), y compris si l'interface est contournée.
- [ ] Les approvals sont réinitialisés uniquement dans les cas prévus (test d'intégration).
- [ ] Tests Vitest sur la confirmation et tests fonctionnels sur le verrou sprint actif.
