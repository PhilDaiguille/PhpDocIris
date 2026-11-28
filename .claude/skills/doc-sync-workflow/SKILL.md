---
name: doc-sync-workflow
description: The PhpDocIris pipeline from a GitHub sync issue to a reviewed pull request — issue analysis, source commits, file diff, XML/Markdown parsing, segment extraction, translation, deterministic validation, human review, branch/commit/PR — and its safety guardrails. Use when implementing or changing any step of synchronization, GitHub/Git integration, validation, or publishing.
---

# Doc sync workflow (issue → PR)

## Pipeline and owners
| # | Step | Owner (code location) |
|---|---|---|
| 1 | Import sync issues (button on `/projects`; Scheduler later) | `ImportIssues` → `ImportIssuesHandler` → `Repository/Infrastructure/GitHub/GitHubClient` |
| 2 | Understand issue (commit, source PR, files) + existing PRs | `Synchronization/Domain/Service/SyncIssueBodyParser`, `GitHubClient::linkedPullRequests()` |
| 3 | Fetch source commit + files | `Repository/Infrastructure/Git` (`Process` git CLI) |
| 4 | Compare source vs target | `Synchronization/Infrastructure/Diff` (`sebastian/diff`) |
| 5 | Useful change? else `skip` → `no_change_needed` | Synchronization domain service |
| 3b | Revision check per file (revcheck-like) | `RevisionChecker` (ES `EN-Revision` header vs last doc-en commit) → `FileChange.revisionStatus` |
| 6 | Find blocks to update | `UpdateRegionFinder` (markup-only anchor lines matched by LCS in EN-old/EN-new/ES) |
| 7 | Rewrite changed blocks only | `FileUpdater` → engine in update mode (`TranslationRequest::previousSource/previousTranslation`) |
| 8 | Validate output | `MarkupValidator`: tags, attributes, entities, identifier elements, XML well-formed; 1 retry, else keep old block |
| 9 | Human review | `IssueUpdatePanel` (diff ES current → proposed), approve/reject transitions, `ProposalReviewListener` |
| 10 | Fork + commit + PR (after `approve`) | `PublishIssuePullRequest` → `GitHubPullRequestPublisher` (Git Data API, no clone) |

State lives on `SynchronizationIssue.status`, driven only through the `synchronization_issue` state machine
(`config/packages/workflow.yaml`): `detected → analyzed → (no_change_needed | translated) → review_required → (approved | rejected) → published`; `retry: rejected → analyzed`.
Apply transitions with `#[Target('synchronization_issue')] WorkflowInterface` — never `setStatus()` directly.

## Guardrails (enforce in code + tests)
- **Never commit to `main`/`master`**: branch name like `sync/<issue-number>-<short-hash>`; `PullRequest` throws on default branches.
- **No publish without `approved`** (workflow). Autonomous mode, when added, must be opt-in per project and still go through validation.
- **Parsers own structure**: rebuild files from the original tree + translated segments; the LLM never returns a whole file.
- **Deterministic validation before review**: a failing check ⇒ never `request_review` silently; record the error on `TranslationRun`.
- **Skip unchanged text**: only blocks changed in EN go to the model (`UpdateRegionFinder`); identical output keeps the ES text.
- **One working copy per run** under `var/share/worktrees/<project>/<run>` guarded by `LockFactory::createLock('repo-'.$projectId)`; clean up in `finally`.
- **Idempotent & de-duplicated**: unique `(project, github_number)` on issues; `SynchronizationIssue::hasActivePullRequest()` (open/merged PR found on GitHub) ⇒ never start a new PR; also check our own branch before creating one.
- GitHub calls: scoped `HttpClient` (`github.client`, base URI `https://api.github.com`, token from `%env(GITHUB_TOKEN)%`), handle rate limit (403/429 + `retry-after`).
- Long or I/O work runs in Messenger handlers (`async`), not in controllers.

## First milestone (done)
For `php/doc-es#1657`: import the issue, list its files as `FileChange`, and set `needsTranslation` (e.g. `redirects.xml`
with identical paths ⇒ `false`) — **before translating anything**. Test it with recorded GitHub fixtures (`MockHttpClient` + JSON in `tests/Fixtures/github/`).

## Testing
TDD on diff engine, parsers and validators (pure `TestCase`, fixture files from real php/doc XML).
Handlers: `KernelTestCase` + `TRANSLATION_ENGINE=fake`. Never call GitHub or Ollama from the test suite.
