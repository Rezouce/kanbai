# TASK 114 — Empêcher la suppression ou le remplacement d'une pièce jointe encore référencée

**Origine** : Kanbai.md, TASK 027 (rich text), 029 (pièces jointes), 031 (réinitialisation), 030 (commentaires). Audit du 2026-11-09.

**Priorité** : haute (perte d'affichage de contenu, incohérence de données).

**Dépend de** : aucune.

## Constat

- Une image ajoutée dans une description (contexte `description`) apparaît dans la section Pièces jointes de la fiche (`AttachmentRepository.php:28-40`, `TaskDetail.vue:150-177`).
- `AttachmentController::delete` → `TaskAttachments::delete` (`TaskAttachments.php:65-75`) ne vérifie pas si le fichier est référencé par le contenu riche.
- `TaskAttachments::replace()` crée un nouvel identifiant ; l'ancien reste référencé.
- À la sauvegarde suivante, `RichTextValidator::checkAttachments` (`RichTextValidator.php:186-220`) renvoie 422 `foreignAttachments` : l'utilisateur ne peut plus enregistrer sa description et l'image est cassée.
- Le test `TaskAttachmentsApiTest.php:433-446` ne couvre que la suppression d'un fichier non référencé.

## Travail attendu

1. Refuser la suppression d'une pièce jointe référencée par la description, le DoD ou un commentaire, avec une erreur explicite (409) listant le contexte qui la référence.
2. Pour le remplacement : soit remplacer l'identifiant dans le contenu riche (le document est mis à jour dans la même transaction), soit refuser ; choisir la première option et la documenter.
3. Ne pas réinitialiser les approvals dans le cas d'une suppression refusée (aucun changement).
4. Conserver la règle TASK 031 : suppression ou remplacement réinitialise les approvals si la tâche est Ready for work et hors sprint actif, uniquement lorsque l'opération réussit.
5. Afficher l'erreur dans l'interface sans perdre la liste des pièces.

## Définition de « terminé » (DoD)

- [ ] Supprimer une pièce référencée par une description renvoie 409 et ne supprime rien (test Symfony).
- [ ] Remplacer une pièce référencée met à jour le contenu riche dans la même transaction ; la description reste enregistrable (test Symfony).
- [ ] Supprimer une pièce non référencée fonctionne comme avant (test existant conservé).
- [ ] Les approvals ne sont pas réinitialisés quand l'opération est refusée (test).
- [ ] L'interface affiche le message d'erreur (test Vitest).
- [ ] Le comportement est documenté dans `docs/api.md`.
