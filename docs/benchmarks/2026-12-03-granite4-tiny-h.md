# Benchmark granite4:tiny-h (symfony_ai) — 2026-12-03

Real php/doc-es update cases (`tests/fixtures/benchmark`), same `FileUpdater` as the site. Blocks = applied/changed EN blocks; an unapplied block keeps the old ES text.

| File | Blocks applied | Seconds | Validation errors |
|---|---|---|---|
| `reference/opcache/ini.xml` | 3/3 | 18.7 | Document : structure différente de l'EN (EN : simpara \| traduction : varlistentry(xml:id=ini.opcache.validate-timestamps)), la CI de la traduction la refusera |
| `language-snippets.ent` | 1/1 | 1.7 | — |
| `reference/mysqlinfo/set.xml` | 1/1 | 3.5 | Document : structure différente de l'EN (EN : example \| traduction : simpara), la CI de la traduction la refusera |
| `reference/sodium/functions/sodium-crypto-core-ristretto255-add.xml` | 1/1 | 0.0 | — |
| `reference/sodium/functions/sodium-crypto-scalarmult.xml` | 0/1 | 2.1 | Bloc 1 (lignes 48-48) : Entités modifié(e)s — manquant : &string; ; en trop : ∅ (traduction actuelle conservée) |
| `reference/tidy/functions/tidy-warning-count.xml` | 2/2 | 3.7 | — |
