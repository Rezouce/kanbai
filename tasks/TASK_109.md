# TASK 109 — Sauvegarde cohérente de la base et des fichiers joints

**Origine** : Kanbai.md, TASK 076 (sauvegardes et conservation des données).

## Constat

- `bin/backup.sh:59-73` dump la base puis copie les fichiers sans figer l'application.
- `docs/deployment.md:108-114` reconnaît qu'un fichier supprimé entre le dump et la copie laisse une ligne sans fichier, et compte sur une planification hors heures ouvrées.
- Le DoD demande « sauvegardés de manière cohérente ». La contrainte actuelle repose sur une hypothèse opérationnelle, non sur le script.
- Le test de restauration (`bin/test-backup.sh`) n'a pas été exécuté lors de l'audit. Son succès n'est attesté que par `PROGRESS.md` (ligne 141).

## Travail attendu

1. Choisir une stratégie cohérente et l'implémenter dans `bin/backup.sh` : soit un mode maintenance (les écritures sont suspendues le temps du dump et de la copie, avec vérification), soit une suppression physique des fichiers différée après sauvegarde, soit un snapshot de la base et du stockage pris au même instant.
2. Le script doit vérifier la condition choisie et échouer proprement si elle n'est pas remplie, au lieu de compter sur la planification.
3. Documenter la procédure et la stratégie choisie dans `docs/deployment.md`.
4. Rejouer `bin/test-backup.sh` et enregistrer le résultat dans `PROGRESS.md` (sortie réelle, pas seulement le statut).

## Définition de « terminé » (DoD)

- [ ] La base et les fichiers joints sont sauvegardés de manière cohérente (aucun fichier manquant pour une ligne de la base dans le scénario de suppression concurrente).
- [ ] Le script échoue explicitement si la condition de cohérence n'est pas remplie.
- [ ] La procédure de sauvegarde et de restauration est documentée.
- [ ] Un test de restauration est exécuté et son résultat est consigné.
- [ ] Les données historiques et les tâches archivées sont restaurées par le test.
