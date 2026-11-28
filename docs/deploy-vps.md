# Deploying on a VPS

The production image is built by GitHub Actions (job `image` in `.github/workflows/ci.yaml`) after tests,
QA and the secret scan pass on `main`, and pushed to `ghcr.io/phildaiguille/phpdociris` (`latest` + `sha-<commit>`).
The VPS never builds: it pulls.

## 1. On the VPS, once

Only the compose files are needed, not the source:

```bash
mkdir phpdociris && cd phpdociris
curl -fsSLO https://raw.githubusercontent.com/PhilDaiguille/PhpDocIris/main/compose.yaml
curl -fsSLO https://raw.githubusercontent.com/PhilDaiguille/PhpDocIris/main/compose.prod.yaml
```

Create `.env` next to them (`chmod 600 .env`). Compose refuses to start while one of the required values is missing:

```dotenv
SERVER_NAME=phpdociris.example.org
SYMFONY_TRUSTED_HOSTS=^phpdociris\.example\.org$
APP_SECRET=<openssl rand -hex 32>
POSTGRES_PASSWORD=<openssl rand -hex 24>
CADDY_MERCURE_JWT_SECRET=<openssl rand -hex 32>
# base64 of config/secrets/prod/prod.decrypt.private.php (on your machine):
# php -r 'echo base64_encode(include "config/secrets/prod/prod.decrypt.private.php");'
SYMFONY_DECRYPTION_SECRET=<...>
GITHUB_CLIENT_ID=<OAuth app of the domain, callback https://phpdociris.example.org/connect/github/check>
ALLOWED_GITHUB_LOGINS=reviewer1,reviewer2
ADMIN_GITHUB_LOGINS=you
AI_NUM_THREADS=<CPU cores - 1>
# Optional: service token (public_repo) for the hourly sync; without it nothing scheduled runs
#GITHUB_TOKEN=
# Only behind another TLS proxy (Traefik, Coolify…): its IP or range
#SYMFONY_TRUSTED_PROXIES=172.16.0.0/12
```

`GITHUB_CLIENT_SECRET` and `GITHUB_TOKEN_ENCRYPTION_KEY` live in the prod secrets vault (in the image, encrypted);
`SYMFONY_DECRYPTION_SECRET` is what opens it. Set them on your machine with
`APP_RUNTIME_ENV=prod bin/console secrets:set GITHUB_CLIENT_SECRET`, commit, and let CI build.

If the package is private (GitHub's default for a new package), log in once with a token that has `read:packages`:
`echo <token> | docker login ghcr.io -u <login> --password-stdin`. Or make the package public in its GitHub settings
(it contains no secret).

## 2. Deploy / update

```bash
docker compose -f compose.yaml -f compose.prod.yaml pull
docker compose -f compose.yaml -f compose.prod.yaml up -d --no-build --wait
```

Migrations run when the `php` container starts. To roll back, pin a previous build:
`PHP_IMAGE=ghcr.io/phildaiguille/phpdociris:sha-<commit> docker compose … up -d --no-build`.

Backups: `database-backup` dumps Postgres every day into the `database_backups` volume (7 days kept);
copy them off the VPS too.
