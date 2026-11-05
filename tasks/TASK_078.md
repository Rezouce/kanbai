# TASK 078 — Retirer les secrets versionnés et sécuriser la configuration

**Origine** : Kanbai.md, TASK 001 (« Les variables de configuration sensibles ne sont pas versionnées »), section 15 (stockage sécurisé du jeton MCP).

## Constat

Des valeurs sensibles réelles sont suivies par git :

- `.env:57` : `MCP_TOKEN_ENCRYPTION_KEY` est une clé réelle de 32 octets. Elle chiffre tous les jetons MCP au repos (`src/Service/Developer/McpTokenManager.php`). Quiconque a accès au dépôt et à un dump de la base peut déchiffrer les jetons.
- `.env:36` : `DATABASE_URL` contient le mot de passe `!ChangeMe!`.
- `.env.dev:3` : `APP_SECRET` renseigné.
- `.env.test:3-4` : `APP_SECRET` et une seconde clé MCP renseignés.
- `compose.yaml:9` : `POSTGRES_PASSWORD` a pour défaut `!ChangeMe!`.

Atténuations existantes : `.env:53-54` indique « DEV-ONLY DEFAULT » et `docs/deployment.md:31` demande de surcharger la clé en production. Mais rien n'empêche un déploiement qui garde la valeur versionnée.

Le test `tests/Unit/Infrastructure/SensitiveConfigurationTest.php:9-18` vérifie seulement que `/.env.local` figure dans `.gitignore`. Il ne contrôle pas l'absence de secrets dans les fichiers suivis.

## Travail attendu

1. Remplacer dans les fichiers suivis (`.env`, `.env.dev`, `.env.test`, `compose.yaml`) les secrets par des placeholders explicites.
2. Déplacer les valeurs de développement dans `.env.local` et `.env.test.local` (ignorés par git). Documenter la procédure dans `README.md`.
3. Faire échouer le démarrage en environnement `prod` si `APP_SECRET` ou `MCP_TOKEN_ENCRYPTION_KEY` vaut une valeur versionnée ou un placeholder. Le contrôle doit être dans le code (listener ou compilation de config), pas seulement dans la doc.
4. Considérer la clé actuelle comme exposée : la régénérer pour les environnements réels. Comme la clé déjà en base chiffre les jetons existants, prévoir la régénération des jetons MCP (ou une migration de re-chiffrement) et le documenter dans `docs/deployment.md`.
5. Renforcer `SensitiveConfigurationTest` : vérifier qu'aucun fichier suivi ne contient les valeurs connues (liste de secrets par défaut).

## Définition de « terminé » (DoD)

- [ ] Aucun secret réel ni valeur par défaut connue n'est suivi par git (`git ls-files` + test automatisé).
- [ ] Les valeurs de développement sont dans des fichiers ignorés, et le README explique comment les créer.
- [ ] Un démarrage `prod` avec une clé par défaut est refusé, avec un message explicite.
- [ ] La procédure de régénération des clés et des jetons MCP est documentée.
- [ ] Le test de configuration vérifie le contenu suivi, pas seulement `.gitignore`.
- [ ] Les tests existants restent verts.
