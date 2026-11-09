# TASK 137 — Ne plus passer le mot de passe de base en argument de processus et rejouer le test de restauration

**Origine** : Kanbai.md, TASK 076 (sauvegardes : procédure documentée, test de restauration réalisé). Audit du 2026-11-09.

**Priorité** : moyenne (sécurité + preuve).

**Dépend de** : aucune.

## Constat

- `bin/backup.sh` passe `PGPASSWORD` en option `-e` de `docker exec` : la valeur est visible dans la liste des processus de l'hôte.
- `PROGRESS.md:141` déclare le test `bin/test-backup.sh` OK au 2026-11-05. Il n'a pas été rejoué lors de l'audit.

## Travail attendu

1. Remplacer le passage de `PGPASSWORD` en argument par un fichier `.pgpass` monté en lecture seule, ou par la lecture du mot de passe depuis un fichier protégé.
2. Vérifier qu'aucune commande de `bin/backup.sh` et `bin/restore.sh` n'expose de secret dans `ps` ou l'historique.
3. Relancer `bin/test-backup.sh` sur un environnement propre et consigner le résultat dans `PROGRESS.md`.

## Définition de « terminé » (DoD)

- [ ] `docker exec` ne reçoit plus de mot de passe en argument (vérification par revue du script et test manuel).
- [ ] `bin/test-backup.sh` passe intégralement sur un environnement propre ; le résultat et la date sont consignés dans `PROGRESS.md`.
- [ ] `docs/deployment.md` documente la nouvelle méthode de passage du secret.
