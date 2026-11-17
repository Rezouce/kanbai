# TASK 191 — Sessions et mots de passe : fermer les derniers accès indus

**Origine** :
- Kanbai.md TASK 017 (« La désactivation invalide immédiatement les sessions existantes »).
- TASK 015 (lien de réinitialisation utilisable une seule fois).
- TASK 014 et 015 (« Le mot de passe est obligatoire »).

Audit de conformité du 2026-11-17.

**Priorité** : majeure (point 1), mineure (points 2 et 3).

**Dépend de** : aucune.

## Constat

1. **Une session ouverte avant une désactivation redevient valide après la réactivation**
   - Où : `src/Entity/Developer.php`, `isEqualTo()` (vers la ligne 200) et `__serialize()` (vers la ligne 233) ; `src/Service/Developer/AccountActivation.php` ne fait que basculer `active`.
   - La session n'est jamais détruite et aucune version de session n'est incrémentée. Le refus repose seulement sur la comparaison entre l'état `active` sérialisé en session (`true` au login) et l'état en base.
   - Pendant la désactivation, la session est refusée. Après réactivation, la base revaut `true` : la comparaison redevient vraie. Le jeton n'est retiré de la session que si une requête arrive pendant la désactivation.
   - Scénario : A est connecté et laisse son poste. B désactive A (par exemple après une compromission). C réactive A plus tard. Le cookie d'origine, inutilisé entre-temps, redonne l'accès sans nouvelle connexion.
   - La fenêtre dépend du ramasse-miettes des sessions (handler natif, `gc_maxlifetime` non configuré).
2. **Lien de réinitialisation stocké en clair dans la file Messenger**
   - Où : `src/Service/PasswordReset/PasswordResetRequester.php` (vers les lignes 56 à 67) ; `config/packages/messenger.yaml` route `SendEmailMessage` vers `async` (`doctrine://default`), avec un transport `failed` en base.
   - Le jeton n'est stocké qu'en hash SHA-256 dans `password_reset_token`, mais l'email sérialisé (contexte `resetUrl`) reste dans `messenger_messages` en attendant le worker, et sans limite de durée dans la file `failed` en cas d'échec.
   - Scénario : un accès en lecture à la base (sauvegarde, accès SQL) suffit pour récupérer l'URL `/reset-password/<jeton>` d'une demande en attente, valable une heure.
   - Non observé en base : déduit du code.
   - Les invitations sont envoyées en `sync` (TASK 133) et ne sont pas concernées ; vérifier tout autre email porteur d'un jeton.
3. **Mot de passe fait seulement d'espaces accepté par l'API**
   - Où : `src/Dto/InvitationAcceptanceRequest.php` et `src/Dto/NewPasswordRequest.php` (`#[Assert\NotBlank]` sans `normalizer`), contre `frontend/src/views/AcceptInvitationView.vue:36` et `frontend/src/views/ResetPasswordView.vue:31` (`password.trim() === ''`).
   - L'API accepte un mot de passe de 12 espaces, que l'interface refuse. `docs/api.md` précise « not trimmed », ce qui reste vrai pour la valeur stockée : seule la règle « non vide » diverge.

## Travail attendu

1. Point 1 : invalider réellement les sessions à la désactivation. Pistes :
   - un compteur ou une date de « version de session » sur `Developer`, incrémenté à la désactivation (et au changement de mot de passe), sérialisé en session et comparé dans `isEqualTo()` ;
   - ou comparer la date de dernière désactivation à la date d'authentification.

   La réactivation ne doit pas restaurer les sessions antérieures. Migration Doctrine si une colonne est ajoutée.
2. Point 2 : ne plus persister l'URL de réinitialisation en clair. Pistes : envoyer cet email en `sync` (comme les invitations, TASK 133), ou purger le message après envoi et exclure la file `failed` pour ce type de message. Garder la garantie actuelle : seul le dernier lien envoyé est valide, et un échec d'envoi ne casse pas le lien précédent. Consigner le choix dans `Kanbai.md` §15.
3. Point 3 : `#[Assert\NotBlank(normalizer: 'trim')]` sur le mot de passe des deux DTO (la valeur stockée reste non « trimée »).

## DoD

- [ ] Test fonctionnel : connexion de A, désactivation puis réactivation de A sans requête intermédiaire de sa session ; la requête suivante avec l'ancien cookie répond 401 et une nouvelle connexion fonctionne.
- [ ] Les tests existants de TASK 017 et TASK 173 restent verts.
- [ ] Test : après une demande de réinitialisation, aucune ligne de `messenger_messages` ne contient le jeton en clair (ou décision contraire consignée en §15).
- [ ] Tests fonctionnels : un mot de passe de 12 espaces répond 422 à la création de compte et à la réinitialisation.
- [ ] `docs/api.md` à jour.
