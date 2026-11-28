# PhpDocIris

Keeps translations of the PHP manual in sync with the English source.
It reads the sync issues of a translation repository (first target: `php/doc-en` → `php/doc-es`), finds which files
and blocks changed in English, proposes an update with a local AI model (Ollama), validates it deterministically,
and opens a pull request **only after a human approved it**.

- Only the blocks that changed in English are rewritten; markup, entities and code are never sent to the model as text to translate.
- Every proposal is checked (tags, entities, identifiers, XML, language, the target repo's style rules) before a human sees it.
- PRs are opened from the reviewer's own fork, on a dedicated branch, never on `master`.

## Getting started

```bash
docker compose build --pull --no-cache
docker compose up -d --wait              # php, worker, database, ollama (+ model download)
docker compose exec php bin/console app:project:init
```

Open `https://localhost` and sign in with GitHub. You need a GitHub OAuth app (callback
`https://localhost/connect/github/check`) with `GITHUB_CLIENT_ID` / `GITHUB_CLIENT_SECRET` in `.env.local`,
and your login in `ALLOWED_GITHUB_LOGINS` (reviewers) or `ADMIN_GITHUB_LOGINS` (also manage projects, glossary,
autonomous mode and failed jobs).

## Docs

- [Roadmap and current state](ROADMAP.md)
- [Contributing](CONTRIBUTING.md)
- [Adding a translation (language)](docs/add-a-language.md)
- [Deploying (Coolify or plain VPS)](docs/deploy-vps.md) (pulls the image CI publishes on ghcr.io)
- [Model benchmarks](docs/benchmarks/)
- Architecture and rules for AI coding agents: [CLAUDE.md](CLAUDE.md), [AGENTS.md](AGENTS.md)
- Docker setup (from the Symfony Docker template): [options](docs/options.md), [production](docs/production.md),
  [TLS](docs/tls.md), [Xdebug](docs/xdebug.md), [troubleshooting](docs/troubleshooting.md)

## License

MIT. The Docker setup comes from [Symfony Docker](https://github.com/dunglas/symfony-docker) by Kévin Dunglas.
