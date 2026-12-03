# Deploying on a VPS

The production image is built by GitHub Actions (job `image` in `.github/workflows/ci.yaml`) after tests,
QA and the secret scan pass on `main`, and pushed to `ghcr.io/phildaiguille/phpdociris` (`latest` + `sha-<commit>`,
public package). The server never builds: it pulls.

## Environment variables

Compose refuses to start while a required one is missing. Secrets are plain env vars: a real env var wins over
the Symfony secrets vault, so nothing has to be initialised in the vault for production.

| Variable | Value |
|---|---|
| `SYMFONY_TRUSTED_HOSTS` | regex of the domain, e.g. `^phpdociris\.example\.org$` |
| `APP_SECRET` | `openssl rand -hex 32` |
| `POSTGRES_PASSWORD` | `openssl rand -hex 24` |
| `CADDY_MERCURE_JWT_SECRET` | `openssl rand -hex 32` |
| `GITHUB_CLIENT_ID`, `GITHUB_CLIENT_SECRET` | GitHub OAuth app **of the prod domain**, callback `https://<domain>/connect/github/check` |
| `GITHUB_TOKEN_ENCRYPTION_KEY` | `openssl rand -hex 32`. **Never change it**: the reviewers' stored tokens would become unreadable (they'd have to log in again) |
| `ADMIN_GITHUB_LOGINS` | your login (projects, glossary, autonomous mode, failed jobs) |
| `ALLOWED_GITHUB_LOGINS` | other reviewers, comma-separated (optional) |
| `AI_NUM_THREADS` | number of vCPUs (default 2): Ollama runs at low CPU priority (`cpu_shares`), the site stays first |
| `OLLAMA_MEM_LIMIT` | RAM cap of Ollama (default `2560m`: qwen3:1.7b needs ~2 GB with the 8k context) |
| `GITHUB_TOKEN` | optional service token (`public_repo`) for the hourly sync; without it nothing scheduled runs |

Small VPS (2 vCPU / 4 GB, tested sizing): qwen3:1.7b ≈ 2 GB while loaded (freed after 10 min idle), php + worker +
Postgres ≈ 0.4 GB. If Coolify runs on the same server it takes its share too: add a 2 GB swap file as a safety net,
or switch to `AI_MODEL=qwen2.5:1.5b` (≈ 1.4 GB, slower).

## Coolify

1. New resource → **Docker Compose**, from this repository, compose file `compose.coolify.yaml`
   (standalone: no build, no published ports, Caddy in plain HTTP behind Coolify's Traefik).
2. Give the **php** service your domain with port 80: `https://phpdociris.example.org:80`.
3. Fill the environment variables above, plus `DEFAULT_URI=https://phpdociris.example.org`.
   `SYMFONY_TRUSTED_PROXIES` defaults to `private_ranges` (Traefik on Coolify's network): keep it, or OAuth
   would build an `http://` callback that GitHub rejects.
4. Deploy. After each green CI run on `main`, redeploy to pull the new `latest`.

## Plain VPS (Docker Compose)

Only the compose files are needed, not the source:

```bash
mkdir phpdociris && cd phpdociris
curl -fsSLO https://raw.githubusercontent.com/PhilDaiguille/PhpDocIris/main/compose.yaml
curl -fsSLO https://raw.githubusercontent.com/PhilDaiguille/PhpDocIris/main/compose.prod.yaml
```

Put the variables in a `.env` next to them (`chmod 600 .env`), plus `SERVER_NAME=phpdociris.example.org`
(Caddy gets the certificate itself). Then, to deploy or update:

```bash
docker compose -f compose.yaml -f compose.prod.yaml pull
docker compose -f compose.yaml -f compose.prod.yaml up -d --no-build --wait
```

## Both

Migrations run when the `php` container starts. To roll back, pin a previous build:
`PHP_IMAGE=ghcr.io/phildaiguille/phpdociris:sha-<commit>`.

Backups: `database-backup` dumps Postgres every day into the `database_backups` volume (7 days kept);
copy them off the server too.
