---
name: symfony-ux-component
description: Build or change PhpDocIris web UI with Twig, Symfony UX (Twig Components, Live Components, Stimulus, Turbo, UX Icons) and Tailwind v4 — dashboard, issue pages, side-by-side diff, translation review accept/reject. Use for any template, component, styling or interactive behaviour in the review interface.
---

# UI with Symfony UX + Tailwind

## Where things are
- Layout: `templates/base.html.twig` (nav, flashes, `importmap('app')`).
- Anonymous Twig components: `templates/components/*.html.twig` with `{% props %}` — `StatCard`, `StatusBadge`, `IssueRow`, `SideBySideDiff`.
- Live components: PHP class `src/Twig/Components/<Name>.php` (`#[AsLiveComponent]`, `DefaultActionTrait`, `#[LiveProp]`, `#[LiveAction]`)
  + template `templates/components/<Name>.html.twig`. Example: `IssueUpdatePanel` (AI proposal progress, edit, approve/reject).
- CSS: `assets/styles/app.css` (`@import "tailwindcss"` + `@source` on templates/src). JS: `assets/app.js`, Stimulus controllers in `assets/controllers/`.
- Controllers: `src/Controller/*` extend `AbstractController`, `#[Route]` attributes, stay thin (query/handler does the work).

## Choose the smallest tool
1. Static markup reused ⇒ **anonymous Twig component** (`{% props %}`), no PHP.
2. Needs services/data but no interaction ⇒ Twig component with a PHP class (`#[AsTwigComponent]`).
3. Server state changes from user actions (accept/refuse, filters, editing a proposal) ⇒ **Live Component** (`data-action="live#action" data-live-action-param="approve"`).
4. Pure client behaviour (copy, toggle, keyboard shortcuts) ⇒ small **Stimulus** controller in `assets/controllers/`.
5. Live progress of a background run ⇒ Turbo Stream over **Mercure** (hub is built into FrankenPHP; `mercure.yaml` exists) — `<turbo-stream-source>` + `HubInterface::publish()` from the handler.
6. Plain state change with no partial render ⇒ HTML `<form method="post">` + CSRF + workflow transition (see `IssueController::transition`).

## Conventions
- Icons: `ux_icon('lucide:<name>', {class: 'size-4', 'aria-hidden': 'true'})`; then `bin/console ux:icons:lock` to vendor them into `assets/icons/`.
- Links: `path()`/`url()` only. Workflow buttons: `workflow_can(subject, transition, 'synchronization_issue')`.
- Accessibility: semantic elements (`table`, `figure/figcaption`, `nav aria-label`), `role="status"` on flashes, buttons not links for actions, visible focus.
- Source/target code shown in `<pre><code>` — Twig auto-escapes, never `|raw` on repository or model content.
- Rebuild CSS: `bin/console tailwind:build` (dev: `--watch`; the prod image runs `--minify`).

## Test
- Page: `WebTestCase`, `$client->loginUser(new App\Shared\Infrastructure\Security\User('octocat'))` (`octocat` is allow-listed in `.env.test`),
  `assertResponseIsSuccessful()`, `assertAnySelectorTextContains()`.
- Live component: `use InteractsWithLiveComponents;` → `$this->createLiveComponent('IssueUpdatePanel', ['issue' => $issue], $client)->actingAs($user)->call('<action>')`,
  then assert on the entity (see `tests/Controller/UiTest.php`).
- `bin/console lint:twig templates/` before committing.
