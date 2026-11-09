# TASK 126 — Désélectionner une équipe archivée

**Origine** : Kanbai.md, TASK 069 (l'équipe sélectionnée est visible et conservée entre les connexions), 018 (équipe archivée non proposée pour créer des tâches ou démarrer un sprint). Audit du 2026-11-09.

**Priorité** : moyenne.

**Dépend de** : aucune.

## Constat

- `src/Service/Team/TeamManagement.php:136-148` (archivage) ne retire pas l'équipe de la préférence utilisateur.
- `SelectedTeamController.php:45` accepte une équipe archivée.
- Reproduction : sélectionner T, archiver T, recharger. L'en-tête affiche « Équipe : » vide, le sélecteur affiche « Aucune équipe », mais `/api/me/preferences` renvoie encore l'identifiant de T.
- Déjà signalé dans `PROGRESS.md:78`.

## Travail attendu

1. À la lecture de la préférence (ou à l'archivage), considérer une équipe archivée comme non sélectionnée et réinitialiser la préférence.
2. `SelectedTeamController` doit refuser de sélectionner une équipe archivée (422).
3. L'interface doit afficher un état cohérent : aucune équipe sélectionnée, invitation à en choisir une.

## Définition de « terminé » (DoD)

- [ ] Après archivage de l'équipe sélectionnée, `/api/me/preferences` ne renvoie plus son identifiant (test Symfony).
- [ ] Sélectionner une équipe archivée renvoie 422 (test Symfony).
- [ ] L'en-tête et le sélecteur sont cohérents après rechargement (test Vitest).
- [ ] Le point est retiré de `PROGRESS.md` dans la mise à jour de fin de tâche.
