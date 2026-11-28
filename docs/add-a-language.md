# Adding a translation

One project = one translation repository (e.g. `php/doc-fr`) synced from a source (`php/doc-en`). Nothing is hard-coded per language.

## 1. Add the project

On `/projects`, paste the link of the repository's sync issues, for example
`https://github.com/php/doc-fr/issues?q=label:sync-en`. The label (`sync-en`) tells which issues to import;
without a label every open issue is read. Then click **Importer les issues**.

The project also shows the doc.php.net revcheck lists for its language (outdated files, untranslated files…):
pick a file there to work on it even without an issue.

## 2. Style rules

If the repository has a style guide at its root, it is imported into the project glossary, then synced every hour:

| File | Repository | What is imported |
|---|---|---|
| `TRADUCTIONS.txt` | php/doc-fr | terms, and `INTERDIT` wordings (same check as the repo CI) |
| `diccionario.md` | php/doc-es | vocabulary, and `❌` common errors |

Open **Glossaire** to add your own entries:

- **term**: sent to the model when a block contains it ("array" → "tableau").
- **forbidden**: a wording that triggers a warning on the proposal ("depuis PHP 8" → "à partir de PHP 8").

Entries added on the site win over the repository's guide and are never changed by the sync.
Another guide format needs a parser in `StyleChecker::parse()` and its file name in `StyleGuide::FILES`.

## 3. Work

Open an issue, click **Générer avec l'IA**, read the diff, correct it if needed, approve, then **Créer la PR**.
The PR is opened from your own fork, as a draft by default.

Optional: turn on **Mode autonome** on the project, so that new update issues are generated at each sync.
A human still approves every PR.

## Checklist for a new language

- The repository's files start with `<!-- EN-Revision: <sha> Maintainer: <login> Status: ready -->` (this is how revcheck works).
- Run one real update end to end and check the PR against the repository's CI.
- If the model writes poor text in this language, compare models with `app:ai:benchmark` (see [CONTRIBUTING](../CONTRIBUTING.md)).
