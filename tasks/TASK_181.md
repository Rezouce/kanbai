# TASK 181 — Exécuter le test de secrets des sauvegardes et relire la restauration

**Origine** : Kanbai.md TASK 076 (« Une procédure de restauration est documentée », « Un test de restauration est réalisé ») et TASK 137 (mot de passe de base absent des arguments de processus). Audit du 2026-11-13.

**Priorité** : mineure.

**Dépend de** : aucune.

## Constat

- `tests/Integration/Infrastructure/BackupSecretsTest.php` est sauté sur ce poste : PHP, lancé depuis PowerShell, ne trouve pas de `sh` POSIX.
- Ce test vérifie que `DATABASE_URL` et le mot de passe n'apparaissent jamais dans les arguments de processus. Cette protection n'a donc pas été testée lors de la dernière exécution de la suite.
- L'audit n'a relu en détail ni `bin/restore.sh` ni `bin/test-backup.sh`.
- Le test de restauration aller-retour a été exécuté le 2026-11-10 (TASK 137, `PROGRESS.md`). Ses étapes : `sh bin/test-backup.sh`, base de test, conteneur `kanbai-database-1`, avec `MSYS_NO_PATHCONV=1`.

## Travail attendu

1. Exécuter `BackupSecretsTest` dans un environnement qui dispose de `sh` :
   - soit avec PHP lancé depuis Git Bash, en ajoutant `C:\Program Files\Git\usr\bin` au `PATH` de la session PowerShell ;
   - soit dans un conteneur.
   Documenter la commande dans le README, section « Tests ».
2. Si le test ne peut pas trouver `sh` sous Windows alors que Git Bash est installé, le faire chercher aussi dans les emplacements usuels de Git for Windows, plutôt que de le sauter.
3. Relire `bin/restore.sh` et `bin/test-backup.sh`. Vérifier en particulier :
   - l'arrêt sur erreur (`set -eu`) ;
   - la vérification du manifeste SHA-256 avant toute écriture ;
   - la restauration des fichiers et de la base dans le bon ordre ;
   - l'absence de secret dans les arguments ;
   - le comportement si la base cible n'est pas vide.

   Corriger les défauts trouvés.

## DoD

- [ ] `BackupSecretsTest` s'exécute et passe sur le poste Windows de référence (plus de « skipped »).
- [ ] Les défauts éventuels de `restore.sh` et de `test-backup.sh` sont corrigés ou listés, et `sh bin/test-backup.sh` passe.
