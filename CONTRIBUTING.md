# Contributing

Thanks for helping! PhpDocIris is a Symfony 8 app (PHP 8.5, FrankenPHP, PostgreSQL, Messenger, Ollama) run with Docker Compose.

## Set up

```bash
docker compose up -d --wait
docker compose exec php bin/console doctrine:database:create --env=test
docker compose exec php bin/console doctrine:migrations:migrate -n --env=test
```

After changing PHP code, restart the worker: `docker compose restart worker` (it keeps old classes in memory).

## Before you open a PR

Everything below must pass, in the `php` container:

```bash
bin/phpunit                                          # tests use the fake engine and no real network
bin/console cache:warmup && vendor/bin/phpstan analyse --memory-limit=1G
vendor/bin/rector process --dry-run
vendor/bin/ecs check
vendor/bin/twig-cs-fixer lint templates/
```

A feature needs a test that uses it the way a caller does: an HTTP request for a page, a service call for a service.
Tests can't reach the network: mock `github.client`, `php_doc.client` or `ollama.client`.
Schema changes go through `bin/console make:migration`.

## Rules that are never broken

1. Never push to `main`/`master` of a docs repo; always a dedicated branch.
2. No PR without a human approval.
3. The model never owns the file structure: PHP extracts blocks and rebuilds files, the model only translates text.
4. Tags, attributes, entities, code, function names, URLs and placeholders are never translated.
5. Model output is always validated deterministically.
6. Code depends on `TranslationEngineInterface`, never on one model.
7. Secrets go in the Symfony vault or `.env.local`, never in `.env`.

More detail (architecture, bounded contexts, commands): [CLAUDE.md](CLAUDE.md). What's next: [ROADMAP.md](ROADMAP.md).

## Changing the model

Run the benchmark before and after, and commit the report:

```bash
docker compose exec php sh -c "TRANSLATION_ENGINE=symfony_ai AI_MODEL=qwen3:1.7b bin/console app:ai:benchmark"
```

Cases are real doc-es updates in `tests/fixtures/benchmark/<case>/` (`en-old.xml`, `en-new.xml`, `es.xml`, `case.json`);
add one when you find a file the tool gets wrong.
