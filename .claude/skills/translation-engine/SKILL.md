---
name: translation-engine
description: Add, swap or tune a translation engine or AI model in PhpDocIris (Ollama/Qwen/Ministral via Symfony AI, Argos, rules, fake). Use when changing AI_MODEL, adding an AI platform/provider, writing a new TranslationEngineInterface implementation, editing prompts/translator.md, or comparing models.
---

# Translation engines

Business code depends only on `App\Translation\Domain\Service\TranslationEngineInterface`:
`translate(TranslationRequest): TranslationResult`. Never leak Symfony AI types outside `Infrastructure/TranslationEngine/SymfonyAi/`.

- `TranslationRequest` (readonly): `text`, `sourceLanguage`/`targetLanguage` (`LanguageCode`), `glossary` (term ⇒ translation), `format` hint, update mode (`previousSource`/`previousTranslation`), `context`.
- `TranslationResult` (readonly): `text`, `engine`, `model` — stored on `Translation` for traceability.
- `ConfiguredTranslationEngine` is the alias of the interface; it picks an engine from a locator by env `TRANSLATION_ENGINE`.

## Change the model (same provider) — no PHP change
1. Set `AI_MODEL` (e.g. `ministral-3:3b`) in `.env.local` or the compose env.
2. `docker compose run --rm ollama-pull` (pulls `AI_MODEL` into the `ollama_models` volume).
3. `docker compose exec php bin/console app:translate:test "Returns the length of the string" --to=es`.

## Change provider (Symfony AI)
1. `composer require symfony/ai-<provider>-platform` (list: `src/platform/README.md` of symfony/ai; check docs with ctx7 `/symfony/ai`).
2. Add it under `ai.platform` in `config/packages/ai.yaml` using `%env(...)%`; check with `bin/console config:dump-reference ai platform`.
3. Change `#[Autowire(service: 'ai.platform.<name>')]` in `SymfonyAiTranslationEngine`, or create a second engine class if both must coexist.

## Add a new engine (e.g. Argos, rules)
1. `src/Translation/Infrastructure/TranslationEngine/<Name>/<Name>TranslationEngine.php`, `final`, implements the interface.
   HTTP ⇒ `HttpClientInterface` (scoped client), CLI ⇒ `Symfony\Component\Process\Process`.
2. Register it in the `#[AutowireLocator([...])]` map of `ConfiguredTranslationEngine` with a key (e.g. `argos`).
3. Test: `tests/Translation/<Name>TranslationEngineTest.php` **extends `TranslationEngineContractTestCase`** (implement `createEngine()`),
   plus engine-specific tests. Mock I/O: `MockHttpClient`, or `Symfony\AI\Platform\Test\MockPlatformFactory::createPlatform(fn ($model, $input, $options) => '…')`
   (input is the normalized payload array).

## Prompt (`prompts/translator.md`)
Output text only; never translate tags/attributes/entities/code/identifiers/URLs/paths/placeholders; keep whitespace; glossary is mandatory.
Reasoning models (Qwen3): `AI_THINK=false` sends `think: false` to Ollama (far faster); `stripThinking()` still removes any `<think>…</think>`.
CPU inference is slow: raise `AI_TIMEOUT` rather than retrying. Languages are sent as names (`Locale::getDisplayLanguage`), small models need it.
Keep `AI_TEMPERATURE` low (0.1). Always keep `num_predict` (output cap) and `num_thread` (`AI_NUM_THREADS`) — without them small models loop or crawl on CPU.
Benchmark a model on real blocks before switching (see CLAUDE.md AI section for the last results). After changing the prompt, re-run `SymfonyAiTranslationEngineTest` and a manual `app:translate:test`.

## Never
- Let the model restructure a file: engines receive extracted segments, parsers rebuild the file.
- Call the model for blocks that did not change in EN (`FileUpdater` only sends changed regions).
