# TASK 180 — Mettre à jour PROGRESS.md

**Origine** : Kanbai.md TASK 077 (documentation exploitable). Processus décrit dans `PROGRESS.md` (« Processus »). Audit du 2026-11-13.

**Priorité** : mineure.

**Dépend de** : aucune.

`PROGRESS.md` est tenu par l'orchestrateur. Cette tâche est la demande explicite de le modifier.

## Constat

`PROGRESS.md` contient des affirmations fausses ou périmées :

- **Ligne 82 (TASK 069).** Elle décrit une navigation « sans router », avec « 7 sections » et un « contenu non branché ». En réalité :
  - le code a un routeur (`frontend/src/router.ts`) ;
  - il compte 9 sections ;
  - toutes les vues sont branchées.
- **Ligne 211 et tableau des TASK 110 à 141.** Ils indiquent « aucune n'est vérifiée », « la suite PHP n'a pas été exécutée » et un statut ⬜ partout. Or la ligne 247 (TASK 142) rapporte 3080 tests verts, et l'audit du 2026-11-13 l'a confirmé : 3080 tests OK, 1 sauté.
- **Ligne 232 (TASK 127).** Elle dit qu'une équipe sans sprint mais avec tâches n'est « non supprimable ni archivable ». C'est faux : le code et `Kanbai.md` §15 la rendent archivable.
- **Ligne 238 (TASK 133).** Elle dit qu'« en production l'envoi est asynchrone ». C'est faux pour les invitations : `src/Service/Invitation/InvitationSender.php:56-81` force le transport `sync` (en-tête `X-Bus-Transport`) et n'invalide l'ancien lien qu'après l'envoi. L'écart reste vrai pour la réinitialisation de mot de passe (voir TASK 176).
- **Ligne 71 (TASK 040).** Le point « À corriger : `TaskBacklogPositionController` attrape `\JsonException` » est toujours vrai ; il est traité par la TASK 174.

## Travail attendu

1. Corriger ces lignes.
2. Passer les TASK 110 à 141 en « vérifié », en référençant l'exécution de la suite. Garder les ⚠️ de décision produit encore ouverts.
3. Ajouter une section « Tâches 144 à 182 (audit du 2026-11-13) » qui renvoie vers `tasks/README.md`.

## DoD

- [ ] Aucune affirmation de `PROGRESS.md` ne contredit le code, sur les points listés ci-dessus.
- [ ] La section des TASK 144 à 182 existe.
