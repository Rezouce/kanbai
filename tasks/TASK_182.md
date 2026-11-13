# TASK 182 — Compléter l'audit sur les zones non couvertes

**Origine** : Kanbai.md TASK 077 :
- « Les paramètres et réponses sont documentés » ;
- « Les erreurs possibles sont documentées ».

Voir aussi les TASK 039 et 057. Audit du 2026-11-13.

**Priorité** : mineure.

**Dépend de** : aucune. À lancer de préférence après les TASK 145 à 161, qui modifient ces zones.

## Constat

L'audit du 2026-11-13 a été interrompu par des limites de quota. Trois zones n'ont été vérifiées que partiellement.

1. **`docs/api.md`** : seules les routes, les méthodes HTTP et le champ `version` ont été comparés au code. Le test `ApiDocumentationTest` vérifie seulement que chaque route est mentionnée. Restent à vérifier, pour chaque route :
   - les corps de requête ;
   - les formes de réponse ;
   - les codes d'erreur (y compris les 422 problem+json de `#[MapRequestPayload]`, jamais assertés selon `PROGRESS.md`, TASK 077).
2. **`frontend/src/views/BacklogView.vue` (plus de 900 lignes) et `frontend/src/views/KanbanView.vue`** : ces deux fichiers n'ont pas été relus en entier.
3. **Parcours complets dans un vrai navigateur** : non testés. Les tests Vitest utilisent des faux backends (`frontend/src/testing/fake*Backend.ts`), qui ont déjà divergé du vrai backend à au moins deux endroits (TASK 145 et 175).

## Travail attendu

1. Pour chaque section de `docs/api.md`, comparer le contrat documenté au contrôleur, aux DTO et aux exceptions converties. Corriger la doc, ou signaler le code fautif dans une nouvelle tâche `tasks/TASK_NNN.md`, au même format que celle-ci.
2. Relire `BacklogView.vue` et `KanbanView.vue` contre les DoD des TASK 026, 035, 036, 039, 045 à 054 et 057. Consigner les écarts dans de nouvelles tâches.
3. Lancer l'application réelle sur une base de test isolée :
   - backend : `php -d variables_order=EGPCS -S localhost:8123 -t public` avec `APP_ENV=test` et `TEST_TOKEN` (sinon le serveur intégré ignore les variables d'environnement et utilise la base dev) ;
   - frontend : `npm run build` ;
   - comptes : TASK 144.

   Puis dérouler les parcours :
   1. création d'équipe, de type et de tâche ;
   2. approbations ;
   3. démarrage de sprint ;
   4. statut ;
   5. blocage et déblocage ;
   6. clôture.

   Consigner chaque défaut rencontré.
4. Évaluer l'ajout d'un petit jeu de tests de bout en bout (Playwright) sur ces parcours, pour ne plus dépendre uniquement des faux backends. Le proposer comme tâche séparée si c'est pertinent.

## DoD

- [ ] Chaque route de `docs/api.md` a été vérifiée (corps, réponse, erreurs) ; les écarts sont corrigés ou font l'objet d'une tâche.
- [ ] Les deux vues ont été relues ; les écarts font l'objet de tâches.
- [ ] Le parcours complet a été exécuté dans un navigateur, avec un compte rendu (écarts trouvés ou « aucun »).
