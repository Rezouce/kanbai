# TASK 107 — Menus contextuels et confirmations : interface et confirmations côté backend

**Origine** : Kanbai.md, TASK 071 (menus contextuels et confirmations), section 14 (validations côté backend).

**Dépend de** : TASK 106 (détail), TASK 092, TASK 096.

## Constat

- Aucun menu contextuel n'existe (voir TASK 093 pour le backlog).
- `frontend/src/components/confirm/ConfirmedAction.vue` n'est importé par aucune vue. `frontend/src/components/confirm/sensitiveOperations.ts` fournit les textes, mais rien ne les utilise.
- Confirmations backend incomplètes (`PROGRESS.md`, ligne 071) : la clôture de sprint n'a pas de paramètre de confirmation côté backend ; la confirmation de suppression n'existe que côté frontend.
- Les opérations listées dans la spec : suppression, archivage, réaffectation, blocage, déblocage, démarrage et clôture de sprint, confirmation d'anonymisation, avertissement de capacité, confirmation de story points manquants. Certaines sont traitées par d'autres tâches (087, 098, 100, 101, 104) ; cette tâche couvre le socle commun et les manques.

## Travail attendu

1. Backend : exiger un drapeau de confirmation explicite pour la clôture définitive d'un sprint et pour la suppression ou l'archivage d'une tâche, refusé (422) si absent. Documenter le drapeau dans `docs/api.md`.
2. Frontend : utiliser `ConfirmedAction` pour toutes les opérations sensibles listées, avec un texte qui énonce clairement les conséquences (depuis `sensitiveOperations.ts`).
3. Menus contextuels : sur les cartes du backlog et du Kanban (clic droit ou bouton « ⋯ » accessible au clavier) pour les actions courantes. Le clic droit du backlog porte aussi le réordonnancement (TASK 093).
4. Les actions annulées ne modifient aucune donnée.
5. Messages d'erreur explicites pour chaque refus métier.

## Définition de « terminé » (DoD)

- [ ] Chaque opération sensible listée demande une confirmation qui affiche ses conséquences.
- [ ] Une annulation ne modifie aucune donnée (test Vitest et test fonctionnel).
- [ ] La clôture de sprint et la suppression exigent un drapeau de confirmation côté backend ; sans lui, refus 422.
- [ ] Les menus contextuels sont accessibles au clavier et à la souris.
- [ ] Les opérations restent validées côté backend même si l'interface les masque.
- [ ] Tests Vitest sur les confirmations et tests fonctionnels sur les drapeaux backend.
