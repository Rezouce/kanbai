# TASK 081 — Paramètres du compte, jeton MCP et désactivation/réactivation des comptes

**Origine** : Kanbai.md, TASK 016 (paramètres du compte), 017 (désactivation et réactivation), 060 (jeton MCP visible dans les paramètres).

**Dépend de** : TASK 079 (routage), TASK 080 (connexion).

## Constat

- Le backend expose `PATCH /api/me`, `POST /api/me/avatar`, `GET /api/me/settings` (qui renvoie `mcpToken`) et les routes de désactivation/réactivation.
- Aucune page « Paramètres du compte » n'existe. `frontend/src/App.vue:13-21` n'a qu'un libellé, et `frontend/src/api/account.ts` ne lit que `/api/me`, les équipes et les préférences.
- Le jeton MCP n'est affiché nulle part dans l'interface (`src/Controller/Api/AccountSettingsController.php:64`), alors que la spec demande qu'il soit consultable par son propriétaire (TASK 002, 016, 060).
- Aucune action de désactivation ni de réactivation dans l'interface (TASK 017).

## Travail attendu

1. Page « Paramètres du compte » : nom modifiable, avatar remplaçable (aperçu avant envoi), email affiché en lecture seule, jeton MCP affiché en lecture seule avec un bouton « copier ». Pas de champ de mot de passe (conforme TASK 015 : pas de changement direct).
2. Le nouvel avatar doit apparaître partout (liste des développeurs, historiques). Vérifier le cache-buster de l'URL d'avatar après remplacement.
3. Sur la liste des développeurs (ou la fiche d'un développeur), ajouter les actions « désactiver » et « réactiver ». Une désactivation demande une confirmation qui précise les conséquences (sessions invalidées, jeton MCP invalidé, assignations et approvals conservés).
4. Un compte désactivé n'est plus proposé dans les nouvelles listes d'assignation (vérifier l'usage de `/api/developers/assignable` côté interface).

## Définition de « terminé » (DoD)

- [ ] Le nom peut être modifié depuis la page de paramètres.
- [ ] L'avatar peut être remplacé ; le nouvel avatar apparaît immédiatement dans l'interface.
- [ ] L'adresse email est affichée en lecture seule.
- [ ] Le jeton MCP est visible en lecture seule par son propriétaire.
- [ ] Tout développeur peut désactiver un autre compte et réactiver un compte désactivé, depuis l'interface.
- [ ] La désactivation affiche une confirmation expliquant les conséquences.
- [ ] Tests Vitest sur la page et tests fonctionnels sur les actions.
