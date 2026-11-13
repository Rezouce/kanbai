# TASK 155 — Confirmer la suppression et l'archivage d'une équipe

**Origine** : Kanbai.md TASK 071 :
- « Les opérations sensibles demandent les confirmations prévues » ;
- « Les confirmations affichent clairement les conséquences » ;
- « Les opérations sont validées côté backend même si le frontend les masque ».

Voir aussi TASK 018. Audit du 2026-11-13.

**Priorité** : majeure.

**Dépend de** : aucune.

## Constat

1. Dans `frontend/src/views/TeamsView.vue`, l'appel part directement au clic, sans `ConfirmedAction` ni affichage des conséquences :
   - ligne 148 : `@click="run(() => archiveTeam(team.id))"` ;
   - ligne 150 : `@click="run(() => deleteTeam(team.id))"`.

   Les autres opérations sensibles passent par une confirmation : tâche, commentaire, pièce jointe, projet, type, blocage, déblocage, sprint et désactivation de développeur.

2. Côté backend, le drapeau `confirmed` n'est exigé que pour la suppression ou l'archivage de tâche, la clôture de sprint, les avertissements de story points et de capacité, et l'anonymisation. Il ne l'est pas pour :
   - l'archivage et la suppression d'équipe ;
   - la suppression de type avec réaffectation ;
   - le blocage et le déblocage.

   Le mécanisme existant (drapeau `confirmed: true` en booléen strict, vérifié après les refus métier) est décrit dans `PROGRESS.md`, TASK 107.

3. Le bloc `team-no-action` (`TeamsView.vue:151-153`) est du code mort. Depuis la TASK 127, une équipe active a toujours `archive` ou `delete` à true.

## Décision à prendre

La phrase « validées côté backend » de la DoD 071 vise-t-elle aussi la confirmation elle-même ?

Choix par défaut : oui pour les opérations irréversibles (suppression d'équipe, suppression de type), non pour celles qui sont réversibles (archivage d'équipe, blocage, déblocage).

Consigner la décision dans `Kanbai.md` §15.

## Travail attendu

1. Dans `TeamsView.vue`, utiliser `ConfirmedAction` pour l'archivage et la suppression, avec leurs conséquences :
   - archivage : l'équipe n'est plus proposée pour créer des tâches ni démarrer un sprint, et ses données sont conservées ;
   - suppression : définitive.
   Réutiliser `consequencesOf` de `components/confirm/sensitiveOperations.ts` en y ajoutant ces deux opérations.
2. Appliquer côté backend la décision prise : exiger `confirmed` sur les routes retenues, et mettre à jour `docs/api.md`.
3. Supprimer le code mort `team-no-action`.

## DoD

- [ ] Test Vitest : un clic sur « Archiver » ou « Supprimer » ouvre une confirmation qui affiche les conséquences.
- [ ] Test Vitest : « Annuler » n'envoie aucune requête.
- [ ] Tests fonctionnels des routes pour lesquelles `confirmed` devient obligatoire (422 sans le drapeau).
- [ ] La décision est consignée dans `Kanbai.md` §15.
