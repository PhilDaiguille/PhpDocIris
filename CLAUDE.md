# CLAUDE.md — PhpDocIris

@AGENTS.md

## What this is
**Translation Agent**: an open-source tool that keeps multilingual documentation in sync.
It reads GitHub sync issues (first target: `php/doc-en` → `php/doc-es`), finds which source
changes matter, translates with a **swappable** engine (local Ollama by default), validates the
result deterministically, and prepares a PR **only after human review**.
Translation is one feature; the product is *detecting drift and preparing reliable PRs*.

## Stack (actual versions — trust `composer.json`, not the original plan)
Symfony **8.2**, PHP **8.5** (FrankenPHP + Caddy, Mercure built in), Doctrine ORM + PostgreSQL 17,
Messenger (Doctrine transport) + Scheduler, Workflow, Lock, HttpClient, Process,
Symfony AI 0.15 (`symfony/ai-bundle` + `symfony/ai-ollama-platform`, **no** agent component),
Twig + Symfony UX (Stimulus, Turbo, Twig/Live Components, UX Icons) + Tailwind v4 via
`symfonycasts/tailwind-bundle` (AssetMapper, no Node), Security with GitHub OAuth
(`knpuniversity/oauth2-client-bundle`), PHPUnit 13 + DAMA test bundle; QA: PHPStan 2 (doctrine/phpunit/symfony extensions), Rector 2, ECS, twig-cs-fixer.

## Bounded contexts (`src/`)
| Context | Owns | Key code |
|---|---|---|
| `Shared/` | cross-cutting infra | `Infrastructure/Security/` (GitHub OAuth, allowlist) |
| `Repository/` | projects (source/target repo + languages), Git & GitHub access | `Domain/Entity/Project`, `UI/Command/InitProjectCommand` |
| `Synchronization/` | issues, file changes, diff, parsers | `Domain/Entity/SynchronizationIssue` (workflow), `FileChange`, `Application/Query/DashboardStats` |
| `Translation/` | file proposals, glossary, runs, engines | `Domain/Service/TranslationEngineInterface`, `Infrastructure/TranslationEngine/*`, `Application/Service/FileUpdater`, `NewFileTranslator`, `Domain/Repository/GlossaryRepositoryInterface` |
| `PullRequest/` | branches, commits, PRs | `Domain/Entity/PullRequest` (refuses `main`/`master`) |
| `Controller/`, `Twig/Components/` | thin web layer | Dashboard, Issue, Review, Security |

Layers per context: `Domain/` (entities, value objects, interfaces — no framework services),
`Application/` (messages, handlers, queries), `Infrastructure/` (Doctrine, Symfony AI, Git, GitHub),
`UI/` (console commands). Doctrine mappings are declared per context in `config/packages/doctrine.yaml`.

## Golden rules (never break these)
1. **Never touch `main`/`master`** of a docs repo: always a dedicated branch (`PullRequest` enforces it).
2. **Human approval before publishing**: `synchronization_issue` workflow only allows `publish` from `approved`.
3. **The LLM never owns file structure**: parsers/PHP extract segments and rebuild files; the model only translates text.
4. **Never translate identifiers**: tags, attributes, entities, code, function/var names, URLs, paths, placeholders (see `prompts/translator.md`).
5. **Validate deterministically** (XML well-formedness, Markdown structure, preserved IDs) — never trust model output blindly.
6. **No single-model dependency**: code depends on `TranslationEngineInterface` only.
7. **No useless re-translation**: only blocks changed in EN are sent to the model (`UpdateRegionFinder`); output equal to the old block (modulo line breaks) keeps the original text.
8. **Isolate Git working copies**: one directory per run, guarded by `LockFactory` — never a hand-made lock file.
9. Secrets go in the vault (`bin/console secrets:set`) or `.env.local`, never in `.env`. User tokens are only stored encrypted.

## AI configuration
- `.env`: `AI_MODEL` (default `qwen3:1.7b`), `AI_ENDPOINT`, `AI_TEMPERATURE`, `AI_THINK` (false = skip Qwen3 reasoning), `AI_TIMEOUT` (scoped `ollama.client`), `TRANSLATION_ENGINE` (`symfony_ai` | `fake`).
- Default model `qwen3:1.7b` (`app:ai:benchmark`, `docs/benchmarks/`: all blocks applied, ~2–6 s/block on CPU). qwen3:4b: slower and often answers in English.
  2026-12-03 run (6 cases, 9 blocks, after the entity fix below): qwen3:1.7b 9/9 in 8 s, 2.0 GB RAM = kept; qwen2.5:1.5b 9/9 in 14 s, 1.4 GB
  (the lightest option, its invented markup is now rejected by `MarkupValidator`); granite4:tiny-h 8/9 at 4.7 GB; granite4:micro, ministral-3:3b,
  gemma3:4b, llama3.2:3b: slower and heavier for no gain.
  Successors tried: qwen3.5:0.8b 8/9 2.3 GB, qwen3.5:2b 7/9 3.4 GB, qwen3.5:4b 8/9 49 s 4.3 GB (multimodal, heavier); qwen3.6 starts at 27B.
- Fewer model calls (where the time goes: ~2 s model load after idle, ~4 ms/prompt token, ~16 ms/generated token, cached system prompt):
  EN whitespace-only changes keep the translation, and an identical block in several files of one issue is translated once
  (`FileUpdater::$done`, emptied per Messenger message by `kernel.reset`).
- A missing entity written as a bare word ("string" for `&string;`) is put back by `FileUpdater::restoreEntities()` before validation.
- Same type, two spellings: `<type>array</type>` ≡ `&array;` (and `<constant>null</constant>` ≡ `&null;`) for `MarkupValidator`.
  A tag renamed by EN (`<para>` → `<simpara>`) is renamed in the answer (`FileUpdater::renameTags()`).
  A block where EN added paragraphs/rows is split by PHP and translated part by part when the model merges them.
- `UpdateRegionFinder` aligns EN-old/EN-new with the full line diff (not anchors: twin changelog rows got paired) and slides
  inserted blocks to their XML boundaries (`<row>…</row>`, not `<entry>…</row><row>`). The old anchor alignment silently dropped added paragraphs.
- CSS is loaded with `<link>` in `base.html.twig`, never `import '….css'` in JS: AssetMapper makes it a `data:` module the CSP blocks, killing all JS
  (Live Components, Mercure…). importmap scripts carry `data-turbo-eval="false"` (a Turbo visit would re-run them with a stale nonce).
- EN blocks without prose (e.g. a sentence replaced by an entity) are copied without calling the model (`FileUpdater`).
- Ollama runs lean (`compose.yaml`): 1 model loaded, unloaded after 10 min idle, q8 KV cache + 8k context, `cpus: AI_NUM_THREADS`.
  qwen2.5:1.5b invented markup, qwen3:0.6b reflows lines, gemma3:1b answered in English (now caught by `MarkupValidator`).
- `AI_NUM_THREADS` (default 4) is critical: llama.cpp uses all cores by default and, in Docker/VPS, generation drops to ~0.5 tok/s (vs ~90).
- Change model on the same provider: only `AI_MODEL` (then `docker compose run --rm ollama-pull`).
- Change provider: add the platform in `config/packages/ai.yaml` and point `SymfonyAiTranslationEngine`'s `#[Autowire(service: …)]` at it.
- System prompt: `prompts/translator.md`. Engine selection: `ConfiguredTranslationEngine` (locator keyed by `TRANSLATION_ENGINE`).

## Commands
```bash
docker compose up -d --wait                         # php, worker, database, ollama (+ one-shot ollama-pull)
docker compose exec php bin/console app:project:init            # php/doc-en → php/doc-es
docker compose exec php bin/console app:translate:test "Hello world" --to=es
docker compose exec php sh -c "TRANSLATION_ENGINE=symfony_ai AI_MODEL=qwen3:1.7b bin/console app:ai:benchmark"  # versioned report in docs/benchmarks/
docker compose exec php bin/console tailwind:build --watch      # CSS in dev
docker compose exec php bin/phpunit                              # tests (engine = fake)
docker compose restart worker                                    # after any PHP change: the long-running consumer keeps old classes in memory
docker compose exec php bin/console make:migration && docker compose exec php bin/console doctrine:migrations:migrate
vendor/bin/php-cs-fixer fix
```

## Code quality tools (dev deps — run in the `php` container, all must pass before a change is done)
```bash
vendor/bin/phpstan analyse --memory-limit=1G         # level 6, phpstan.dist.neon
vendor/bin/rector process --dry-run                  # rector.php: PHP sets + deadCode/codeQuality/typeDeclarations… (drop --dry-run to apply)
vendor/bin/ecs check                                 # symplify/easy-coding-standard, ecs.php (add --fix to apply)
vendor/bin/twig-cs-fixer lint templates/             # vincentlanglet/twig-cs-fixer (use `fix` to apply)
```
- PHPStan **always needs `--memory-limit=1G`**: the default PHP limit (128M) crashes the analysis (Doctrine + Symfony container loading). The limit can't go in `phpstan.dist.neon`, so pass it on every run.
- PHPStan extensions `phpstan-doctrine`, `phpstan-phpunit`, `phpstan-symfony` are auto-loaded by `phpstan/extension-installer` (don't `includes:` them by hand).
- `phpstan-symfony` reads `var/cache/dev/App_KernelDevDebugContainer.xml` → warm the dev cache first (`bin/console cache:warmup`).
- `phpstan-doctrine` boots the kernel via `tests/phpstan/object-manager.php` to read the real mappings.
- **PHPStan Turbo** (native C++ engine, ~60% faster, same results) ships inside `phpstan/phpstan` 2.3+: nothing to install,
  PHPStan restarts itself with the matching `.so`. It forks warm workers only with `pcntl` + `posix` + OPcache (no JIT) — `pcntl`
  is installed in the dev stage of the `Dockerfile` for that. Check with `vendor/bin/phpstan diagnose` (`Turbo extension: enabled`).
  The restart also disables Xdebug (use `--xdebug` to keep it). Rector benefits from it too.
- New code must not add PHPStan errors; don't silence with `@phpstan-ignore` without a one-line reason.
- After a Symfony/Twig upgrade, clear caches (`rm -rf var/cache/test && bin/console cache:clear`): a stale compiled Twig cache breaks `path()` (`AttributeExtension::getPath()` undefined).
Tests need the `app_test` DB: `bin/console doctrine:database:create --env=test && bin/console doctrine:migrations:migrate -n --env=test`.
Login: create a GitHub OAuth app (callback `https://localhost/connect/github/check`), set
`GITHUB_CLIENT_ID`/`GITHUB_CLIENT_SECRET` and `ALLOWED_GITHUB_LOGINS` (comma-separated; empty = nobody).
`ADMIN_GITHUB_LOGINS` ⇒ `ROLE_ADMIN` (implies allowed): add projects, glossary entries, autonomous mode, failed jobs (`#[IsGranted]` +
`is_granted()` in templates). Everyone allowed can sync, generate, review, approve and publish. Roles are recomputed each request: a changed list logs the user out.

## Skills (`.claude/skills/`)
- `symfony-ddd-module` — add or extend a bounded context.
- `translation-engine` — add/swap an engine or model.
- `symfony-ux-component` — build review UI with Twig/Live Components + Tailwind.
- `doc-sync-workflow` — the issue → PR pipeline and its guardrails.

## Roadmap
Living state and TODO: `ROADMAP.md` (update it when a feature lands).
Done: Phase 1 foundations + skeleton of Phases 4/5 (engine contract, Fake/SymfonyAi engines, entities, workflow, dashboard/review UI, OAuth).
Done (Phase 2, part 1): `/projects` (add a project from a GitHub link) + async `ImportIssues` — reads open issues with the project label (`sync-en`),
parses commit/source PR/files from the bot body (`SyncIssueBodyParser`), stores PRs already referencing each issue (timeline `cross-referenced`)
and flags `hasActivePullRequest()` (open or merged) so we never open a duplicate PR. Set `GITHUB_TOKEN` (anonymous = 60 req/h, 1 call + 1 per issue).
Also done: revcheck-like check per file (`RevisionChecker`: ES `EN-Revision` header vs last doc-en commit, diff via `LineDiffer`/sebastian/diff,
stored on `FileChange`, page `/issues/{id}/files/{fileId}/diff`), open PRs touching the same files flagged (`reason: same_file`),
dashboard shows doc.php.net revcheck file summary (`RevcheckClient`, cached 1h) + `img-status-all.php`.
Tests can't reach the network (`NoNetworkResponseFactory` in test env): mock `github.client` / `php_doc.client`.
Also done — AI update → review → PR (issue page, `IssueUpdatePanel` live component polling every 2s while busy):
`IssueUpdateStarter` (pending proposals + workflow) → async `GenerateIssueUpdate` → `FileUpdater`
(`UpdateRegionFinder` aligns markup-only "anchor" lines EN-old/EN-new/ES, engine rewrites only changed blocks in update mode
with `prompts/translator_update.md`, `MarkupValidator` checks tags/entities/identifiers + XML, 1 retry, else old block kept and
EN-Revision NOT bumped) → `FileTranslationProposal` → human approve (`ProposalReviewListener`) → async `PublishIssuePullRequest`
(`GitHubPullRequestPublisher`: fork of the GITHUB_TOKEN owner, Git Data API single commit, branch `sync/<lang>-<issue>`, PR "Closes #n").
GitHub calls run with the clicking reviewer's OAuth token (`GitHubCredentials`, encrypted with `TokenCipher`, key
`GITHUB_TOKEN_ENCRYPTION_KEY` in the secrets vault — never in .env), via `GitHubTokenContext::actAs()`; `GITHUB_TOKEN` is only a fallback. Engine output is capped (`num_predict`) — small models can loop forever.
New files (revcheck "Untranslated"): `NewFileTranslator` — markup-only lines, CDATA and multi-line XML comments copied,
prose blocks translated one by one with CONTEXT (file path + previous translated block), header
`EN-Revision/Maintainer (logged-in reviewer)/Status: ready|wip` + `Reviewed: no`. Files with `<?do-not-translate?>` (redirects.xml)
are status `do_not_translate` and never sent to the model. Model output is sanitized (/no_think, delimiters, fences) and
re-indented and re-wrapped at 80 columns (`Indentation`); `MarkupValidator` also rejects stray `<`, echoed delimiters and English output.
Style rules live in the project glossary (`GlossaryEntry::kind`: `term` ⇒ sent to the model, only when the block contains it;
`forbidden` ⇒ `StyleChecker` warnings on generated/edited proposals, port of php/doc-fr CI `check-style-fr.mjs`), edited on
`/projects/{id}/glossary`. `StyleGuide::sync` (button + every sync in `SyncAllProjectsHandler`) mirrors the target repo's `TRADUCTIONS.txt`
(doc-fr `INTERDIT`) / `diccionario.md` (doc-es vocabulary + `❌` errors, not "Vocabulario específico"): entries with a `source` follow the
repo (added/updated/removed, not deletable on the site); site entries (`source` null) win on the same term and are never touched.
Also done: `SyncAllProjects` every 15 min (`src/Schedule.php`, ~200 GitHub calls per sync for doc-es, consumed by the worker via `scheduler_default`; skipped without `GITHUB_TOKEN`),
issues missing from GitHub's open list get `closedAt` and are hidden from lists, glossary UI `/projects/{id}/glossary`
(`GlossaryEntry`, sent with every request). `/projects` shows every revcheck list (`RevcheckClient::fileLists`) + `img-status-lang.php`;
import also refreshes our published PRs (`PullRequestStateRefresher`), merged ⇒ workflow place `merged`. Test env cache = array. The old segment flow (`Translation`, `TranslateSegment`, `TranslationReview`) was removed.
Also done: publish refuses when the target file changed upstream since generation (read at the base sha, never overwrite);
`FileTranslationProposal::generatedContent` ⇒ dashboard "quality per model" (approved / hand-corrected); `/runs` (TranslationRun history +
`failed` transport, retry/drop); `OllamaHealth` banner (Ollama down / AI_MODEL not pulled); `Project::autoGenerate` (see `IssueAutopilot` below); `app:ai:benchmark` (real cases in `tests/fixtures/benchmark/`, reports in `docs/benchmarks/`);
`.ent` files align on `<!ENTITY name` anchors and skip the XML document check; daily `database-backup` in `compose.prod.yaml`.
The old "Phase 3" (segment parsers) is dropped: anchor-aligned block updates replaced it. PRs go through the Git Data API, the prod image needs no `git`.
Security: `nelmio/security-bundle` (CSP enforce with script nonce — any inline `<script>` needs `nonce="{{ csp_nonce('script') }}"`,
new external origins go in `config/packages/nelmio_security.yaml`; clickjacking DENY, nosniff, referrer/permissions policy), logout with CSRF
(`logout_path()`), HSTS from Caddy in prod, `compose.prod.yaml` requires the secrets (`:?`) and `SYMFONY_TRUSTED_HOSTS`.
Sync autopilot (`IssueAutopilot`, after every import, all projects): issues whose files are all up to date or handled by
someone else's PR go to `no_change_needed` (proposals dropped) and `resume` to `detected` if work comes back; proposals are stale
when the EN head moved since generation (`FileTranslationProposal::enHeadRevision`) or the translation changed on GitHub ⇒ warning,
or regenerated in autonomous mode unless a reviewer hand-edited one. Autonomous mode: generates `detected` issues incl. new files
(Maintainer = clicking login, else first `ADMIN_GITHUB_LOGINS`; none ⇒ new files wait), retries a failed generation once (2 `TranslationRun`s max).
Live issue page: `IssueChangePublisher` (Doctrine onFlush/postFlush) publishes a bare "refresh" on Mercure topic `issue/{id}` whenever an
issue, file, proposal or PR changes (worker included); `live_refresh_controller.js` subscribes (`mercure()` Twig, which uses the
Mercure 1.0 `match=` parameter: the hub rejects `topic=`) and re-renders `IssueUpdatePanel`; its `data-poll` (5 s) is only a fallback.
Behind Coolify `MERCURE_PUBLIC_URL` must be the browser URL (`DEFAULT_URI/.well-known/mercure`).
Next: VPS deployment, doc-fr in production, see `ROADMAP.md`.
