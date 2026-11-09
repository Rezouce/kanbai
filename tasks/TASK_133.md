# TASK 133 — Ne pas invalider le lien précédent avant l'envoi réussi du nouveau

**Origine** : Kanbai.md, TASK 013 (renvoi d'invitation invalide l'ancien lien), 015 (lien de réinitialisation à usage unique). Audit du 2026-11-09.

**Priorité** : moyenne.

**Dépend de** : aucune.

## Constat

- `src/Service/Invitation/InvitationSender.php:55-77` et `src/Service/PasswordReset/PasswordResetRequester.php:50-71` : le nouveau jeton est enregistré et l'ancien invalidé **avant** l'envoi de l'e-mail.
- Si le mailer échoue, l'ancien lien ne fonctionne plus et le nouveau n'est jamais communiqué.
- Les demandes de réinitialisation passent par Messenger en asynchrone (`src/Message/RequestPasswordReset.php:13`, transport doctrine). Sans worker `messenger:consume`, aucun e-mail n'est envoyé ; ce prérequis n'est pas documenté dans le déploiement.

## Travail attendu

1. Pour l'invitation : envoyer l'e-mail, puis, uniquement si l'envoi réussit, invalider l'ancien jeton (ou utiliser une transaction avec compensation). Si l'envoi échoue, l'ancien lien reste valide et l'erreur est remontée.
2. Pour la réinitialisation : même principe, ou documenter que l'échec est acceptable car l'utilisateur peut redemander.
3. Documenter dans `docs/deployment.md` le worker Messenger requis et la commande de lancement.

## Définition de « terminé » (DoD)

- [ ] Renvoi d'invitation avec mailer en échec : l'ancien lien reste utilisable (test Symfony avec transport en échec simulé).
- [ ] Renvoi avec succès : l'ancien lien est invalidé (non-régression).
- [ ] Idem pour la réinitialisation (test).
- [ ] `docs/deployment.md` indique le worker Messenger et les conséquences s'il est arrêté.
