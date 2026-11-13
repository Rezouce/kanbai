# TASK 144 — Permettre la création du premier compte

**Origine** : Kanbai.md, TASK 001 (« L'application démarre localement avec une procédure documentée »), TASK 012 et 013. Audit du 2026-11-13.

**Priorité** : bloquante.

**Dépend de** : aucune.

## Constat

Sur une installation neuve, personne ne peut se connecter, donc personne ne peut inviter :
- La seule création de compte passe par l'invitation : `src/Service/Invitation/InvitationAcceptance.php:79` → `src/Service/Developer/DeveloperRegistration.php`.
- `POST /api/invitations` exige une session (`config/packages/security.yaml`, `access_control`).
- Aucune commande ne crée de développeur : `src/Command/` ne contient que `CheckOrphanAttachmentsCommand` et `RegenerateMcpTokensCommand`.
- Aucune migration n'insère de développeur. Le seul `INSERT` concerne `task_type` (`src/Migrations/Version20261102104741.php:33`).
- `README.md` et `docs/deployment.md` ne disent rien sur ce sujet.
- En dev, `MAILER_DSN=null://null` : même une invitation ne produit aucun lien exploitable.

Constaté en lançant l'application : il a fallu appeler `DeveloperRegistration::register()` par script pour pouvoir se connecter.

## Travail attendu

1. Créer une commande console `app:developer:create` (`#[AsCommand]`, dans `src/Command/`) :
   - Elle appelle `DeveloperRegistration::register()`, seul point d'entrée de création : ne pas dupliquer sa logique.
   - Arguments : email et nom.
   - Mot de passe : question masquée en interactif ; en non-interactif, lecture sur l'entrée standard (option `--password-stdin`).
   - Le mot de passe ne passe jamais en argument de ligne de commande, car il apparaîtrait dans la liste des processus (cf. TASK 137).
   - Longueur minimale de 12 caractères (TASK 131, `src/Dto/InvitationAcceptanceRequest.php:20`) : réutiliser la même contrainte, ne pas la recopier.
2. Gérer les erreurs proprement, avec un code de sortie non nul et un message lisible :
   - email dupliqué (`DuplicateEmailException`) ;
   - email ou nom invalide (`ValidationFailedException`) ;
   - mot de passe trop court.
3. Documenter la création du premier compte dans `README.md` (section « Local start ») et dans `docs/deployment.md`.
4. Indiquer aussi dans `README.md` comment voir les emails en dev, par exemple `MAILER_DSN` vers un Mailpit.

## DoD

- [ ] `bin/console app:developer:create alice@example.test Alice`, avec le mot de passe saisi, crée un compte actif doté d'un jeton MCP, qui peut se connecter par `POST /api/login`.
- [ ] Email déjà utilisé, mot de passe trop court ou email invalide : code de sortie ≠ 0 et aucun compte créé.
- [ ] Le mot de passe n'est jamais accepté en argument ni affiché.
- [ ] Un test `KernelTestCase` avec `CommandTester` couvre le succès et les refus.
- [ ] `README.md` et `docs/deployment.md` décrivent l'amorçage.
