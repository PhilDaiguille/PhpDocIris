---
name: symfony-ddd-module
description: Create or extend a bounded context (Domain/Application/Infrastructure/UI) in PhpDocIris — entities, value objects, repository interfaces, Messenger handlers, console commands, Doctrine mapping and tests. Use when adding a new domain concept, entity, use case or context (Repository, Synchronization, Translation, PullRequest, or a new one).
---

# Add or extend a bounded context

Contexts live in `src/<Context>/`. Existing ones: `Shared`, `Repository`, `Synchronization`, `Translation`, `PullRequest`.
Reuse one before creating a new context; a new context is justified only by a distinct vocabulary and lifecycle.

## Layout
```
src/<Context>/
├── Domain/          # pure PHP + Doctrine mapping attributes; no services, no HTTP, no container
│   ├── Entity/      # Doctrine entities + backed enums
│   ├── ValueObject/ # final readonly, validate in constructor, throw \InvalidArgumentException
│   ├── Repository/  # interfaces only (e.g. TranslationRepositoryInterface)
│   └── Service/     # domain contracts (e.g. TranslationEngineInterface)
├── Application/
│   ├── Command/     # final readonly messages + #[AsMessageHandler] handlers
│   └── Query/       # read models for UI (e.g. DashboardStats)
├── Infrastructure/  # Doctrine repos, Symfony AI, Git (Process), GitHub (HttpClient)
└── UI/Command/      # #[AsCommand] invokable console commands
```

## Steps
1. **Entity** in `Domain/Entity/`: constructor promotion with `#[ORM\Column]` on promoted params, `?int $id` generated,
   timestamps as `\DateTimeImmutable` set in the constructor, behaviour methods (`approve()`, `markOpened()`) instead of setters.
   Put invariants in the entity (see `PullRequest` refusing `main`/`master`). `#[Assert\…]` on properties for trust-boundary input.
2. **New context only**: add a mapping block in `config/packages/doctrine.yaml` (`type: attribute`, `dir`, `prefix`).
3. **Repository**: interface in `Domain/Repository/`, implementation in `Infrastructure/Persistence/` extending
   `ServiceEntityRepository`, tagged `#[AsAlias(TheInterface::class)]`. Point the entity at it with `repositoryClass:`.
   For simple reads in a controller/query, `EntityManagerInterface::getRepository()` is fine — don't add a repository for nothing.
4. **Use case**: message `final readonly class` in `Application/Command/`, handler `#[AsMessageHandler] final readonly class … __invoke()`.
   Route slow/AI/Git work to `async` in `config/packages/messenger.yaml`. Unrecoverable input ⇒ `UnrecoverableMessageHandlingException`.
5. **Migration**: `bin/console make:migration` then `bin/console doctrine:migrations:migrate -n`. Never `schema:update`.
6. **Tests** in `tests/<Context>/`: `TestCase` for pure domain, `KernelTestCase` dispatching the message through
   `MessageBusInterface` for handlers (DB rolled back by DAMA), `WebTestCase` for HTTP.
7. `bin/console lint:container`, `vendor/bin/php-cs-fixer fix`, `bin/phpunit`.

## Rules
- Domain never depends on Infrastructure. Infrastructure implements Domain interfaces.
- Config via attributes: `#[Autowire(env: …)]`, `#[AsAlias]`, `#[Target]`, `#[AutowireLocator]`. YAML services only as last resort.
- Mutual exclusion (Git working copies, concurrent runs) ⇒ `LockFactory`, never a flag/file.
