# TASK 131 — Limiter les tentatives de connexion et imposer une longueur minimale de mot de passe

**Origine** : Kanbai.md, TASK 012 (sessions sécurisées, identifiants incorrects refusés), 014 et 015 (mot de passe obligatoire). Audit du 2026-11-09.

**Priorité** : haute (sécurité).

**Dépend de** : aucune.

## Constat

- `config/packages/security.yaml` : `json_login` sans `login_throttling`.
- `composer.json` : pas de `symfony/rate-limiter`. Une boucle de `POST /api/login` avec un mauvais mot de passe ne reçoit jamais de 429.
- `src/Dto/InvitationAcceptanceRequest.php:19-21` et `src/Dto/NewPasswordRequest.php:14-16` n'imposent que `NotBlank` : « a » est accepté.

## Travail attendu

1. Installer le composant via Flex : `composer require symfony/rate-limiter` (AGENTS.md : ne pas écrire le bundle à la main).
2. Activer `login_throttling` (ou un `RateLimiter` sur `/api/login`) avec une limite raisonnable et documentée, par couple email + IP.
3. Ajouter une contrainte `Length(min: 12)` (ou valeur validée par le produit) sur la création de compte et la réinitialisation, via `#[Assert\Length]`.
4. Documenter la valeur dans `docs/api.md`.

## Définition de « terminé » (DoD)

- [ ] Après N tentatives échouées, `POST /api/login` renvoie 429 pendant la fenêtre (test Symfony).
- [ ] Un login réussi après la fenêtre fonctionne (test).
- [ ] Un mot de passe trop court est refusé à la création de compte et à la réinitialisation (tests Symfony).
- [ ] La configuration est versionnée, et les valeurs sont documentées.
- [ ] `composer.lock` est à jour et le recipe Flex est accepté dans `symfony.lock`.
