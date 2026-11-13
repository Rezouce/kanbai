# TASK 173 — Durcissements de sécurité

**Origine** :
- Kanbai.md TASK 012 (« Les sessions sont sécurisées »).
- TASK 015 (réinitialisation du mot de passe).
- §15 (« Le jeton MCP doit être stocké de manière sécurisée […] sans le journaliser »).

Audit du 2026-11-13.

**Priorité** : mineure. L'application est réservée à l'intranet.

**Dépend de** : aucune.

## Constat

1. **Pas de limitation de débit sur la réinitialisation.**
   - `POST /api/password-resets` est public et non limité (`src/Controller/Api/PasswordResetController.php:32-43`). Seul `login_throttling` est configuré dans `config/packages/security.yaml`.
   - N'importe qui peut donc envoyer un nombre illimité d'emails à n'importe quel compte actif.
   - Chaque demande invalide le lien précédent : le titulaire ne peut pas utiliser son lien tant que l'envoi continue.
2. **Session trop riche.**
   - `Developer` n'implémente pas `__serialize()` (`src/Entity/Developer.php`).
   - L'objet complet est donc écrit dans le stockage de session (`var/sessions`) : hash du mot de passe, `mcpTokenHash`, `mcpTokenEncrypted` et entité `selectedTeam`.
   - Symfony recommande de remplacer le hash par son crc32c (docblock de `vendor/symfony/security-core/User/PasswordAuthenticatedUserInterface.php:24-30`).
   - `Developer::isEqualTo()` (TASK 017) devra rester correct après ce changement.
3. **Cookie `Secure` derrière un reverse proxy.**
   - `framework.session` garde ses valeurs par défaut (`cookie_secure: auto`), et `trusted_proxies` n'est ni configuré ni documenté dans `docs/deployment.md`.
   - Derrière un reverse proxy qui termine le TLS, le cookie de session part donc sans l'attribut `Secure`.
4. **Jeton MCP stocké par le profiler en dev.**
   - Le profiler est actif pour `/mcp` et stocke les en-têtes, dont `Authorization: Bearer <jeton MCP>`, dans `var/cache/dev/profiler`.
   - Non vérifié à l'exécution.

## Travail attendu

1. Limiter `POST /api/password-resets` par email et par IP avec `symfony/rate-limiter`, installé par `composer require` (vérifier s'il est déjà présent, car `login_throttling` l'utilise). La réponse reste 202 pour ne pas permettre l'énumération des comptes.
2. Implémenter `__serialize()` / `__unserialize()` sur `Developer`. Ne garder que l'id, l'email, le hash réduit (crc32c), l'état actif et ce qu'exige `isEqualTo`.
3. Documenter `TRUSTED_PROXIES` dans `docs/deployment.md` et le brancher via `framework.trusted_proxies: '%env(TRUSTED_PROXIES)%'`, avec une valeur par défaut vide.
4. En dev, exclure `/mcp` du profiler (`framework.profiler.only_exceptions`, ou un `request_matcher` dédié), ou masquer l'en-tête `Authorization`.

## DoD

- [ ] Test fonctionnel : au-delà de N demandes de réinitialisation en une minute pour un même email, aucun nouvel email n'est envoyé et la réponse reste 202.
- [ ] Test : la session sérialisée ne contient ni le hash complet, ni `mcpToken*`.
- [ ] Test : la désactivation invalide toujours la session (tests TASK 017 verts).
- [ ] `docs/deployment.md` documente `TRUSTED_PROXIES`.
- [ ] Le jeton MCP n'apparaît plus dans les profils dev de `/mcp`.
