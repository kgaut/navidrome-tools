# Navidrome Tools

Boîte à outils pour **importer son historique d'écoute Last.fm dans
[Navidrome](https://www.navidrome.org/)**, synchroniser les
favoris (loved ↔ starred), et produire des statistiques d'écoute.

Le cœur du projet est un **moteur de matching** qui résout chaque scrobble
Last.fm `(artiste, titre, album, MBID)` vers une piste `media_file` de
Navidrome, puis insère les écoutes dans la table `scrobbles` de Navidrome (≥ 0.55)
pour que les compteurs de lecture reflètent l'historique Last.fm.

---

## Sommaire

- [Fonctionnalités](#fonctionnalités)
- [Stack technique](#stack-technique)
- [Architecture](#architecture)
- [Démarrage rapide (dev)](#démarrage-rapide-dev)
- [Déploiement (prod)](#déploiement-prod)
- [Configuration](#configuration)
- [Interface web](#interface-web)
- [Serveur MCP](#serveur-mcp)
- [Commandes console](#commandes-console)
- [Workflow type](#workflow-type)
- [Wipe complet + ré-import](#wipe-complet--ré-import)
- [Le matching en détail](#le-matching-en-détail)
- [Développement](#développement)

---

## Fonctionnalités

- **Récupération Last.fm** : import incrémental de l'historique de scrobbles.
- **Matching cascade** : MBID → triplet (artiste/titre/album) → couple
  (artiste/titre) avec normalisation accents/casse/ponctuation, strip
  `feat.` / version markers, `track.getInfo` (autocorrection), fuzzy
  Levenshtein optionnel.
- **Alias** manuels et **auto-générés** (track + artiste) pour rattraper les
  divergences de nommage que la cascade ne peut pas résoudre seule.
- **Sync Navidrome** : insertion des écoutes matchées, avec
  arrêt/redémarrage automatique du conteneur Navidrome, backup et
  `quick_check` SQLite avant écriture.
- **Favoris** : synchronisation bidirectionnelle loved (Last.fm) ↔ starred
  (Navidrome).
- **Statistiques** : top artistes/titres/albums, heatmap, diversité, streaks,
  charts par jour/semaine/mois.
- **Interface web** + **commandes CLI** (crontab) + **worker** asynchrone
  (Symfony Messenger).
- **Notifications** (Gotify / Slack / Discord / Pushover) sur succès/erreur.

---

## Stack technique

- **PHP 8.4** · **Symfony 7** (Console, Messenger, Doctrine ORM 3 / DBAL 4 /
  Migrations 3)
- **SQLite** : base outils locale (`var/data.db`) + base Navidrome
  (`navidrome.db`, montée en lecture seule en prod)
- **FrankenPHP 1** (image `dunglas/frankenphp:1-php8.4-alpine`, multi-arch)
- `APP_MODE=web|worker|cli` (cf. `docker/entrypoint.sh`)
- Qualité : PSR-12 (160 col), PHPStan niveau 6, PHPUnit — `composer ci`

---

## Architecture

```
src/
├── Command/        → commandes console (CLI / crontab)
├── Controller/     → interface web
├── LastFm/         → client API + cascade de matching (ScrobbleMatcher)
├── Navidrome/      → bridge DB SQLite, sync, backup
├── Docker/         → arrêt/démarrage du conteneur Navidrome
├── Message/ + MessageHandler/  → jobs asynchrones (worker Messenger)
├── Service/        → AliasGenerator, stats, backup, run history…
├── Repository/     → accès Doctrine (scrobbles, sync, alias, cache…)
├── Entity/         → Scrobble, ScrobbleSync, LastFmAlias, … 
├── Notifier/       → drivers Gotify/Slack/Discord/Pushover
└── Security/       → EnvUserProvider (utilisateur unique via env)
```

---

## Démarrage rapide (dev)

Environnement Docker Compose (FrankenPHP + PHP 8.4 + SQLite), code monté en
volume.

```bash
# 1. (si absent) créer le .env de dev — le dépôt en fournit un avec des valeurs de dev
cp .env.dist .env

# 2. lancer web + worker
docker compose -f docker-compose.dev.yml up --build
```

- Application : http://localhost:8080 (login `admin` / `changeme`, cf. `.env`).
- Le premier démarrage installe `vendor/` puis applique les migrations Doctrine.
- Port personnalisé : `WEB_PORT=8081 docker compose -f docker-compose.dev.yml up`.
- UID hôte : `UID=$(id -u) GID=$(id -g) docker compose -f docker-compose.dev.yml up`.

Commandes courantes :

```bash
DC="docker compose -f docker-compose.dev.yml"
$DC exec web composer ci                      # phpcs + phpstan + phpunit
$DC exec web php bin/console <commande>        # console Symfony
$DC logs -f worker                             # suivre les jobs async
$DC down                                       # arrêter (var/data.db conservée dans le volume dev-var)
```

> **Note** : en dev, `/app/var` vit dans le volume Docker `dev-var` (pas dans le
> dépôt). Pour pointer vers une base Navidrome, renseignez `NAVIDROME_DB_PATH`
> dans `.env`. Voir `DEV.md` pour les détails.

---

## Déploiement (prod)

Image prébuildée : `ghcr.io/kgaut/navidrome-tools`.

| Tag d'image | Contenu |
|---|---|
| `latest`, `X.Y.Z`, `X.Y`, `X` | une release publiée (tag git `X.Y.Z`) ; `latest` = la dernière |
| `main`, `main-<sha>` | l'état de `main` (= dernière release) |
| `develop`, `develop-<sha>` | la branche de développement (non publiée) |

Trois rôles via `APP_MODE` :

| `APP_MODE` | Rôle |
|---|---|
| `web`    | serveur HTTP (FrankenPHP) + applique les migrations au boot |
| `worker` | consomme les jobs Symfony Messenger (sync asynchrones) |
| `cli`    | one-shot pour crontab (`php bin/console …`) |

Points d'attention (prod) :

- Monter le **dossier** de `navidrome.db` (ex. `/path/to/navidrome/data:/data`),
  **jamais le fichier seul**. La base est en WAL, et un montage du fichier seul
  donne au conteneur ses propres `-wal`/`-shm`, invisibles de Navidrome : toute
  écriture corrompt alors la base. Les écritures le détectent et refusent
  (#298). Les commandes qui écrivent (sync, relink…) arrêtent d'abord le
  conteneur Navidrome (`NAVIDROME_CONTAINER_NAME` + accès au socket Docker).
  Les sauvegardes `navidrome.db.backup-*` sont écrites dans ce même dossier.
- Ne **pas** partager `APP_CACHE_DIR` entre les conteneurs web et worker.
- `NAVIDROME_USER` doit correspondre au compte Navidrome réel (sinon les
  commandes de sync échouent avec « user not found »).
- `scripts/*.sh` : wrappers bash pour le crontab, partageant `navidrome-lib.sh`
  (config + helpers). La notif Gotify est lue depuis le `.env` du projet (pas de
  secret dans les scripts) ; les chemins hôte se règlent en tête de la lib.
  Entrées indépendantes :
  - `navidrome-sync.sh` — cycle de maintenance complet (loves, fetch, alias,
    stats, playlists, reco, purge) — SAUF rematch et sync des scrobbles ;
  - `navidrome-unmatched-requeue.sh` — re-queue TOUS les non-matchés (reset →
    pending + purge des négatifs du cache) SANS traitement ; DB outils
    uniquement, donc pas d'arrêt du conteneur ni de backup. Ponctuel (après un
    changement du matcher), pas en cron : le sync rattrape seul les nouveaux
    alias et les ajouts à la bibliothèque ;
  - `navidrome-rematch.sh` — rematch par lots (traite ≤ `REMATCH_LIMIT`, défaut
    5000, morceaux en attente, sans re-queue) ;
  - `navidrome-rematch-full.sh` — rematch complet (re-queue TOUS les non-matchés
    puis cascade sur l'ensemble) ;
  - `navidrome-playlists.sh` — (re)génère les playlists via l'API Subsonic
    (conteneur DÉMARRÉ requis, n'arrête rien) ; à lancer après le rematch pour
    refléter les écoutes fraîchement insérées ;
  - `navidrome-stats.sh` — recalcule et met en cache les stats (locales, Last.fm,
    Navidrome) ; lecture seule, n'arrête rien → cronnable souvent, même en
    journée ;
  - `navidrome-backup.sh` — snapshot + garde d'intégrité.

  Les scripts qui écrivent dans Navidrome arrêtent le conteneur, sauvegardent, et
  ne rollback que sur corruption réelle (vers le backup sain le plus récent,
  checkpoints de l'app inclus).

---

## Configuration

Toutes les variables (copier `.env.dist` → `.env` en dev, ou passer en variables
d'environnement Docker en prod) :

### Application

| Variable | Défaut | Description |
|---|---|---|
| `APP_ENV` | `prod` | `prod` / `dev` / `test` |
| `APP_SECRET` | — | secret Symfony (`openssl rand -hex 32`) |
| `APP_TIMEZONE` | `UTC` | fuseau pour l'affichage des dates |
| `APP_MODE` | `web` | `web` / `worker` / `cli` |
| `APP_AUTH_USER` / `APP_AUTH_PASSWORD` | `admin` / — | identifiants de l'UI web |
| `DATABASE_URL` | `sqlite:///…/var/data.db` | base outils locale |
| `MESSENGER_TRANSPORT_DSN` | `doctrine://default?auto_setup=0` | transport des jobs |

### Navidrome

| Variable | Défaut | Description |
|---|---|---|
| `NAVIDROME_DB_PATH` | `/data/navidrome.db` | chemin de la base SQLite Navidrome |
| `NAVIDROME_URL` | `http://navidrome:4533` | URL de l'instance (covers, liens) |
| `NAVIDROME_USER` | `admin` | **compte Navidrome** dont on importe l'historique |
| `NAVIDROME_PASSWORD` | — | mot de passe (API Subsonic) |
| `NAVIDROME_CONTAINER_NAME` | — | nom du conteneur Docker à arrêter avant écriture. Vide : l'outil ne peut ni vérifier l'état du conteneur ni l'arrêter ; toute écriture est alors refusée si Navidrome répond sur `NAVIDROME_URL` (arrêter Navidrome soi-même avant) |
| `NAVIDROME_STOP_TIMEOUT_SECONDS` | `60` | délai d'arrêt propre (checkpoint WAL) avant SIGKILL |
| `NAVIDROME_STOP_WAIT_CEILING_SECONDS` | `30` | attente max de confirmation d'arrêt |

### Last.fm

| Variable | Défaut | Description |
|---|---|---|
| `LASTFM_API_KEY` / `LASTFM_API_SECRET` | — | clés API (https://www.last.fm/api) ; **abonnement Last.fm Pro requis** depuis le 01/12/2026 |
| `LASTFM_USER` | — | utilisateur Last.fm par défaut |
| `LASTFM_PAGE_DELAY_SECONDS` | `10` | délai entre pages (rate limit) |
| `LASTFM_FUZZY_MAX_DISTANCE` | `0` | distance Levenshtein du matching fuzzy (0 = désactivé) |
| `LASTFM_MATCH_CACHE_TTL_DAYS` | `30` | durée de vie des entrées négatives du cache de matching |
| `LASTFM_UNMATCHED_RETRY_PER_RUN` | `200` | à chaque sync Navidrome, nombre max de couples non matchés dont l'échec a expiré (TTL ci-dessus) retentés, les plus écoutés d'abord ; `0` = désactivé |

### Source des écoutes (Last.fm ou ListenBrainz)

| Variable | Défaut | Description |
|---|---|---|
| `SCROBBLE_SOURCE` | `lastfm` | source des écoutes et des coups de cœur : `lastfm` ou `listenbrainz` |
| `HISTORY_USER` | — | compte filtré par les statistiques de l'historique d'écoutes ; vide = toute la table, toutes sources et tous comptes confondus |
| `LISTENBRAINZ_USER` | — | utilisateur ListenBrainz (aussi utilisé par les recommandations) |
| `LISTENBRAINZ_TOKEN` | — | jeton utilisateur (https://listenbrainz.org/settings/) : relève les quotas en lecture, **requis** pour écrire les coups de cœur |

Avec `listenbrainz`, le premier `app:scrobbles:fetch` part d'une seconde après
la dernière écoute déjà en base (raccord) : l'historique Last.fm importé reste
tel quel, rien n'est réimporté. Une écoute présente des deux côtés (même
seconde, même artiste, même titre, même utilisateur) n'est stockée qu'une fois.

### Recommandations d'artistes

Sources d'artistes similaires à ton top d'écoute, cumulées :

| Source | Prérequis |
|---|---|
| `deezer` | aucun : API publique, sans clé, à partir du nom de l'artiste |
| `listenbrainz-labs` | aucun compte ; seulement pour les artistes dont Navidrome connaît l'identifiant MusicBrainz |
| `listenbrainz` | `LISTENBRAINZ_USER` (recommandations personnalisées) |
| `lastfm` | `LASTFM_API_KEY`, avec un abonnement Last.fm Pro depuis le 01/12/2026 |

| Variable | Défaut | Description |
|---|---|---|
| `RECO_SEED_LIMIT` | `25` | nombre d'artistes de départ (ton top) |
| `RECO_PER_SEED` | `20` | artistes similaires demandés par artiste de départ, à chaque source |
| `RECO_LIMIT` | `50` | taille max de la liste finale |
| `RECO_DEEZER_ENABLED` | `true` | `false` coupe la source Deezer |
| `RECO_LISTENBRAINZ_SIMILAR_ALGORITHM` | `session_based_days_7500_…` | jeu de données de ListenBrainz Labs ; vide coupe la source |

### MusicBrainz

Utilisé par `app:aliases:musicbrainz` (lookup en ligne pour la génération d'alias).

| Variable | Défaut | Description |
|---|---|---|
| `MUSICBRAINZ_USER_AGENT` | — | UA contact-bearing exigé par le ToS MB (ex. `mon-projet/1.0 (mon@mail.tld)`) |
| `MUSICBRAINZ_BASE_URL` | `https://musicbrainz.org/ws/2/` | racine de l'API ; à changer pour viser un mirror ou un mbserver local |

### Lidarr

Optionnel. Quand renseigné, la page **`/listens`** affiche un lien « ⇗ Lidarr » sur chaque scrobble non matché — il ouvre l'écran *Add new* de votre instance pré-rempli avec le nom de l'artiste (ou artiste + album quand l'album est connu).

| Variable | Défaut | Description |
|---|---|---|
| `LIDARR_URL` | — | URL de votre Lidarr (vide = liens masqués) |

### Backups / Historique / Notifications

| Variable | Défaut | Description |
|---|---|---|
| `BACKUP_RETENTION_DAYS` | `7` | rétention des backups |
| `RUN_HISTORY_RETENTION_DAYS` | `90` | rétention de l'historique des runs |
| `NOTIFY_DRIVERS` | — | drivers actifs (`gotify,slack,discord,pushover`) |
| `NOTIFY_ON` | `error` | `error` / `always` / `never` |
| `NOTIFY_GOTIFY_URL` / `…_TOKEN` / `…_PRIORITY` | — | Gotify |
| `NOTIFY_SLACK_WEBHOOK_URL` | — | Slack |
| `NOTIFY_DISCORD_WEBHOOK_URL` | — | Discord |
| `NOTIFY_PUSHOVER_TOKEN` / `…_USER` | — | Pushover |

---

## Interface web

Authentification par utilisateur unique (`APP_AUTH_USER` / `APP_AUTH_PASSWORD`).

| Route | Page |
|---|---|
| `/` | dashboard (état, compteurs, actions rapides) |
| `/stats`, `/listens/stats`, `/navidrome/stats` | statistiques ; `/listens/…` = historique d'écoutes (Last.fm puis ListenBrainz), incluant la **disparité** historique ↔ Navidrome sur `/navidrome/stats` : top mois et années avec le plus d'écoutes sans équivalent Navidrome, bornés au premier scrobble Navidrome. Les anciennes adresses `/lastfm/…` redirigent |
| `/listens/import` | fetch des écoutes de la source active (`SCROBBLE_SOURCE`) |
| `/listens` | historique paginé des écoutes avec filtres (année / mois / jour / artiste / titre / statut), statut de matching Navidrome par ligne, pochette + ♥ loved + liens externes (Last.fm, MusicBrainz, Lidarr, Navidrome) |
| `/navidrome/sync`, `/navidrome/rematch`, `/navidrome/unmatched` | matching/sync Navidrome |
| `/lastfm/aliases`, `/lastfm/artist-aliases` | gestion des alias (piste / artiste) |
| `/navidrome/container/{start,stop}` | contrôle du conteneur Navidrome |
| `/history` | historique des runs |
| `/help` | cheat-sheet : commandes Docker compose, enchaînements, procédure de wipe + ré-import |

---

## API JSON — statistiques d'écoute par jour

Endpoint authentifié exposant des **séries quotidiennes d'écoute** pour un
consommateur externe (issue #250).

**Auth** : token Bearer statique via `APP_API_TOKEN` (vide = API **désactivée**,
fail-closed). En-tête `Authorization: Bearer <token>`.

```
GET /api/stats/daily?from=YYYY-MM-DD&to=YYYY-MM-DD&source=navidrome|lastfm
GET /api/stats/daily/{YYYY-MM-DD}?source=navidrome|lastfm
```

- `source` : `navidrome` (défaut) ou `history` (historique d'écoutes ; `lastfm` en est l'ancien nom, encore accepté jusqu'à la prochaine version majeure) — la réponse la nomme toujours.
- `from`/`to` : bornes incluses (défaut : aujourd'hui) ; plage ≤ 366 jours.
- Les jours sont découpés en **heure locale** (`APP_TIMEZONE`, ex. `Europe/Paris`)
  — pour que SQLite bucketise dans ce fuseau, le conteneur doit tourner avec la
  même zone (le Kernel pose `TZ`/`date_default_timezone` depuis `APP_TIMEZONE`).

```json
{
  "source": "navidrome", "from": "2026-08-01", "to": "2026-08-23",
  "timezone": "Europe/Paris",
  "days": [
    { "day": "2026-08-15", "tracks": 52, "distinct_tracks": 48, "artists": 26,
      "albums": 19, "duration_seconds": 11840, "duration_coverage_pct": 100,
      "loved_added": 1, "top_artist": { "name": "Stupeflip", "plays": 12 } }
  ]
}
```

Points de contrat :

- **un jour sans écoute est servi avec des zéros**, jamais absent ;
- **`duration_seconds`** vient de Navidrome (`media_file.duration`) ; côté
  `history` chaque écoute est rapprochée d'un fichier via `scrobble_sync`, d'où
  **`duration_coverage_pct`** (part des écoutes du jour dont la durée est connue ;
  100 côté `navidrome`) ;
- **`loved_added`** = coups de cœur *posés ce jour-là* (`annotation.starred_at`
  côté Navidrome) — **toujours** cette source, y compris pour `source=history`
  (l'historique d'écoutes n'a pas de date de « love ») ;
- erreurs : `401 {"error":"Unauthorized"}` (token absent/invalide),
  `400 {"error":"…"}` (source/dates invalides).

```bash
curl -H "Authorization: Bearer $APP_API_TOKEN" \
  'https://<host>/api/stats/daily?from=2026-08-01&to=2026-08-23&source=navidrome'
```

---

## Serveur MCP

Serveur [MCP](https://modelcontextprotocol.io) sur **`/mcp`** (Streamable HTTP),
pour piloter navidrome-tools depuis un assistant : connecteur claude.ai,
Claude Code… (issue #276).

**Auth** : OAuth 2.1 seulement : enregistrement dynamique du client, code
d'autorisation avec PKCE S256, écran de consentement derrière la connexion de
l'interface. Aucun cookie de session n'est accepté sur `/mcp`. Sans jeton : `401`
avec `WWW-Authenticate: Bearer resource_metadata="…"`, ce qui lance le parcours
chez le client. Scopes : `mcp` (lecture) et `mcp_write` (outils d'écriture).

| Outil | Rôle |
|---|---|
| `stats_overview`, `stats_daily`, `stats_top` | statistiques d'écoute (Navidrome, Last.fm) |
| `matching_summary`, `unmatched_list`, `unmatched_diagnose` | état du matching, non-matchés et diagnostic |
| `library_search`, `playlists_list` | recherche dans la bibliothèque (ids), playlists connues |
| `playlist_get`, `library_similar` | contenu et profil d'une playlist ; morceaux proches d'une liste d'ids (AudioMuse) |
| `playlist_create` ✍️ | playlist Navidrome à partir d'une liste d'ids |
| `playlist_rename`, `playlist_delete` ✍️ | renommer / supprimer une playlist Navidrome du compte (pas une playlist générée) |
| `described_playlist_create` ✍️ | playlist décrite par une phrase (AudioMuse), régénérée par le cron |
| `alias_create_track`, `alias_create_artist`, `unmatched_retry`, `unmatched_retry_many` ✍️ | réconciliation (relance d'un couple ou d'une série de groupes) |
| `matched_relink_preview` | écoutes déjà écrites que le matching actuel enverrait ailleurs |
| `matched_relink` ✍️ | les déplace (mis en file : le worker arrête Navidrome le temps de l'écriture) |
| `matched_targets_repair` (✍️ hors `dry_run`) | remet d'aplomb les cibles des écoutes écrites dont le morceau a disparu |
| `matched_reconcile` (✍️ hors `dry_run`) | réaligne le suivi local sur Navidrome après une perte d'écritures (restauration) |

✍️ = écriture : listés pour tout jeton, **refusés à l'exécution** sans `mcp_write`
(rien n'est écrit). Une erreur métier (nom pris, id inconnu…) revient comme
une erreur d'outil lisible ; une panne (Navidrome injoignable) reste une erreur
interne.

Configuration (`.env.dist`) :

| Variable | Rôle |
|---|---|
| `APP_PUBLIC_URL` | URL publique, sans `/` final (émetteur OAuth, URLs de découverte). Vide = déduite de la requête |
| `TRUSTED_PROXIES` | reverse proxy qui termine TLS (sinon les URLs annoncées sont en `http://`) |
| `MCP_ALLOWED_HOSTS` | hôtes acceptés sur `/mcp` (protection DNS rebinding), ex. le nom public |
| `OAUTH_ALLOWED_REDIRECT_URIS` | adresses de retour autorisées, en plus du loopback `http://localhost:<port>/callback` ; défaut : callbacks claude.ai |

Les clés OAuth sont créées au démarrage du conteneur web dans `var/oauth`
(`app:oauth:ensure-keys`, idempotent). Les perdre invalide seulement les jetons
émis : les clients se reconnectent.

Derrière un reverse proxy avec SSO, laisser passer sans authentification
`/mcp`, `/token`, `/oauth/register` et `/.well-known/*` : `/authorize` reste
derrière la connexion de l'application.

Révoquer un client : `php bin/console league:oauth2-server:list-clients`, puis
`league:oauth2-server:delete-client <id>` (ses jetons tombent avec lui).

```bash
# Claude Code
claude mcp add --transport http navidrome-tools https://<host>/mcp
```

---

## Commandes console

Toutes via `php bin/console <commande>`. Ajouter `--dry-run` (quand dispo) pour
simuler sans écrire, et `-v` pour plus de détail.

### Récupération des écoutes

#### `app:scrobbles:fetch`
Importe les écoutes de la source active (`SCROBBLE_SOURCE`) dans la table
locale `scrobbles` (incrémental, adapté au crontab). Premier fetch ListenBrainz :
raccord sur la dernière écoute en base.

| Option | Description |
|---|---|
| `--date-min` / `--date-max` | borne la fenêtre `YYYY-MM-DD` (date-max inclut tout le jour) ; sert au rattrapage d'une période |
| `--max-scrobbles` | plafond d'écoutes récupérées (`0` = pas de limite) |
| `--dry-run` | n'écrit rien ; compte aussi les doublons prévus |

#### `app:lastfm:fetch [user]`
Importe l'historique de scrobbles Last.fm dans la table locale `scrobbles`
(incrémental). Adapté au crontab.

| Option | Description |
|---|---|
| `user` (argument) | utilisateur Last.fm (défaut : `LASTFM_USER`) |
| `--api-key` | surcharge `LASTFM_API_KEY` |
| `--date-min` / `--date-max` | borne la fenêtre `YYYY-MM-DD` (date-max inclut tout le jour) |
| `--max-scrobbles` | plafond de scrobbles récupérés (`0` = pas de limite) |
| `--dry-run` | n'écrit rien |

#### `app:lastfm:auth [user]`
Obtient et stocke une **session key** Last.fm (nécessaire pour écrire les
loves : `track.love` / `unlove`).

| Option | Description |
|---|---|
| `user` (argument) | utilisateur Last.fm |
| `--api-key` / `--api-secret` | surcharges des clés API |
| `--password` | mot de passe Last.fm (sinon demandé interactivement) |

### Matching & synchronisation

#### `app:scrobbles:sync-navidrome`
Matche les scrobbles en attente et insère les écoutes résolues dans la table
`scrobbles` de Navidrome. **Écrit dans navidrome.db** (Navidrome doit être
arrêté).

| Option | Description |
|---|---|
| `--dry-run` | matche sans écrire |
| `--limit` | nombre max de lignes traitées (`0` = illimité) |
| `--tolerance` | tolérance (s) pour la déduplication des écoutes (défaut `60`) |
| `--force` | outrepasse le pré-vol conteneur Navidrome |
| `--auto-stop` | arrête puis redémarre automatiquement le conteneur Navidrome |

#### `app:scrobbles:requeue-unmatched`
Re-queue les scrobbles **non-matchés** : remet `unmatched` → `pending` et purge
les négatifs du cache de matching (cible `navidrome`), **sans lancer la
cascade**. Ne touche QUE la DB outils (`scrobble_sync` + `lastfm_match_cache`),
jamais navidrome.db → aucun arrêt de conteneur ni backup. Plus nécessaire après
un ajout de pistes ou la création d'un alias, que le sync rattrape seul : à
garder pour tout rejouer après un changement du matcher, puis laisser `rematch`
(ou `sync-navidrome`) traiter le backlog.

| Option | Description |
|---|---|
| `--target` / `-t` | `navidrome` (défaut, seule cible depuis 2.0.0) |

#### `app:scrobbles:relink`
Déplace des écoutes **déjà écrites** dans Navidrome vers le morceau que choisit
le matching **actuel**, après un correctif : par exemple, des écoutes d'un album
rattachées à sa version instrumentale. Seules les écoutes écrites par
navidrome-tools (`matched`) sont concernées, hors alias et MBID. Les écoutes
enregistrées par Navidrome lui-même ne sont jamais touchées. Pour chaque
écoute : suppression de notre ligne, écriture sur le nouveau morceau (ou
statut `duplicate` si l'écoute y est déjà), recalcul des compteurs des deux
morceaux. Sauvegarde avant écriture. Commencer par `--dry-run`.

| Option | Description |
|---|---|
| `--artist`, `--title`, `--album` | filtres sur l'écoute scrobblée (valeur exacte, insensible à la casse) |
| `--contains` | ces trois filtres deviennent des sous-chaînes (`ABC` attrape aussi `XABCY`) |
| `--from-album` | filtre sur l'album du morceau **actuel**, en sous-chaîne (ex. `Instrumentales`) |
| `--limit` | écoutes examinées (défaut `2000`) |
| `--dry-run` | affiche les déplacements prévus, n'écrit rien |
| `--force` / `--auto-stop` | comme pour `sync-navidrome` |

#### `app:scrobbles:repair-targets`
Fait de nouveau pointer les écoutes déjà écrites vers le morceau sous lequel
Navidrome les garde, quand le morceau enregistré a disparu de la bibliothèque
(identifiants renouvelés par Navidrome). La correspondance se fait à la même
seconde ; une écoute sans correspondance, ou ambiguë, est laissée. Navidrome
n'est que lu. À lancer avant `relink`. Option : `--dry-run`.

#### `app:scrobbles:reconcile-written`
Réaligne `data.db` sur `navidrome.db` quand Navidrome a perdu des écritures
(restauration d'une sauvegarde plus ancienne). Pour chaque écoute tenue pour
écrite :
- présente dans Navidrome : rien ;
- revenue sur un autre morceau à la même seconde : la cible suit ;
- absente : retour en `pending`, réécrite au prochain sync ;
- ambiguë : laissée.

Navidrome n'est que lu. Option : `--dry-run`.

#### `app:scrobbles:rematch`
Re-joue la cascade de matching sur les scrobbles **déjà en attente** (`pending`).
**Ne reset plus** les non-matchés (c'est le rôle de `requeue-unmatched`) :
non destructif, relançable sans risque, éventuellement par lots via `--limit`.

| Option | Description |
|---|---|
| `--target` / `-t` | `navidrome` (défaut, seule cible depuis 2.0.0) |
| `--dry-run` | matche sans écrire |
| `--limit` | nombre max de lignes (`0` = illimité) |
| `--force` | outrepasse le pré-vol conteneur Navidrome |
| `--auto-stop` | arrête/redémarre Navidrome automatiquement |

#### `app:aliases:generate`
**Génère automatiquement** des alias Last.fm → Navidrome à haute confiance pour
les scrobbles non-matchés. Lit Navidrome en lecture seule, n'écrit que les
tables d'alias (`lastfm_alias` / `lastfm_artist_alias`) et purge le cache de
matching concerné. **Idempotente.** Écarte les couples qu'un simple rematch
résoudrait déjà (statut périmé). Lancer `app:scrobbles:requeue-unmatched` puis
`app:scrobbles:rematch` ensuite pour appliquer.

Stratégies (chaque alias par la première qui aboutit) :

- `artist-mbid` — MBID artiste partagé (`scrobbles.mbid_artist` ↔
  `artist.mbz_artist_id`), nom Navidrome possédé différent → **alias artiste**.
- `album-mbid-exact` — `mbid_album` possédé + titre exact (normalisé) unique
  dans l'album → **alias piste**.
- `album-mbid-fuzzy` — idem + titre rapproché par Levenshtein dans l'album.
- `artist-fuzzy` — artiste possédé par son nom + titre fuzzy unique dans son
  catalogue.

| Option | Description |
|---|---|
| `--dry-run` | aperçu (table d'échantillon + résumé), n'écrit rien |
| `--target` / `-t` | jeu de non-matchés à scanner (`navidrome` par défaut) |
| `--no-artist-mbid` | désactive la stratégie alias artiste (MBID) |
| `--no-album-exact` | désactive album-MBID + titre exact |
| `--no-album-fuzzy` | désactive album-MBID + titre fuzzy |
| `--no-artist-fuzzy` | désactive artiste possédé + titre fuzzy |
| `--album-fuzzy-distance` | distance Levenshtein max (album, défaut `5`) |
| `--artist-fuzzy-distance` | distance Levenshtein max (artiste, défaut `2`) |
| `--limit` | nombre max de couples scannés (`0` = illimité) |

#### `app:aliases:musicbrainz`
Complète `app:aliases:generate` (offline, MBID-only) avec une passe **en ligne sur
MusicBrainz** : récupère, pour chaque artiste non-matché, son nom canonique et
ses aliases MB, et les confronte aux artistes possédés. Rattrape les cas que la
normalisation n'attrape pas (`Beatles, The` ↔ `The Beatles`, `Sigur Ros` ↔
`Sigur Rós`, `MPL` ↔ `Ma Pauvre Lucette`…), y compris quand Last.fm n'a jamais
envoyé d'MBID. Lit Navidrome en lecture seule, n'écrit que `lastfm_artist_alias`
et purge le cache de matching concerné.

Stratégie :

- intersecte les noms canoniques + aliases MB (score ≥ 80) avec les artistes
  possédés (`np_normalize`) ;
- **1 match lib unique → UNIQUE** → alias auto-appliqué ;
- **plusieurs matches → AMBIGUOUS** → skip silencieux, ou prompt avec `-i` ;
- **0 match → NO_MATCH** → simplement consigné dans le report.

Throttle obligatoire (MB exige ≈ 1 req/s par UA) ; UA contact-bearing
**requis** dans `MUSICBRAINZ_USER_AGENT` (cf. section *MusicBrainz* plus haut).
Un 503 ou une erreur réseau est réessayé deux fois (après 3 puis 6 s).

Les recherches MusicBrainz sont **mises en cache** par artiste (table
`musicbrainz_artist_search_cache`) pendant 30 à 44 jours, la durée variant
d'un artiste à l'autre pour étaler les expirations : seuls les artistes
nouveaux ou expirés coûtent une requête. Le cache garde les candidats, pas le
verdict, qui est recalculé à chaque passage contre la bibliothèque du moment.
Une recherche en échec n'est pas mise en cache.

Elle ne fait **plus partie du cycle de nuit** (`scripts/navidrome-sync.sh`,
#334) : interroger MusicBrainz à environ une requête par seconde peut prendre
plusieurs heures quand beaucoup d'artistes sont non matchés. Elle se lance à
la main, avec `--limit` pour borner le nombre d'artistes traités.

Lancer `app:scrobbles:requeue-unmatched` puis `app:scrobbles:rematch` ensuite
pour appliquer les alias créés.

| Option | Description |
|---|---|
| `--target` / `-t` | `navidrome` (défaut, seule cible depuis 2.0.0) |
| `--dry-run` | aperçu (échantillon + résumé), n'écrit rien |
| `-i` / `--interactive` | prompt pour trancher les candidats ambigus |
| `--limit` | nombre max d'artistes à requêter (`0` = illimité) |
| `--rate-limit-ms` | délai entre requêtes MB (défaut `1100` ; warning sous `1000`) |

### Favoris (loved / starred)

Les trois commandes `app:loves:*` génériques suivent `SCROBBLE_SOURCE`
(Last.fm : loved tracks ; ListenBrainz : feedback « aimé »). Politique « loved
gagne » : on n'enlève jamais un coup de cœur ni une étoile.

#### `app:loves:pull`
Étoile dans Navidrome les morceaux aimés sur la source (MBID, sinon artiste +
titre). Écrit dans la base Navidrome : `--auto-stop`.

| Option | Description |
|---|---|
| `--auto-stop` · `--dry-run` | — |

#### `app:loves:push`
Aime sur la source les morceaux étoilés dans Navidrome. Last.fm : session key
(`app:lastfm:auth`). ListenBrainz : `LISTENBRAINZ_TOKEN` et un MBID de
recording, pris dans les tags Navidrome ou trouvé par une recherche
ListenBrainz retenue seulement si artiste et titre sont identiques (casse,
apostrophes, espaces et artistes « feat. » ignorés) ; sinon le morceau est
compté `unmatched`. Le résultat de la recherche, trouvé ou non, est gardé
30 jours en cache. Un morceau étoilé qui correspond déjà à un coup de cœur
(même artiste et titre, même MBID, ou même fichier Navidrome) n'est pas aimé
une seconde fois.

| Option | Description |
|---|---|
| `--dry-run` | n'écrit rien ; identifie les morceaux (recherche en lecture seule, cache rempli) |

#### `app:loves:flag-scrobbles`
Marque comme « loved » les écoutes locales des morceaux aimés sur la source.

| Option | Description |
|---|---|
| `--dry-run` | — |

#### `app:lastfm:loved:sync [user]`
Marque rétroactivement comme « loved » les scrobbles locaux dont le titre est
dans la liste des loved Last.fm.

| Option | Description |
|---|---|
| `user` (argument) · `--api-key` · `--dry-run` | utilisateur / clé / simulation |

#### `app:loves:lastfm-to-navidrome [user]`
Propage les titres « loved » Last.fm vers le statut « starred » de Navidrome.

| Option | Description |
|---|---|
| `user` (argument) · `--api-key` · `--auto-stop` · `--dry-run` | — |

#### `app:loves:navidrome-to-lastfm [user]`
Propage les titres « starred » de Navidrome vers les « loved » Last.fm
(nécessite une session key, cf. `app:lastfm:auth`).

| Option | Description |
|---|---|
| `user` (argument) · `--api-key` · `--api-secret` · `--dry-run` | — |

### Statistiques

#### `app:stats:compute`
Calcule et met en cache les statistiques d'écoute depuis la table locale
`scrobbles`.

| Option | Description |
|---|---|
| `--period` | période ciblée |
| `--user` | utilisateur Last.fm (défaut `LASTFM_USER`) |

#### `app:lastfm:stats:compute` · `app:navidrome:stats:compute`
Recalculent le snapshot de stats en cache (Last.fm / Navidrome). Adaptés au
crontab. `app:lastfm:stats:compute` accepte `--user`.

### Maintenance

#### `app:backup:purge`
Supprime les backups plus vieux que `BACKUP_RETENTION_DAYS`. Option `--days`
pour surcharger.

#### `app:history:purge`
Supprime les entrées `run_history` plus vieilles que
`RUN_HISTORY_RETENTION_DAYS`.

---

## Workflow type

```bash
# 1. Récupérer l'historique Last.fm
php bin/console app:lastfm:fetch --max-scrobbles=0

# 2. (optionnel) générer des alias pour les non-matchés résolubles
php bin/console app:aliases:generate --dry-run        # offline, MBID-only
php bin/console app:aliases:generate                  # applique
php bin/console app:aliases:musicbrainz --dry-run     # online, via MusicBrainz
php bin/console app:aliases:musicbrainz               # applique les unique-matches

# 3. Matcher + insérer dans Navidrome (Navidrome arrêté, ou --auto-stop)
php bin/console app:scrobbles:sync-navidrome --auto-stop

# 4. Re-tenter les non-matchés (après ajout de pistes / alias) :
#    requeue-unmatched les remet en attente, rematch les traite.
php bin/console app:scrobbles:requeue-unmatched --target navidrome
php bin/console app:scrobbles:rematch --target navidrome --auto-stop

# 5. Synchroniser les favoris
php bin/console app:loves:lastfm-to-navidrome --auto-stop
```

Ordre recommandé pour les alias : **`app:aliases:generate` →
`app:aliases:musicbrainz` → `app:scrobbles:rematch`** (les deux générateurs
n'écrivent pas dans Navidrome — l'offline d'abord puisqu'il ne coûte rien et
épuise les cas faciles, l'online ensuite pour ce qui reste ; le rematch remet
d'abord en attente les non-matchés couverts par les nouveaux alias, puis les
applique et insère les écoutes nouvellement résolues).

### Note sur le compteur de lecture Navidrome

`app:scrobbles:sync-navidrome` met à jour **deux** tables côté Navidrome :

- `scrobbles` — historique brut, une ligne par écoute importée.
- `annotation` — `play_count` (incrémenté) et `play_date` (mis à jour), c'est
  là que l'UI Navidrome lit le **compteur de lecture** affiché sur chaque
  piste / album / artiste.

Le reconcile annotation est appliqué après chaque batch d'inserts, dans la
même transaction d'écriture. Conséquence pratique : après un sync, les
compteurs de lecture affichés par le client Navidrome reflètent bien tout
l'historique Last.fm importé, pas seulement les écoutes émises depuis
Navidrome lui-même.

---

## Wipe complet + ré-import

Procédure pour repartir d'une page blanche côté Navidrome (par exemple après
un gros nettoyage d'alias ou une refonte de bibliothèque) :

```bash
# 0. Backup explicite — le wrapper scripts/navidrome-sync.sh en fait un
#    automatiquement, sinon copier navidrome.db + -wal + -shm avant.

# 1. Wiper l'historique Navidrome (scrobbles + annotation.play_count) et
#    remettre scrobble_sync en pending.  --dry-run pour preview.
php bin/console app:navidrome:wipe-scrobbles --dry-run
php bin/console app:navidrome:wipe-scrobbles --auto-stop

# 2. (Optionnel) re-fetcher l'historique Last.fm si la base outils n'est pas
#    à jour.  Sinon le wipe n'a touché que Navidrome, pas la base locale.
php bin/console app:lastfm:fetch --max-scrobbles=0

# 3. (Optionnel) re-générer les alias avant le ré-import — typiquement on
#    aura ajouté des pistes ou retouché des alias.
php bin/console app:aliases:generate
php bin/console app:aliases:musicbrainz

# 4. Ré-importer tout l'historique dans Navidrome.  Le sync écrit dans
#    scrobbles ET dans annotation, donc l'UI Navidrome affichera bien les
#    bons compteurs en sortie.
php bin/console app:scrobbles:sync-navidrome --auto-stop

# 5. Recalculer les stats côté outils (le snapshot est stale après un wipe).
php bin/console app:navidrome:stats:compute
```

Ce que la commande de wipe fait, dans une seule transaction Navidrome :

- `DELETE FROM scrobbles WHERE user_id = …` (table d'écoutes vidée).
- `UPDATE annotation SET play_count = 0, play_date = NULL` (compteurs UI
  remis à zéro). `starred` / `rating` / `starred_at` sont **préservés** —
  les coups de cœur survivent au wipe.
- `UPDATE scrobble_sync SET status='pending'` côté outils (le ré-import
  reprend de zéro).

Garde-fous : pré-flight conteneur (sauf `--skip-pre-check`), backup
automatique de la DB Navidrome, prompt de confirmation, run_history avec
métriques. Tout est documenté en plus de détail sur la page **`/help`** de
l'UI web.

---

## Le matching en détail

Pour chaque scrobble, `ScrobbleMatcher` applique en cascade (court-circuit au
premier succès) :

1. **Alias piste** manuel (override total) → matched / skipped.
2. **Alias artiste** → réécrit le nom avant la suite.
3. **Cache de matching** (`lastfm_match_cache`) — réponses connues
   (positives gardées, négatives expirent après `LASTFM_MATCH_CACHE_TTL_DAYS`).
4. **MBID** (`mbid_track` ↔ `mbz_recording_id`).
5. **Triplet** `(artiste, titre, album)` quand l'album est renseigné.
6. **Couple** `(artiste, titre)` avec normalisation + strip `feat.` / version,
   puis une comparaison « à nu » symétrique (bibliothèque et scrobble) :
   `feat.` / `(avec …)` retirés du titre comme de l'artiste, artiste principal
   d'un crédit multiple (`,` `•` `&`…), suffixes de version (« - Original
   Version », « - … Mix », « - Remasterisé », « - Bonus Track », « (Live) »),
   « Part » ≡ « Pt. ».
7. **`track.getInfo`** Last.fm (autocorrection orthographe / MBID canonique).
8. **Fuzzy Levenshtein** (opt-in via `LASTFM_FUZZY_MAX_DISTANCE > 0`).

Normalisation (`np_normalize`) : minuscules, suppression des accents (NFKD) et
de la ponctuation — `Beyoncé` = `Beyonce`, `AC/DC` = `ACDC`, etc.

Un scrobble non matché n'est pas abandonné : au début de chaque sync
Navidrome, repassent en pending :
- les non-matchés des artistes **ajoutés à la bibliothèque** depuis le sync
  précédent (`media_file.created_at`) ;
- ceux que couvre un **alias d'artiste ou de morceau créé** depuis le sync
  précédent (UI, MCP, générateurs) ;
- une part (`LASTFM_UNMATCHED_RETRY_PER_RUN`, les plus écoutés d'abord) de
  ceux dont l'échec en cache a expiré. Un couple retenté ainsi attend ensuite
  un TTL avant d'être repris, même si l'échec n'a pas été mis en cache (clé
  Last.fm refusée, par exemple).

Le premier sync ne fait que poser les repères. Une remise en attente complète
(`app:scrobbles:requeue-unmatched`) n'est donc plus nécessaire en routine : elle
reste utile après un changement du matcher, pour tout rejouer d'un coup.

Les couples insolubles automatiquement se gèrent via les **alias** : UI,
`app:aliases:generate` (offline, MBID-only) ou `app:aliases:musicbrainz`
(online, MB).

---

## Développement

```bash
composer ci          # phpcs + phpstan (niveau 6) + phpunit
composer phpstan
composer phpcs        # PSR-12, 160 colonnes
composer phpcbf       # auto-fix
composer test
```

Conventions :

- **Conventional Commits** : `feat(scope):`, `fix(scope):`, `refactor(scope):`…
- Un test par méthode publique non triviale (fixtures SQLite en mémoire).
- Migrations : une par feature, `VersionYYYYMMDDHHMMSS`.

Voir `DEV.md` (environnement dev) et `CLAUDE.md` (contexte projet, pièges
hérités) pour les détails.
