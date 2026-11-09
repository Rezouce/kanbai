# TASK 135 — Supprimer les fichiers orphelins même en cas de suppression SQL directe

**Origine** : Kanbai.md, TASK 008 (la suppression d'un commentaire supprime définitivement ses pièces jointes), 034 (suppression physique avec fichiers). Audit du 2026-11-09.

**Priorité** : basse (défense en profondeur ; le chemin applicatif est correct).

**Dépend de** : aucune.

## Constat

- La clé `attachment.comment_id` est en `ON DELETE CASCADE` (migration `20261102113048`).
- Le chemin applicatif (`CommentDeletion.php:23-41`) supprime les fichiers après commit : correct.
- Une suppression SQL directe ou un `DELETE` d'un commentaire hors service laisse les fichiers sur disque sans ligne en base.

## Travail attendu

1. Passer la clé à `ON DELETE RESTRICT` (ou `NO ACTION`) pour forcer le passage par le service, ou, si le cascade est conservé, ajouter un listener Doctrine `preRemove` / un job de nettoyage des fichiers orphelins.
2. Préférer l'option `RESTRICT` : une seule source de vérité.
3. Ajouter une commande de contrôle `app:attachments:check-orphans` qui liste les fichiers sans ligne et les ligne sans fichier.

## Définition de « terminé » (DoD)

- [ ] Un `DELETE` SQL direct d'un commentaire portant une pièce jointe échoue, ou la pièce est nettoyée (test d'intégration).
- [ ] La commande de contrôle liste les fichiers orphelins (test).
- [ ] La migration est réversible.
