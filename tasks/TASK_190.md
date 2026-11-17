# TASK 190 — Ajouter un petit jeu de tests de bout en bout (Playwright)

**Origine** : audit complémentaire TASK 182 du 2026-11-17, point 4 de son travail attendu. Kanbai.md TASK 077 (fiabilité des parcours).

**Priorité** : mineure.

**Dépend de** : de préférence après TASK 189, dont le point 2 gêne le parcours de création d'équipe.

## Constat

- Les tests Vitest s'appuient sur des faux backends (`frontend/src/testing/fake*Backend.ts`).
- Ces faux backends ont déjà divergé du vrai à plusieurs reprises : TASK 145, TASK 175, et le champ `plannedViolation` (TASK 185).
- Les parcours réels de la TASK 182 ont révélé deux défauts qu'aucun test ne détectait, alors que les suites étaient vertes (TASK 189, points 1 et 2).
- L'évaluation conclut que c'est pertinent : un petit jeu de bout en bout sur le vrai backend comblerait ce trou, pour un coût raisonnable.

## Travail attendu

1. **Installation**
   - Installer `@playwright/test` dans `frontend/` (devDependency) avec Chromium seul.
   - Ajouter un script `npm run e2e`, hors de `npm test`, car il demande le téléchargement d'un navigateur et une base.
2. **Mise en place, à scripter dans `globalSetup` ou un script PowerShell sous `bin/`**
   - Créer et migrer une base isolée : `pwsh bin/test.ps1 -Token _e2e` sur un test trivial, ou `doctrine:database:create` puis `doctrine:migrations:migrate` avec `APP_ENV=test` et `TEST_TOKEN=_e2e`.
   - Créer les comptes avec `app:developer:create <email> <nom> --password-stdin` (TASK 144) : il en faut trois, le créateur d'une tâche ne pouvant pas l'approuver.
   - Construire le frontend : `npm run build`.
   - Lancer le serveur : `php -d variables_order=EGPCS -S localhost:8123 -t public` avec `APP_ENV=test` et `TEST_TOKEN=_e2e`. Sans `variables_order=EGPCS`, le serveur intégré ignore ces variables et utilise la base dev.
   - Prévoir le nettoyage : `pwsh bin/test.ps1 -Token _e2e -Drop`.
3. **Parcours à couvrir, via les `data-testid` existants**
   1. création d'équipe, ajout des membres, association d'un type, création d'un projet et d'une tâche (autocomplétion de projet) ;
   2. deux approbations par deux autres comptes, jusqu'à « Ready for work » ;
   3. démarrage de sprint : sélection, préparation, validation, confirmation ;
   4. changement de statut depuis le menu d'une carte Kanban ;
   5. blocage avec commentaire, puis déblocage avec « M'assigner » ;
   6. clôture : saisie des points, commentaires exigés, vérification, confirmation, puis présence du sprint dans « Sprints clôturés ».
4. **Documentation** : README, section Tests (commande, prérequis, durée).

## DoD

- [ ] `npm run e2e` déroule les six parcours et passe sur `main`.
- [ ] La base et le dossier de stockage du jeton sont supprimés à la fin, même en cas d'échec.
- [ ] Le README documente la commande.
