# Enrolment Sync

Laravel application scaffold for the Moodle Enrolment Sync challenge.

## Start the development environment

From the repository root, copy `.env.example` to `.env` if needed and set any
credentials you want to change. Start the services:

```sh
docker compose up --build
# For a fresh .env with an empty APP_KEY, generate it once:
docker compose exec api php artisan key:generate
```

Compose starts PostgreSQL 16, Laravel on <http://localhost:8000>, the Vite
development server on <http://localhost:5173>, and pgAdmin on
<http://localhost:5050>. The PHP container installs Composer dependencies and runs migrations on
startup; the Vite container installs npm dependencies.

The default pgAdmin login is `admin@example.com` / `admin1234`. Add a server
connection in pgAdmin using host `db`, port `5432`, and the configured database
credentials. These defaults are for local development only.

Database and pgAdmin settings are configurable with `DB_USER`, `DB_PASSWORD`,
`DB_NAME`, `PGADMIN_EMAIL`, and `PGADMIN_PASSWORD` in the root `.env` file.
Laravel's `.env.example` also includes host-based connection settings
(`DB_HOST=127.0.0.1`) for running PHP outside Docker.

Stop the containers with `docker compose down`. Persistent PostgreSQL and
pgAdmin data are stored in named volumes.

## Run Laravel commands

Use the PHP container so commands run with PHP 8.4 and the PostgreSQL driver:

```sh
docker compose exec api php artisan test
```

Challenge inputs and conventions are in [starter/enrolment-sync](starter/enrolment-sync/),
including the sample CSV and the full PDF brief in its `docs/` folder.

## Current status

The Laravel application and Docker development environment are initialized.
The enrolment import CLI, API, React interface, and associated tests remain to
be implemented.
