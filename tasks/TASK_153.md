# TASK 153 — Utiliser le contrôle de version et convertir ses conflits en 409

**Origine** : Kanbai.md :
- TASK 075 : « Les transitions concurrentes ne produisent pas de données incohérentes », « Les erreurs de conflit sont retournées de manière explicite » ;
- TASK 136 : contrôle de version.

Audit du 2026-11-13.

**Priorité** : majeure. Des modifications concurrentes sont perdues silencieusement.

**Dépend de** : aucune. À coordonner avec la TASK 148, qui touche les mêmes fichiers frontend.

## Constat

1. **L'interface n'utilise pas le contrôle de version**
   - `Task` porte `#[ORM\Version]` (`src/Entity/Task.php:51-53`).
   - Le JSON de tâche expose `version` (`src/Service/Task/TaskViewFactory.php:96`).
   - `PATCH /api/tasks/{id}` accepte `version` (`src/Dto/TaskUpdateRequest.php:39`) et lève `TaskVersionConflictException` si la version est périmée (`TaskEditing.php:128`).
   - Mais le frontend n'envoie jamais `version` : ni `TaskPatch` ni l'interface `Task` de `frontend/src/api/tasks.ts:19-38, 66-71` ne contiennent ce champ.
   - De plus, `TaskContentEditor.vue:33-38` renvoie à chaque sauvegarde titre, description, DoD et story points, même s'ils n'ont pas changé.

   Scénario : A et B ouvrent la même tâche. A modifie le titre et enregistre. B modifie seulement les story points et enregistre. Le titre de A est écrasé par l'ancienne valeur, sans conflit 409. La réinitialisation des approvals peut aussi être rejouée à tort.

2. **`OptimisticLockException` n'est interceptée nulle part dans `src`**
   - Les chemins qui modifient une tâche sans la recharger sous verrou renvoient donc une 500 au lieu d'une 409 en cas d'écriture concurrente.
   - Exemples :
     - réaffectation de type lors d'une dissociation (`src/Service/TaskType/TeamTaskTypeAssociation.php:140-142`) ;
     - réaffectation de type lors d'une suppression globale (`src/Service/TaskType/TaskTypeGlobalDeletion.php:116-118`) : ces deux services chargent les tâches sans `FOR UPDATE` ;
     - `TaskAttachments::replace`, qui réécrit les références de la description (`rewriteReferences`, l. 121-132).
   - Le rollback est complet, donc aucune donnée n'est corrompue, mais l'erreur n'est pas explicite.

## Travail attendu

1. Frontend :
   - ajouter `version` à l'interface `Task` et à `TaskPatch` ;
   - envoyer la version chargée à chaque PATCH ;
   - n'envoyer que les champs modifiés ;
   - sur un 409 de conflit de version, afficher un message (« La tâche a été modifiée entre-temps ») et proposer de recharger.
2. Backend :
   - convertir `Doctrine\ORM\OptimisticLockException` en 409 explicite, par exemple avec un `#[AsEventListener]` sur `kernel.exception` limité à `/api`, au même format JSON `{error, code}` que `TaskVersionConflictException` ;
   - ou bien verrouiller (`FOR UPDATE`) les tâches réaffectées dans les deux services de types.
3. Documenter le conflit dans `docs/api.md`.

## DoD

- [ ] Test Vitest : le PATCH envoie `version` et seulement les champs modifiés.
- [ ] Test Vitest : un 409 de version affiche le message de conflit.
- [ ] Test fonctionnel : un PATCH avec une version périmée renvoie 409 (test existant à vérifier).
- [ ] Test fonctionnel : une `OptimisticLockException` provoquée dans un chemin de réaffectation renvoie 409 et non 500. Le test de concurrence réelle (`tests/Functional/Concurrency/`) sert de modèle.
