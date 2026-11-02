# Kanbai

Internal Kanban / sprint management application (intranet only).

- Backend: Symfony 8.1 (PHP >= 8.4), Doctrine ORM + Migrations, PostgreSQL 16.
- Frontend: Vue 3 + TypeScript SPA built with Vite, in `frontend/`.
- Architecture and conventions: [`docs/architecture.md`](docs/architecture.md).
- Intranet deployment: [`docs/deployment.md`](docs/deployment.md).
- Functional specification: [`Kanbai.md`](Kanbai.md).

## Prerequisites

- PHP 8.4+ with `pdo_pgsql`, `ctype`, `iconv`, `intl`
- Composer 2
- [Symfony CLI](https://symfony.com/download)
- Docker + Docker Compose (for the PostgreSQL database)
- Node.js 22+ and npm

## Local start

```bash
# 1. Database: PostgreSQL 16, exposed on host port 5433 (see compose.override.yaml)
docker compose up -d database

# 2. Backend dependencies
composer install

# 3. Databases + migrations (dev and test)
php bin/console doctrine:database:create --if-not-exists
php bin/console doctrine:migrations:migrate --no-interaction --allow-no-migration
php bin/console doctrine:database:create --if-not-exists --env=test
php bin/console doctrine:migrations:migrate --no-interaction --allow-no-migration --env=test

# 4. Backend server (https://127.0.0.1:8000)
symfony serve -d

# 5. Frontend dev server (http://localhost:5173, proxies /api to the Symfony server)
cd frontend
npm install
npm run dev
```

Open http://localhost:5173: the home page shows the API and database status
returned by `GET /api/health`.

Alternatively run `npm run build` in `frontend/`: the SPA is emitted into
`public/build/` and served by Symfony itself at https://127.0.0.1:8000/.

The default `DATABASE_URL` in `.env` targets the compose database
(`postgresql://app:!ChangeMe!@127.0.0.1:5433/app`). Override anything local in
`.env.local` (git-ignored), never in `.env`. If the Symfony server is not on
`https://127.0.0.1:8000`, set `VITE_API_PROXY_TARGET` in `frontend/.env.local`.

## Schema changes

Always through Doctrine migrations:

```bash
php bin/console make:migration
php bin/console doctrine:migrations:migrate
```

Never use `doctrine:schema:update`.

## Tests

```bash
# PHP (Unit, Integration, Functional) - requires the database container to be up
php bin/phpunit
php bin/phpunit tests/Functional/Health   # a single directory

# Frontend (Vitest + Vue Test Utils + jsdom)
cd frontend
npm test
npm run type-check
```

Each PHP test runs inside a transaction rolled back at the end
(`dama/doctrine-test-bundle`), so tests never leak data. The test database is
`app_test` (Doctrine appends `_test` to the database name in the test env).

Useful checks: `php bin/console lint:container`, `php bin/console lint:yaml config/`,
`php bin/console lint:twig templates/`, `php bin/console debug:router`.
