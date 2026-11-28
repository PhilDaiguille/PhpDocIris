# PhpDocIris — État & roadmap

Outil de maintenance des traductions de la documentation PHP (`php/doc-en` → `php/doc-es` pour commencer) :
détecter ce qui a changé, proposer une mise à jour assistée par IA, la faire relire par un humain, ouvrir la PR.

_Dernière mise à jour : 2026-11-28._

---

## ✅ Fait

### Fondations
- Symfony 8.2 / PHP 8.5 (FrankenPHP), Doctrine + PostgreSQL 17, Messenger (Doctrine) + Scheduler, Workflow, Lock (Postgres).
- Docker Compose : `php`, `worker`, `database`, `ollama`, `ollama-pull` (modèle dans un volume).
- Auth GitHub OAuth, liste blanche `ALLOWED_GITHUB_LOGINS`.
- UI Twig + Symfony UX (Twig/Live Components, Stimulus, Turbo, UX Icons) + Tailwind v4, DA de doc.php.net, liens externes en nouvel onglet.
- 101 tests PHPUnit ; aucun appel réseau réel possible en test (`NoNetworkResponseFactory`).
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

### Revue & publication
- Panneau live sur l'issue (rafraîchi toutes les 2 s) : progression « bloc x/y », diff proposée, erreurs à vérifier.
- Valider / Refuser (Workflow `synchronization_issue`, publication impossible sans validation).
- PR : fork **du relecteur connecté**, un seul commit via l'API Git Data, branche `sync/<lang>-<issue>`, « Closes #n », jamais sur `main`/`master`.

### Fichiers sans issue
- Page Projets : graphique revcheck de la langue + toutes les listes revcheck (à mettre à jour, pas encore traduits, sans EN-Revision,
  XML cassé, absents en EN, ne pas traduire). Les trois premières sont cliquables (+ champ libre) → « issue manuelle » locale,
  même parcours Générer → Valider → PR (titre `[Sync EN] <chemin>`, pas de « Closes », branche `sync/es-<chemin>`).
- PR en **brouillon** par défaut (case à cocher).
- État de nos PR relu sur GitHub à l'ouverture de l'issue **et à chaque synchro** : fermée sans merge → issue repasse « analyzed » (regénérer + nouvelle PR), mergée → « merged ».
- Bloc rendu identique par le modèle (seuls les retours à la ligne changent) → texte ES d'origine gardé tel quel.
- Avant chaque PR, le fork est synchronisé avec l'amont (`merge-upstream`). Si l'amont a modifié ses workflows
  GitHub Actions, GitHub refuse à une OAuth App sans scope `workflow` : message clair + lien « Sync fork » (clic humain).

### Jetons GitHub par utilisateur
- Le login GitHub demande `public_repo` ; le jeton OAuth est stocké **chiffré** (libsodium) par utilisateur, seulement s'il est dans la liste blanche.
- Synchro, génération et PR utilisent le jeton de la personne qui clique (son quota de 5000/h, son fork, son nom).
- Clé de chiffrement dans le **coffre de secrets Symfony** (`GITHUB_TOKEN_ENCRYPTION_KEY`) ; `GITHUB_TOKEN` n'est plus qu'un secours facultatif pour les tâches planifiées.

---

## 🔴 Bloquant avant un vrai usage

- [x] Se reconnecter pour accepter `public_repo` (jeton enregistré).
- [x] **Coffre de secrets prod** : `GITHUB_TOKEN_ENCRYPTION_KEY` chiffrée dans `config/secrets/prod/`.
- [ ] `GITHUB_CLIENT_SECRET` prod (app OAuth du domaine) : `APP_RUNTIME_ENV=prod bin/console secrets:set GITHUB_CLIENT_SECRET` ;
      copier `config/secrets/prod/prod.decrypt.private.php` sur le VPS uniquement (ou `SYMFONY_DECRYPTION_SECRET`).
- [x] **Première vraie PR** depuis l'interface : php/doc-es#1698 (`features/http-auth.xml`).
- [x] **Éditer la proposition dans l'UI** (corriger un bloc avant de valider) : indispensable avec un modèle 1,7B.
- [x] **Commiter** : repo public https://github.com/PhilDaiguille/PhpDocIris (historique neuf ; clé privée dev du vault non commitée, à régénérer par chaque dev).

## 🟠 Important

- [x] Synchronisation toutes les heures (`SyncAllProjects` dans `src/Schedule.php`) avec le `GITHUB_TOKEN` de service ; rien ne tourne s'il est vide.
- [x] Issues fermées sur GitHub : marquées « fermée » à la synchro et masquées des listes (rouvertes si elles reviennent).
- [x] Écran du **glossaire** par projet (`/projects/{id}/glossary`, lien depuis Projets), envoyé au modèle à chaque traduction.
- [ ] Benchmark versionné (`app:ai:benchmark`) et essai de `qwen3:4b` si la RAM du VPS le permet.
- [x] CI : décommenter base de test + PHPUnit + `schema:validate` dans `.github/workflows/ci.yaml`.
- [ ] Déploiement VPS : secrets de prod (`APP_SECRET`, Postgres, Mercure), callback OAuth du domaine,
      `AI_NUM_THREADS` = cœurs − 1, test de `compose.prod.yaml` avec worker + Ollama.

## 🟡 Plus tard / nettoyage

- [ ] Vérifier que l'org `php` n'applique pas de « OAuth App access restrictions » (sinon : faire approuver l'app, ou passer à une GitHub App).
- [x] Synchro planifiée : jeton `GITHUB_TOKEN` de service (à mettre dans le coffre prod).
- [x] Ancien flux segment par segment supprimé (`TranslationReview`, `TranslateSegment`, entité `Translation`).
- [ ] Page d'historique des traitements (`TranslationRun` est enregistré, pas affiché).
- [ ] Afficher les messages Messenger en échec (transport `failed`).
- [ ] Cas non gérés : fichiers `.ent`, moteur Argos (« Broken XML » est affiché, la correction reste manuelle).
- [ ] Mode autonome configurable (générer automatiquement à la synchro, toujours avec validation humaine).
- [x] `.env.local` : retirer `AI_MODEL=qwen3:0.6b` et les `AI_*` identiques aux valeurs par défaut.

---

## Repères

| Sujet | Où |
|---|---|
| Règles d'architecture, commandes | `CLAUDE.md`, `AGENTS.md` |
| Pipeline issue → PR | `.claude/skills/doc-sync-workflow/SKILL.md` |
| Moteurs / modèles | `.claude/skills/translation-engine/SKILL.md`, `prompts/` |
| Config IA | `.env` (`AI_*`), `config/packages/ai.yaml` |
