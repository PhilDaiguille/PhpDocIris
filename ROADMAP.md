# PhpDocIris — État & roadmap

Outil de maintenance des traductions de la documentation PHP (`php/doc-en` → `php/doc-es`, `php/doc-fr`… une ligne par projet) :
détecter ce qui a changé, proposer une mise à jour assistée par IA, la faire relire par un humain, ouvrir la PR.

_Dernière mise à jour : 2026-11-28._

---

## ✅ Fait

### Fondations
- Symfony 8.2 / PHP 8.5 (FrankenPHP), Doctrine + PostgreSQL 17, Messenger (Doctrine) + Scheduler, Workflow, Lock (Postgres).
- Docker Compose : `php`, `worker`, `database`, `ollama`, `ollama-pull` (modèle dans un volume).
- Auth GitHub OAuth, liste blanche `ALLOWED_GITHUB_LOGINS`.
- UI Twig + Symfony UX (Twig/Live Components, Stimulus, Turbo, UX Icons) + Tailwind v4, DA de doc.php.net, liens externes en nouvel onglet.
- 116 tests PHPUnit ; aucun appel réseau réel possible en test (`NoNetworkResponseFactory`).
- `CLAUDE.md` + 4 skills (`.claude/skills/`).

### Synchronisation (GitHub)
- Projets ajoutés depuis un lien GitHub (`/projects`), label d'issues (`sync-en`).
- Import async des issues ouvertes : commit source, PR source, fichiers (lus dans le corps du bot).
- Bouton « Synchroniser avec GitHub », dernier résultat / erreur affiché (quota épuisé → message clair, pas de retry en boucle).
- PR déjà existantes : celles qui mentionnent l'issue **et** celles qui touchent les mêmes fichiers (liste des fichiers en cache par sha).

### Analyse (comme revcheck)
- Statut par fichier : à jour / obsolète / non traduit / sans EN-Revision / absent en EN / **ne pas traduire** (`<?do-not-translate?>`).
- Compteurs +/- et diff EN détaillée (identiques à doc.php.net/revcheck).
- Issues classées **Nouveau fichier** / **Mise à jour** / Mixte / Rien à faire, avec filtres.
- Dashboard : résumé revcheck de la langue (cache 1 h) + graphique de toutes les langues.

### Traduction IA
- Moteur interchangeable (`TranslationEngineInterface`) : Symfony AI + Ollama, ou Fake pour les tests.
- **Mise à jour** : seuls les blocs modifiés en EN sont réécrits (alignement sur les lignes de balisage EN-avant / EN-après / ES).
- **Nouveau fichier** : seuls les blocs de texte sont traduits ; balisage, CDATA et commentaires sont recopiés.
- Contexte envoyé : chemin du fichier + bloc précédent déjà traduit.
- Contrôles déterministes : balises, attributs, entités, identifiants, langue, `<` isolés, délimiteurs recopiés, XML bien formé ; 1 retry, sinon bloc d'origine conservé.
- Sortie nettoyée (`/no_think`, fences…) et ré-indentée ; `EN-Revision` avancée seulement si tout est appliqué (sinon `Status: wip`).
- Modèle par défaut `qwen3:1.7b`, sortie plafonnée (`num_predict`), `AI_NUM_THREADS` (≈ 90 tok/s au lieu de 0,5 en Docker).

### Règles de style & glossaire
- Glossaire par projet (`/projects/{id}/glossary`) : chaque entrée est un **terme** (envoyé au modèle, seulement si le bloc le contient)
  ou une **tournure interdite** (avertissement `StyleChecker` sur la proposition générée ou corrigée, portage de `check-style-fr.mjs` de doc-fr).
- Guides du dépôt cible importés : `TRADUCTIONS.txt` (doc-fr, `INTERDIT`) et `diccionario.md` (doc-es : vocabulaire + erreurs `❌`).
- Synchro du glossaire toutes les heures et par bouton : les entrées du dépôt suivent le dépôt ; celles créées sur le site gagnent et ne sont jamais touchées.

### Revue & publication
- Panneau live sur l'issue (rafraîchi toutes les 2 s) : progression « bloc x/y », diff proposée, erreurs à vérifier.
- Valider / Refuser (Workflow `synchronization_issue`, publication impossible sans validation).
- PR : fork **du relecteur connecté**, un seul commit via l'API Git Data, branche `sync/<lang>-<issue>`, « Closes #n », jamais sur `main`/`master`.
- Avant de pousser, le fichier traduit est relu sur le commit de base : s'il a changé sur GitHub depuis la génération, la PR est refusée
  (« regénère ») au lieu d'écraser le travail d'un autre traducteur. Un nouveau fichier déjà créé en amont est refusé de la même façon.
- **Qualité par modèle** sur le dashboard : propositions validées et part corrigée à la main par le relecteur.

### Fichiers sans issue
- Page Projets : graphique revcheck de la langue + toutes les listes revcheck (à mettre à jour, pas encore traduits, sans EN-Revision,
  XML cassé, absents en EN, ne pas traduire). Les trois premières sont cliquables (+ champ libre) → « issue manuelle » locale,
  même parcours Générer → Valider → PR (titre `[Sync EN] <chemin>`, pas de « Closes », branche `sync/es-<chemin>`).
- PR en **brouillon** par défaut (case à cocher).
- État de nos PR relu sur GitHub à l'ouverture de l'issue **et à chaque synchro** : fermée sans merge → issue repasse « analyzed » (regénérer + nouvelle PR), mergée → « merged ».
- Bloc rendu identique par le modèle (seuls les retours à la ligne changent) → texte ES d'origine gardé tel quel.
- Avant chaque PR, le fork est synchronisé avec l'amont (`merge-upstream`). Si l'amont a modifié ses workflows
  GitHub Actions, GitHub refuse à une OAuth App sans scope `workflow` : message clair + lien « Sync fork » (clic humain).

### Exploitation
- `/runs` : historique des générations IA (moteur, modèle, durée, résultat) et tâches Messenger en échec (relancer / supprimer).
- Dashboard : bandeau si Ollama est injoignable ou si `AI_MODEL` n'est pas téléchargé.
- **Synchro automatique toutes les 15 min** + autopilote (`IssueAutopilot`) : issues traitées ailleurs (fichiers à jour ou PR
  de quelqu'un d'autre) rangées en « rien à faire » (et reprises si le travail revient), propositions périmées signalées.
  **Mode autonome** par projet : génère aussi les nouveaux fichiers (Maintainer = premier admin), relance une fois une
  génération échouée, regénère les propositions périmées non retouchées. Jamais de publication sans validation humaine.
- `app:ai:benchmark` : rejoue de vrais cas doc-es (`tests/fixtures/benchmark/`) et écrit `docs/benchmarks/<date>-<modèle>.md`.
- Sauvegarde Postgres quotidienne (`database-backup` dans `compose.prod.yaml`, 7 jours gardés).
- Fichiers `.ent` : alignés sur les noms d'entités, sans contrôle « document XML ».

### Jetons GitHub par utilisateur
- Le login GitHub demande `public_repo` ; le jeton OAuth est stocké **chiffré** (libsodium) par utilisateur, seulement s'il est dans la liste blanche.
- Synchro, génération et PR utilisent le jeton de la personne qui clique (son quota de 5000/h, son fork, son nom).
- Clé de chiffrement dans le **coffre de secrets Symfony** (`GITHUB_TOKEN_ENCRYPTION_KEY`) ; `GITHUB_TOKEN` n'est plus qu'un secours facultatif pour les tâches planifiées.

---

## 🔴 Bloquant avant un vrai usage

- [x] Se reconnecter pour accepter `public_repo` (jeton enregistré).
- [x] **Coffre de secrets prod** : `GITHUB_TOKEN_ENCRYPTION_KEY` chiffrée dans `config/secrets/prod/`.
- [ ] `GITHUB_CLIENT_SECRET` prod (app OAuth du domaine) et `GITHUB_TOKEN_ENCRYPTION_KEY` : en variables d'environnement
      sur Coolify (elles passent avant le coffre), voir `docs/deploy-vps.md`.
- [x] **Première vraie PR** depuis l'interface : php/doc-es#1698 (`features/http-auth.xml`).
- [x] **Éditer la proposition dans l'UI** (corriger un bloc avant de valider) : indispensable avec un modèle 1,7B.
- [x] **Commiter** : repo public https://github.com/PhilDaiguille/PhpDocIris (historique neuf ; clé privée dev du vault non commitée, à régénérer par chaque dev).

## 🟠 Important

- [x] Synchronisation toutes les heures (`SyncAllProjects` dans `src/Schedule.php`) avec le `GITHUB_TOKEN` de service ; rien ne tourne s'il est vide.
- [x] Issues fermées sur GitHub : marquées « fermée » à la synchro et masquées des listes (rouvertes si elles reviennent).
- [x] Écran du **glossaire** par projet (`/projects/{id}/glossary`, lien depuis Projets), envoyé au modèle à chaque traduction.
- [x] Benchmark versionné (`app:ai:benchmark`) : `qwen3:1.7b` reste le meilleur choix, `qwen3:4b` est plus lent et répond souvent en anglais (voir `docs/benchmarks/`).
- [x] CI : décommenter base de test + PHPUnit + `schema:validate` dans `.github/workflows/ci.yaml`.
- [x] **Conflit côté traduction** : PR refusée si le fichier a changé sur GitHub depuis la génération (plus d'écrasement silencieux).
- [x] Mesure de qualité : part des propositions validées corrigées à la main, par modèle (dashboard).
- [x] Health check Ollama (injoignable / modèle non téléchargé) sur le dashboard.
- [x] Sauvegardes Postgres quotidiennes (`database-backup`, 7 jours).
- [x] Test de bout en bout d'un projet doc-fr (génération, règle de style, validation, PR).
- [x] Open source : vrai `README.md`, `CONTRIBUTING.md`, `docs/add-a-language.md`.
- [x] Sécurité prod :
  - en-têtes HTTP via `nelmio/security-bundle` : CSP avec nonce, anti-iframe, nosniff, Referrer/Permissions-Policy ;
  - HSTS via Caddy ;
  - déconnexion protégée par CSRF ;
  - `compose.prod.yaml` refuse de démarrer sans `APP_SECRET`, `POSTGRES_PASSWORD`, `CADDY_MERCURE_JWT_SECRET` et `SYMFONY_TRUSTED_HOSTS` ;
  - `SYMFONY_TRUSTED_PROXIES` à renseigner derrière Traefik/Coolify ;
  - rôle admin (`ADMIN_GITHUB_LOGINS`) : projets, glossaire, mode autonome, tâches en échec ; les relecteurs synchronisent, génèrent, valident et publient.
- [x] Image de prod construite par la CI après les tests, publiée sur `ghcr.io/phildaiguille/phpdociris` (`latest`, `sha-…`) :
  le VPS fait `pull`, il ne build plus (`docs/deploy-vps.md`). La clé du coffre est exclue de toute image (`.dockerignore`) ;
  en prod, les secrets sont des variables d'environnement. `compose.coolify.yaml` : sans build ni ports publiés, Caddy en HTTP derrière Traefik.
- [ ] Déploiement VPS : secrets de prod (`APP_SECRET`, Postgres, Mercure), callback OAuth du domaine,
      `AI_NUM_THREADS` = cœurs − 1, test de `compose.prod.yaml` avec worker + Ollama + `database-backup`.
- [ ] Ajouter `php/doc-fr` sur le site (le flux est testé de bout en bout, `TRADUCTIONS.txt` est importé) et faire une première PR réelle.
- [ ] Copier les sauvegardes hors du VPS (le volume `database_backups` reste sur la même machine).

## 🟡 Plus tard / nettoyage

- [ ] Vérifier que l'org `php` n'applique pas de « OAuth App access restrictions » (sinon : faire approuver l'app, ou passer à une GitHub App).
- [x] Synchro planifiée : jeton `GITHUB_TOKEN` de service (à mettre dans le coffre prod).
- [x] Ancien flux segment par segment supprimé (`TranslationReview`, `TranslateSegment`, entité `Translation`).
- [x] Page d'historique des traitements (`/runs`).
- [x] Messages Messenger en échec affichés, relançables (`/runs`).
- [x] Fichiers `.ent` gérés. Moteur Argos abandonné : Ollama suffit et Argos ne garde pas le balisage. « Broken XML » reste à corriger à la main.
- [x] Mode autonome configurable (mises à jour et nouveaux fichiers).
- [x] Entité ajoutée dans un `.ent` existant : traduite par le modèle (plus recopiée en anglais) ; déjà déclarée par les traducteurs ⇒ pas de doublon, seule l'`EN-Revision` avance.
- [ ] Nouveaux fichiers `.ent` : la traduction ligne par ligne d'un fichier d'entités n'a pas été essayée sur un vrai cas.
- [x] `.env.local` : retirer `AI_MODEL=qwen3:0.6b` et les `AI_*` identiques aux valeurs par défaut.

---

## Repères

| Sujet | Où |
|---|---|
| Règles d'architecture, commandes | `CLAUDE.md`, `AGENTS.md` |
| Pipeline issue → PR | `.claude/skills/doc-sync-workflow/SKILL.md` |
| Benchmarks |  `docs/benchmarks/`, cas dans `tests/fixtures/benchmark/` |
| Contribuer / ajouter une langue | `CONTRIBUTING.md`, `docs/add-a-language.md` |
| Moteurs / modèles | `.claude/skills/translation-engine/SKILL.md`, `prompts/` |
| Config IA | `.env` (`AI_*`), `config/packages/ai.yaml` |
