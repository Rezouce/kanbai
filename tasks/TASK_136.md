# TASK 136 — Remplacer les simulations de concurrence par des tests réels et ajouter un contrôle de version

**Origine** : Kanbai.md, TASK 075 (protection contre les appels simultanés, « une tâche ne peut pas être prise simultanément par deux développeurs », « une équipe ne peut pas avoir deux sprints actifs »). Audit du 2026-11-09.

**Priorité** : moyenne.

**Dépend de** : aucune.

## Constat

- Les tests de concurrence sont des **simulations déterministes** (`tests/Functional/Concurrency/ConcurrentCommit.php`), pas des requêtes réellement parallèles.
- Aucun `#[ORM\Version]` (choix assumé dans `docs/api.md`), donc aucune détection de conflit de lecture-modification-écriture hors verrou.

## Travail attendu

1. Ajouter au moins un test réellement concurrent : deux processus PHP (ou deux requêtes HTTP simultanées) qui prennent la même tâche (`take`) et démarrent le même sprint ; vérifier qu'un seul réussit.
2. Évaluer l'ajout d'un `#[ORM\Version]` sur `Task` pour les modifications de contenu (titre, description, DoD), avec réponse 409 explicite en cas de conflit.
3. Documenter la décision dans `docs/api.md`.

## Définition de « terminé » (DoD)

- [ ] Un test lance deux requêtes concurrentes réelles sur `take` d'une même tâche ; une seule réussit, l'autre reçoit 409 (test d'intégration).
- [ ] Deux démarrages concurrents d'un sprint pour la même équipe : un seul réussit (test d'intégration réel).
- [ ] Décision sur `#[ORM\Version]` documentée, et implémentée si retenue (test de conflit de modification).
- [ ] Les tests concurrents sont exécutés dans la suite CI (ou marqués et documentés si lents).
