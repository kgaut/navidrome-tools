# Changelog

Toutes les évolutions notables de ce projet sont documentées ici.

Le format s'appuie sur [Keep a Changelog](https://keepachangelog.com/fr/1.1.0/)
et le projet suit le [versionnage sémantique](https://semver.org/lang/fr/).

## [Non publié]

<!-- Ajouter ici les changements de la prochaine version, sous Ajouté / Modifié / Corrigé / Supprimé. -->

## [2.5.4] - 2026-12-22

### Modifié

- **Cycle de nuit : l'étape « alias MusicBrainz » est retirée** (issue #334).
  Sur une grosse file de non-matchés, elle dépassait deux heures, débordait sur
  le rematch et ne créait aucun alias. `app:aliases:musicbrainz` reste
  disponible à la main ; la ligne est commentée dans `scripts/navidrome-sync.sh`.

### Corrigé

- **Sécurité : `twig/twig` 3.31.1 → 3.32.1** (issue #346). Corrige les quatre
  avis Twig du 21/12/2026 relevés par depsec : CVE-2026-156287 (élevée,
  contournement de la sandbox), CVE-2026-156288 (moyenne, politique
  `__toString()` de la sandbox) et CVE-2026-156285 / CVE-2026-156286 (faibles,
  les blocs d'`embed` et les macros ignoraient la stratégie d'un `autoescape`
  englobant). Seul `composer.lock` change ; `composer audit` ne signale plus rien.

## [2.5.3] - 2026-12-16

### Corrigé

- **Sécurité : composants Symfony 7.4 → 7.4.27** (issue #343). Corrige les
  avis Symfony du 16/12/2026 relevés par depsec, dont CVE-2026-149647
  (critique, contournement d'`UriSigner` dans `psr-http-message-bridge`) et
  les avis de gravité haute sur `http-foundation`, `http-kernel`, `cache`,
  `security-*`, `validator`, `form`, `http-client` et `browser-kit`. Quinze
  paquets montés un à un, sans autre dépendance touchée : `psr-http-message-bridge`,
  `http-foundation`, `http-kernel`, `cache`, `security-core`, `security-http`,
  `security-bundle`, `validator`, `error-handler`, `form`, `http-client`,
  `routing`, `framework-bundle`, `browser-kit`, `dom-crawler`. Seul
  `composer.lock` change ; `composer audit` ne signale plus rien.

## [2.5.2] - 2026-12-14

### Corrigé

- **Rattrapage des non-matchés : les échecs « expirés » ne repassent plus en
  boucle** (issue #341). Depuis que Last.fm refuse la clé d'API, un échec de
  matching n'est plus mis en cache. Le rattrapage du sync remettait donc en
  attente, à chaque passage, les mêmes couples les plus écoutés. Il mémorise
  maintenant ses tentatives (table `unmatched_retry`, migration
  `Version20261214100000`) : un couple retenté attend un TTL avant d'être repris.
  Il cherche aussi l'échec en cache sous l'artiste cible d'un alias, la clé
  qu'écrit le matcher. ADR `0341-matching-tentatives-du-rattrapage-memorisees`.

## [2.5.1] - 2026-12-14

### Corrigé

- **Sécurité : `lcobucci/jwt` 5.6.1 → 5.7.0** (issue #339). Corrige l'avis
  GHSA-g3gx-p6xp-9gxq (gravité moyenne) : `verify()` levait une exception sur
  certaines signatures ECDSA au lieu de les rejeter. Non exploitable ici : le
  serveur OAuth du serveur MCP signe ses jetons en RSA, jamais en ECDSA.

## [2.5.0] - 2026-12-11

### Modifié

- **Non-matchés : remise en attente ciblée sur les nouveaux alias** (issue
  #337). Le rattrapage du sync remet désormais en attente, à chaque passage,
  les non-matchés que couvre un alias d'artiste ou de morceau créé depuis le
  passage précédent. Le requeue complet (`app:scrobbles:requeue-unmatched`)
  n'est plus nécessaire en routine : celui du 01/12/2026 avait remis 91 850
  scrobbles en attente sans en matcher un seul. ADR
  `0337-matching-remise-en-attente-ciblee-plus-de-requeue-mensuel`.

### Corrigé

- **Rematch : un passage interrompu sur des erreurs d'API sort en échec**
  (issue #335). Un passage arrêté après 25 erreurs d'API consécutives laissait
  le reste de la file en attente, mais il était consigné « terminé avec
  succès ». Du 02 au 10/12/2026, la file s'est ainsi arrêtée sans que rien ne
  le signale. `app:scrobbles:sync-navidrome` et `app:scrobbles:rematch` sortent
  désormais en erreur, avec un message explicite, et l'historique des runs
  passe en erreur (donc notifié). Le travail déjà fait reste validé.

## [2.4.0] - 2026-12-10

### Ajouté

- **Recommandations : sources Deezer et ListenBrainz Labs, gratuites et sans
  clé** (issue #332). Depuis que Last.fm exige un abonnement Pro, les
  recommandations d'artistes étaient vides. Deux sources d'artistes similaires
  s'ajoutent, actives par défaut : `deezer` (artistes liés, à partir du nom) et
  `listenbrainz-labs` (artistes écoutés dans les mêmes sessions, à partir de
  l'identifiant MusicBrainz connu de Navidrome). Nouvelles variables
  `RECO_DEEZER_ENABLED` et `RECO_LISTENBRAINZ_SIMILAR_ALGORITHM`. ADR
  `0332-recommandations-sources-gratuites-deezer-et-listenbrainz-labs`.

## [2.3.1] - 2026-12-10

### Corrigé

- **Last.fm : l'erreur « Pro Required » reconnue comme clé refusée** (issue
  #330). Depuis le 02/12/2026, Last.fm répond HTTP 403 avec l'erreur 33 à une
  clé dont le propriétaire n'a pas d'abonnement Pro. Ce code n'était pas
  reconnu : l'erreur remontait telle quelle et faisait échouer l'étape
  recommandations du sync de nuit. Elle est désormais traitée comme une clé
  refusée (#309) : message explicite, pas de nouvel essai, et la source
  Last.fm des recommandations s'arrête sans bloquer les autres.

## [2.3.0] - 2026-11-30

### Modifié

- **Alias MusicBrainz : cache des recherches, sync de nuit nettement plus court**
  (issue #325). `app:aliases:musicbrainz` interrogeait chaque nuit tous les
  artistes non matchés (~3 h à 1 req/s). Les candidats renvoyés par
  MusicBrainz sont désormais gardés 30 à 44 jours par artiste (table
  `musicbrainz_artist_search_cache`, migration `Version20261130120000`) et
  confrontés à la bibliothèque à chaque passage : seuls les artistes nouveaux
  ou expirés sont réinterrogés. Nouveau compteur `cache_hits`.

### Corrigé

- **Alias MusicBrainz : erreurs passagères** (issue #325). Un 503 (limite de
  débit ou surcharge de MusicBrainz) ou une erreur réseau est réessayé deux
  fois, après 3 puis 6 s, au lieu de compter tout de suite en erreur.

## [2.2.3] - 2026-11-30

### Corrigé

- **ListenBrainz : une erreur passagère faisait échouer tout le sync de nuit**
  (issue #324). Une erreur de transport (TLS, connexion, délai), une réponse
  HTTP 5xx ou un corps illisible sont désormais réessayés trois fois, après
  2, 4 puis 8 s, avant d'abandonner. Concerne l'import des écoutes, les
  coups de cœur et les recommandations.

## [2.2.2] - 2026-11-30

### Sécurité

- **Dépendances vulnérables corrigées** (issue #312) : Symfony 7.4.23 → 7.4.24/25
  (doctrine-bridge, framework-bundle, http-client, http-kernel, routing,
  security-core, security-http…) et Twig 3.30.0 → 3.31.1, dans les
  contraintes existantes. `composer audit` ne signale plus rien.

## [2.2.1] - 2026-11-30

### Corrigé

- **Coups de cœur : `app:loves:push` renvoyait chaque nuit les mêmes
  coups de cœur** (issue #323). Un morceau sans MBID dans Navidrome, aimé
  sur ListenBrainz sous une autre graphie, n'était reconnu ni par graphie ni
  par fichier : il était renvoyé à chaque passage. Le MBID identifié (tag ou
  recherche en cache) est désormais comparé aux coups de cœur déjà lus.

## [2.2.0] - 2026-11-28

### Ajouté

- **Coups de cœur : cache des recherches ListenBrainz** (issue #319). Pour un
  morceau étoilé sans MBID, le résultat de la recherche de `app:loves:push`
  (trouvé ou non) est gardé 30 jours (table `listenbrainz_lookup_cache`,
  migration `Version20261128100000`) : les morceaux introuvables ne sont plus
  recherchés à chaque nuit.

### Corrigé

- **Coups de cœur : le dry-run de `app:loves:push` surestimait** (issue
  #319). Il identifie désormais chaque morceau (recherche en lecture seule)
  et compte en `unmatched` ceux que la source ne reconnaît pas, comme le run
  réel.
- **Coups de cœur : `app:loves:push` pouvait aimer une seconde fois un
  morceau** étoilé par `app:loves:pull` sous une autre graphie (issue #319).
  Un morceau qui correspond au même fichier Navidrome qu'un coup de cœur
  existant est désormais reconnu comme déjà aimé. La comparaison stricte de la
  recherche ListenBrainz ignore aussi la casse, les apostrophes, les espaces
  et les artistes « feat. ».
- **`navidrome-sync.sh` : `app:loves:push` passe avant
  `app:loves:flag-scrobbles`** (issue #318). Les coups de cœur que `push`
  écrit sur la source étaient marqués sur les écoutes avec une nuit de retard.

## [2.1.1] - 2026-11-28

### Modifié

- **Coups de cœur : `app:loves:flag-scrobbles` en une seule lecture de la
  table** (issue #318). Les écoutes sont lues une fois pour toute la liste des
  coups de cœur, puis mises à jour par lots, au lieu de deux à quatre parcours
  complets de `scrobbles` par coup de cœur (plusieurs minutes à quelques
  dizaines de minutes ; moins d'une seconde sur un banc d'essai de même
  taille). Règle de rapprochement inchangée. En dry-run, `updated_rows`
  annonce désormais le nombre de lignes qui seraient marquées. Même gain pour
  `app:lastfm:loved:sync`.

## [2.1.0] - 2026-11-27

### Modifié

- **Statistiques calculées sur tout l'historique d'écoutes** (issue #310).
  Elles ne filtrent plus sur `LASTFM_USER` ni sur le compte le plus présent :
  les écoutes venues de ListenBrainz sous un autre nom de compte sont
  comptées. Nouvelle variable `HISTORY_USER` (vide par défaut = toute la
  table) pour restreindre à un compte. Les snapshots changent de clé : ils
  sont vides jusqu'au prochain calcul (`app:lastfm:stats:compute`,
  `app:stats:compute`). ADR
  `0310-stats-historique-d-ecoutes-independant-de-la-source`.
- **Pages « Last.fm » renommées en « historique d'écoutes »** (issue #310).
  Statistiques, tops, liste des écoutes et import passent de `/lastfm/…` à
  `/listens/…` ; les anciennes adresses redirigent (301). La page d'import
  lance un fetch de la source active (`SCROBBLE_SOURCE`), sans saisie
  d'utilisateur ni de clé, et le bouton « ♥ Sync loved » utilise les coups de
  cœur de cette source. Le tableau de bord affiche le dernier fetch de la
  source active.
- **API et MCP : `source=history`** (issue #310) pour l'historique d'écoutes
  (`/api/stats/daily`, `stats_overview`, `stats_daily`). `source=lastfm` reste
  accepté comme ancien nom jusqu'à la prochaine version majeure.

## [2.0.1] - 2026-11-27

### Corrigé

- **Coups de cœur : le dry-run de `app:loves:pull` comptait comme « à
  étoiler » les morceaux déjà étoilés** (issue #310). Il distingue désormais
  `applied` de `already_in_sync` en lisant l'état Navidrome, comme le run
  réel. Même correctif pour `app:loves:lastfm-to-navidrome`.

## [2.0.0] - 2026-11-27

### Ajouté

- **ListenBrainz comme source d'écoutes** (issue #310).
  `SCROBBLE_SOURCE=lastfm|listenbrainz` (défaut `lastfm`) choisit la source de
  la nouvelle commande `app:scrobbles:fetch`, appelée par `navidrome-sync.sh` à
  la place de `app:lastfm:fetch`. Avec ListenBrainz (`LISTENBRAINZ_USER`, jeton
  facultatif), le premier fetch part de la dernière écoute déjà en base
  (raccord, sans réimport de l'historique), puis suit la date du dernier fetch ;
  pagination par `max_ts` et respect de la limite de débit. Chaque écoute
  enregistre sa source (nouvelle colonne `scrobbles.source`, `lastfm` pour
  l'existant). Le dry-run prévoit les doublons. ADR
  `0310-scrobbles-listenbrainz-source-unique-raccord-par-horodatage`.
- **Coups de cœur sur la source active** (issue #310). Nouvelles commandes qui
  suivent `SCROBBLE_SOURCE` : `app:loves:pull` (source → étoiles Navidrome),
  `app:loves:push` (étoiles Navidrome → source) et `app:loves:flag-scrobbles`
  (drapeau `loved` des écoutes). Avec ListenBrainz, les coups de cœur sont le
  feedback « aimé » ; l'écriture exige `LISTENBRAINZ_TOKEN` et un MBID de
  recording (tag Navidrome, sinon recherche ListenBrainz stricte).
  `navidrome-sync.sh` les appelle à la place des commandes Last.fm, qui restent
  disponibles.

### Supprimé

- **Intégration Strawberry retirée** (issue #313, **rupture**). Plus de
  commande `app:scrobbles:sync-strawberry`, de routes `/strawberry/*`, de
  variable `STRAWBERRY_DB_PATH` ni de clé `strawberry` dans l'outil MCP
  `matching_summary`. Les options `--target` n'acceptent plus que `navidrome`
  (défaut inchangé). Une migration supprime l'état de synchro Strawberry et
  les jobs Strawberry en file ; le fichier `var/strawberry_upload/strawberry.db`
  éventuel est à effacer à la main. ADR `0313-integrations-retrait-de-strawberry`.

## [1.13.1] - 2026-11-18

### Corrigé

- **Last.fm : clé d'API refusée gérée proprement** (issue #309). Depuis le
  1er décembre 2026, une clé d'API Last.fm exige un abonnement Last.fm Pro.
  Une clé refusée (erreurs 10 et 26, y compris en HTTP 403) lève désormais une
  erreur explicite, sans retry Messenger (un seul run en échec, une seule
  notification). Le matching continue sans l'étape de correction Last.fm et
  n'enregistre pas de faux négatifs en cache ; la source de recommandation
  Last.fm s'arrête, les autres continuent.

## [1.13.0] - 2026-11-12

### Ajouté

- **MCP : lire une playlist et chercher des morceaux proches** (issue #307).
  Nouveaux outils de lecture : `playlist_get` rend le contenu d'une playlist
  Navidrome (paginé) et son profil (artistes les plus présents, années,
  décennies). `library_similar` propose les morceaux proches sonorement d'une
  liste d'ids (AudioMuse), fusionnés et classés, sources exclues. De quoi créer
  une playlist inspirée d'une autre avec `playlist_create`.

## [1.12.0] - 2026-11-10

### Ajouté

- **MCP : renommer et supprimer une playlist Navidrome** (issue #305). Outils
  d'écriture `playlist_rename` et `playlist_delete` (scope `mcp_write`), sur une
  playlist du compte configuré désignée par son id (`playlists_list`).
  `playlist_delete` exige le nom actuel exact et rend les ids des morceaux pour
  pouvoir la recréer. Refusés sur une playlist générée (le cron la recréerait),
  et le renommage vers le nom d'une playlist générée ou d'une autre playlist.

### Sécurité

- **Dépendances Symfony vulnérables mises à jour** (issue #303) : composants
  7.4 passés en **7.4.23** (`config`, `filesystem`, `framework-bundle`,
  `http-client`, `http-foundation`, `http-kernel`, `routing`, `security-http`,
  `validator`, `yaml`…). `composer audit` : aucun avis restant.

## [1.11.1] - 2026-11-04

### Corrigé

- **`relink` : les filtres `--artist`, `--title`, `--album` étaient des
  sous-chaînes** (issue #300) : un artiste dont le nom est contenu dans celui
  d'un autre attrapait aussi les écoutes de l'autre, sur un outil qui écrit.
  Ils sont désormais exacts (insensibles à la casse) ; `--contains` (CLI) ou
  `contains: true` (MCP `matched_relink_preview` / `matched_relink`) rétablit
  la recherche par sous-chaîne. `--from-album` reste une sous-chaîne.

## [1.11.0] - 2026-11-04

### Ajouté

- **Réconcilier `data.db` avec `navidrome.db` après une perte d'écritures**
  (issue #298), par exemple après la restauration d'une sauvegarde plus
  ancienne. Commande `app:scrobbles:reconcile-written` (`--dry-run`) et outil MCP
  `matched_reconcile` (`dry_run` par défaut). Pour chaque écoute tenue pour
  écrite :
  - présente dans Navidrome sur son morceau (±60 s) : rien ;
  - absente, mais un seul autre morceau joué à la même seconde : la cible
    devient ce morceau (déplacement annulé) ;
  - aucune écoute à cette seconde : retour en `pending`, et le prochain sync la
    réécrit ;
  - plusieurs morceaux à cette seconde : laissée.

  Navidrome n'est que lu.

### Corrigé

- **Écriture refusée si `navidrome.db` est monté comme fichier seul** (issue
  #298). C'est la cause de la corruption du 03/11/2026. La base est en WAL, et
  avec un montage du fichier seul (et non de son dossier), les `-wal` et `-shm`
  de navidrome-tools étaient propres à son conteneur. Ses écritures ignoraient
  le WAL de Navidrome, que Navidrome a ensuite rejoué par-dessus. Les
  sauvegardes, écrites dans la couche du conteneur, disparaissaient à chaque
  recréation. Toute écriture (sync, rematch, relink, loves, wipe) vérifie
  désormais `/proc/self/mountinfo` et refuse un montage de fichier seul. À
  faire : monter le DOSSIER de la base, ex. `./data/navidrome:/data`.
- **Sauvegardes de `navidrome.db` : une copie non vérifiée pouvait évincer les
  sauvegardes saines** (issue #297). `backup()` élaguait au-delà de 3
  sauvegardes sans contrôler la copie. Après une corruption, chaque nouvelle
  copie, corrompue elle aussi, repoussait les sauvegardes saines hors de la
  rétention. La copie passe désormais un `quick_check`. Si elle échoue, elle est
  supprimée, rien n'est élagué et l'opération s'arrête avant toute écriture.
- **Gardes d'écriture inopérantes avec `NAVIDROME_CONTAINER_NAME` vide**
  (issue #296). Le statut était tenu pour sûr et `--auto-stop` ne faisait rien
  : relink, sync et rematch écrivaient sans aucune vérification. Sans nom de
  conteneur, Navidrome est désormais sondé sur `NAVIDROME_URL` (toute réponse
  HTTP = démarré) : l'écriture est refusée s'il répond. La sauvegarde et le
  `quick_check` s'appliquent aussi dans ce cas.
- Le web et le worker ne gardent plus `navidrome.db` ouverte d'une requête ou
  d'un message à l'autre (#298).

## [1.10.1] - 2026-11-03

### Corrigé

- **`relink` : la limite s'appliquait avant le filtre `--from-album`** (issue
  #294). Les `limit` premières écoutes de l'artiste étaient chargées, puis
  filtrées sur l'album actuel : les écoutes concernées au-delà de cette
  fenêtre n'étaient jamais examinées, et rien ne le signalait. Les candidates
  sont désormais lues par pages et filtrées page par page jusqu'à la limite.
  Une coupure est signalée (`truncated`) en CLI, dans le MCP et dans les
  métriques du run.
- Exemples tirés de données d'écoute retirés de ce journal.

## [1.10.0] - 2026-11-03

### Ajouté

- **Remise d'aplomb des cibles des écoutes écrites** (issue #291). En prod, 85 %
  des `target_id` de `scrobble_sync` visent des morceaux disparus de Navidrome
  (identifiants changés depuis l'écriture). La commande
  `app:scrobbles:repair-targets` (`--dry-run`) et l'outil MCP
  `matched_targets_repair` (`dry_run` par défaut) font de nouveau pointer
  chaque écoute vers le morceau sous lequel Navidrome la garde, retrouvé à la
  même seconde. Une écoute sans correspondance, ou avec plusieurs morceaux
  différents à cette seconde, est laissée et comptée. Navidrome n'est que lu,
  seul `data.db` est écrit, sans arrêt du conteneur. C'est un préalable à
  `relink` (#285), qui laisse ces écoutes de côté.

### Corrigé

- **Le matching servait des morceaux disparus de la bibliothèque** (issue #291).
  Une entrée positive du cache, ou un alias, dont le morceau n'existe plus
  (identifiants renouvelés par Navidrome) était rendue telle quelle. Le sync
  écrivait alors une écoute orpheline (clés étrangères non imposées), et
  `relink` aurait déplacé des écoutes vers un morceau inexistant. Le matcher
  vérifie désormais que la cible existe. Sinon, l'entrée de cache est purgée,
  l'alias ignoré, et la cascade rejouée.

## [1.9.1] - 2026-11-03

### Corrigé

- **Sync et rematch tués par « database is locked » quand le web ou le MCP
  écrivait pendant la passe** (issue #290). La passe lisait les écoutes en
  attente par un curseur ouvert d'un bout à l'autre, tout en écrivant sur la
  même connexion. Une écriture concurrente (ici l'émission d'un jeton OAuth du
  connecteur MCP) formait un interblocage, et SQLite échouait aussitôt, malgré
  le `busy_timeout` de 30 s. `ScrobbleSyncRepository::streamPending()` lit
  désormais par pages de 500, curseur fermé avant le traitement, dans le même
  ordre et avec la même limite. Le passage de `data.db` en WAL ne suffisait
  pas : reproduit, il échoue aussi avec un curseur ouvert.
- **`app:scrobbles:relink` pouvait doubler des écoutes** (issue #290, sur
  #285). Si notre ligne Navidrome était introuvable par la cible enregistrée,
  la nouvelle écoute était écrite quand même. Or, en prod, 85 % des cibles de
  `scrobble_sync` visent des morceaux disparus de Navidrome (#291). Une écoute
  dont la cible a disparu n'est plus proposée (`stale_target`), et une ligne
  introuvable n'entraîne plus aucune écriture.
- **Mémoire** : `memory_limit` passe à 512M dans l'image. L'index de la
  bibliothèque gardé en mémoire par le matching (#279, #282) occupe 57 Mo
  (pic à 73 Mo) pour 31 600 morceaux, et `relink` dépassait les 128 Mo par
  défaut de PHP.

## [1.9.0] - 2026-11-03

### Ajouté

- **Déplacer des écoutes déjà écrites dans Navidrome** (issue #285). Le matching
  actuel est rejoué sur les écoutes écrites par navidrome-tools (`matched`,
  hors alias et MBID). Celles qu'il envoie sur un autre morceau sont retirées
  de l'ancien et réécrites sur le nouveau (ou passent en `duplicate` si
  l'écoute y est déjà), puis les compteurs des deux morceaux sont recalculés.
  Les écoutes enregistrées par Navidrome lui-même ne sont jamais touchées.
  Sauvegarde avant écriture. Commande `app:scrobbles:relink` (`--dry-run`,
  filtres sur l'écoute et sur l'album actuel). Outils MCP
  `matched_relink_preview` et `matched_relink` (écriture mise en file : le
  worker arrête Navidrome le temps de l'écriture). Sert à réparer l'historique
  rattaché aux versions instrumentales avant #284.

## [1.8.2] - 2026-11-03

### Corrigé

- **Docker : web et worker appliquaient les migrations en même temps au
  démarrage** (issue #287). Le perdant sortait en erreur (`UNIQUE constraint
  failed: doctrine_migration_versions.version`), puis redémarrait. Une
  migration non idempotente aurait pu s'appliquer à moitié. La migration de
  `docker/entrypoint.sh` passe sous un verrou fichier (`flock
  var/.migrations.lock`) sur le volume partagé : le second conteneur attend,
  puis n'a plus rien à migrer.

## [1.8.1] - 2026-11-03

### Corrigé

- **Matching : des écoutes allaient aux éditions instrumentales au lieu de
  l'album** (issue #284). Le cache de matching, indexé par (artiste, titre) sans
  l'album, était consulté avant le triplet. Un couple résolu une fois (ici vers
  l'édition « … - Instrumentales » d'un album) donnait ce morceau à toutes les
  écoutes suivantes, quel que soit leur album. MBID et triplet passent
  désormais avant le cache. Entre des titres en double, le couple écarte les
  éditions (instrumentales, karaoké, bonus, démos, live, inédits, remixes), sauf
  si l'écoute en nomme une, puis préfère l'album le plus proche de celui
  scrobblé. Migration `Version20261103160000` : vide les positifs en stratégie
  `couple` du cache, recalculés au prochain passage. Les écoutes déjà écrites
  dans Navidrome ne sont pas déplacées (#285).

### Modifié

- **Matching : étapes triplet et couple servies par l'index en mémoire de la
  bibliothèque** (issue #282). Chaque recherche balayait toute la table
  `media_file` en recalculant `np_normalize()` sur chaque ligne, plusieurs fois
  par scrobble non trouvé. Sur 3 000 scrobbles réels : réponses identiques,
  0,2 ms par recherche au lieu de 149 ms. Un sync ou un rematch ne paie plus,
  par écoute ratée, que les appels Last.fm.

## [1.8.0] - 2026-11-03

### Ajouté

- **Rattrapage automatique des non-matchés à chaque sync Navidrome** (issue
  #278). Un scrobble non
  matché n'était jamais retenté sans rematch manuel : un album ajouté après
  l'écoute ne récupérait pas ses scrobbles, et la durée de vie du cache négatif
  ne servait à rien. Au début de chaque sync, `UnmatchedCatchUp` repasse en
  pending les non-matchés des artistes ajoutés à la bibliothèque depuis le sync
  précédent (repère `media_file.created_at`), puis une part de ceux dont l'échec
  a expiré, les plus écoutés d'abord (`LASTFM_UNMATCHED_RETRY_PER_RUN`, 200). Le
  premier sync ne fait que poser le repère.
- **Outil MCP `unmatched_retry_many`** (issue #278) : relance en un appel tous
  les couples non matchés d'une page de `unmatched_list`, avec les mêmes filtres
  (artiste, titre, période).

### Modifié

- **Matching : comparaison « à nu » symétrique** (issue #279). En dernier
  recours, le titre et l'artiste sont comparés sous une forme débarrassée, des
  deux côtés (bibliothèque et scrobble), des `feat.` (avec ou sans
  parenthèses), des `(avec …)` et des suffixes de version (« - Original
  Version », « - … Mix », « - Remasterisé », « - Bonus Track », « (Live) »).
  Cette forme ignore aussi le préfixe horaire « 22h31 - » et réduit « Part » à
  « Pt. ». L'artiste est essayé en entier, sans `feat.`, puis réduit à
  l'artiste principal d'un crédit multiple (`,` `•` `&` `;` `/` `x` `avec`…).
- **Diagnostic des non-matchés** (issue #280) :
  - il suggère aussi les titres de l'artiste qui commencent par le titre écouté
    ou le contiennent ;
  - il diagnostique un crédit multiple sous l'artiste principal ;
  - il ne suggère plus d'artiste éloigné pour les noms courts (une modification
    tolérée par tranche de 5 caractères) ;
  - `unmatched_list` diagnostique tous les groupes servis, sans coupure à 25.
- Un match obtenu par un alias de morceau a la stratégie `alias` (et non plus
  vide, « stratégie ? » côté MCP) (issue #280).

### Corrigé

- Le worker gardait l'index en mémoire de la bibliothèque d'un message à
  l'autre : les morceaux ajoutés restaient invisibles au diagnostic jusqu'au
  redémarrage (`NavidromeRepository` est remis à zéro entre deux messages,
  issue #278).

## [1.7.0] - 2026-10-31

### Ajouté

- **Serveur MCP sur `/mcp`** (issue #276), pour un assistant (connecteur claude.ai,
  Claude Code) : stats d'écoute (`stats_overview`, `stats_daily`, `stats_top`),
  matching (`matching_summary`, `unmatched_list`, `unmatched_diagnose`),
  bibliothèque (`library_search`, `playlists_list`), playlists écrites dans
  Navidrome (`playlist_create` à partir d'ids, `described_playlist_create` via
  AudioMuse) et réconciliation (`alias_create_track`, `alias_create_artist`,
  `unmatched_retry`). `mcp/sdk` 0.9 + `symfony/mcp-bundle` 1.0.0-BETA1.
- **Serveur OAuth 2.1 intégré** (issue #276, `league/oauth2-server-bundle`) :
  découverte (RFC 9728, RFC 8414), enregistrement dynamique de client restreint
  (`authorization_code` + `refresh_token`, adresses de retour claude.ai et
  loopback, 10 demandes/h par IP), PKCE S256 obligatoire, écran de consentement
  derrière la connexion. `/mcp` n'accepte que le jeton. Scopes `mcp` et
  `mcp_write` : les outils d'écriture sont refusés à l'exécution sans
  `mcp_write`. Clés créées au démarrage dans `var/oauth`
  (`app:oauth:ensure-keys`). Nouvelles variables `APP_PUBLIC_URL`,
  `TRUSTED_PROXIES`, `MCP_ALLOWED_HOSTS`, `OAUTH_ALLOWED_REDIRECT_URIS`.
  Migration `Version20261031180000`. Exploitation : README « Serveur MCP ».

### Modifié

- « Re-tenter le matching » (non-matchés) et la création de playlist décrite
  passent par des services partagés avec le MCP (`UnmatchedRetrier`,
  `DescribedPlaylistCreator`), sans changement visible (issue #276).

## [1.6.3] - 2026-10-08

### Corrigé

- **« Kickstart énergique » : le critère « dansant » ne filtrait presque rien**
  (issue #271). Le score `danceable` d'AudioMuse est tassé (médiane ≈ 0,60 sur
  toute la bibliothèque) : le seuil absolu de 0,5 laissait entrer 23 morceaux
  lents sur 50, à peine plus dansants que la moyenne. Le critère devient
  relatif : `danceable` ≥ le `PLAYLIST_KICKSTART_DANCEABLE_PERCENTILE`-ième
  percentile de la bibliothèque (75), comme pour l'énergie.
  `AudioFeatureRepository::moodPercentile()`.

## [1.6.2] - 2026-10-08

### Corrigé

- **Les playlists en erreur passaient inaperçues** (issue #273). Le générateur
  isole chaque playlist : une définition en échec ne bloque pas les autres, mais
  son erreur n'apparaissait que dans le tableau de la commande. Le run de
  génération restait en `success` dans l'historique, sans message ni
  notification. Le run passe désormais en `error`, avec un message par playlist
  en échec (secrets masqués), et la notification part. `app:playlists:generate`
  sort aussi en erreur, pour que `navidrome-playlists.sh` alerte. Nouveau
  paramètre `extractFailure` de `RunHistoryRecorder::record()`.
- **« Empreinte sonore » vide sans erreur** (issue #273). AudioMuse répond `[]`
  en HTTP 200 quand il ne lit pas le top de l'utilisateur (identifiants
  Navidrome périmés dans son registre, ou flask et worker non redémarrés après
  un changement de mot de passe). Une empreinte vide est maintenant une erreur,
  avec un message qui indique où regarder.

## [1.6.1] - 2026-10-08

### Corrigé

- **Images Docker versionnées et `latest` fiable** (issue #261). Les tags de
  release (`1.6.0`, sans `v`) ne déclenchaient pas la CI : aucune image `X.Y.Z`
  n'était publiée et `APP_VERSION` valait `main-<sha>`. La CI réagit désormais
  aux tags `X.Y.Z` et publie `X.Y.Z`, `X.Y`, `X` et `latest`. `latest` désigne
  la dernière release au lieu de suivre `develop` (branche par défaut du dépôt).
  Un groupe `concurrency` annule le run précédent d'une même branche, pour qu'un
  build plus ancien ne puisse plus écraser `:develop`, et la notification ne
  signale plus ces runs annulés comme des échecs. Tags d'image documentés dans
  le README.

## [1.6.0] - 2026-10-08

### Ajouté

- **Playlists « Kickstart énergique » et « Empreinte sonore »** (issue #257).
  « Kickstart énergique » : la Kickstart (morceaux qui ouvrent le plus souvent
  la journée, dans son ordre) limitée aux morceaux dont l'énergie AudioMuse
  dépasse le `PLAYLIST_KICKSTART_ENERGY_PERCENTILE`-ième percentile de la
  bibliothèque (60) et dont le tempo atteint `PLAYLIST_KICKSTART_MIN_BPM` (110)
  ou qui sont dansants (BPM souvent détecté à moitié) ; la Kickstart d'origine
  ne change pas. « Empreinte sonore » : reprend la playlist qu'AudioMuse
  produisait (`POST /api/sonic_fingerprint/generate`), calculée sur le compte
  Navidrome configuré dans AudioMuse, sans envoi d'identifiants.

## [1.5.2] - 2026-10-08

### Sécurité

- **Dépendances vulnérables mises à jour** (issue #252). Symfony passe de 7.2
  (fin de maintenance) à **7.4 LTS** (7.4.20 : `http-foundation`,
  `security-http`, `cache`, `routing`, `runtime`…), Twig de 3.24.0 à **3.30.0**
  (17 avis, dont des critiques) et `squizlabs/php_codesniffer` (outil de dev) à
  3.13.6. `composer audit` : aucun avis restant. Contrainte Flex
  `extra.symfony.require` et `symfony/process` passées à `7.4.*`.

## [1.5.1] - 2026-10-08

### Corrigé

- **`app:audiomuse:sync` échouait en HTTP 400** (issue #257). Les lots de 500
  ids envoyés à `/api/sync?ids=…` donnaient une URL d'environ 11,5 Ko, alors que
  gunicorn (devant AudioMuse) refuse toute ligne de requête de plus de 4 094
  octets : l'import ne passait jamais, et « Course », « Calmes et peu écoutés »
  et « Énergiques oubliées » restaient vides. Le client découpe désormais les
  ids par taille encodée (≤ 3 000 octets, environ 120 ids par appel).

### Sécurité

- **Jetons Subsonic et clés Last.fm masqués dans les logs** (issue #265). Le
  client HTTP de Symfony journalise chaque URL (niveau `info`, affiché par le
  worker `-vv`) : le couple `t`/`s` de Subsonic, rejouable tant que le mot de
  passe ne change pas, se retrouvait dans les logs du conteneur. Le client HTTP
  journalise désormais via `RedactingLogger`, qui masque `t`, `s`, `p`,
  `api_key`, `api_sig`, `sk`, `token`… (`***`) ; les messages d'erreur des
  clients Subsonic et Last.fm, et ceux enregistrés dans l'historique et les
  notifications, sont masqués de la même façon. ⚠️ Changer le mot de passe
  Navidrome du compte utilisé pour invalider les jetons déjà journalisés.

## [1.5.0] - 2026-10-08

### Ajouté

- **Caractéristiques audio d'AudioMuse-AI importées + 3 playlists « soniques »**
  (issue #257). `app:audiomuse:sync` importe tempo, tonalité, énergie, ambiances
  et genres pondérés dans la table `audio_feature` (migration
  `Version20261008080000`), de façon incrémentale : manifeste `GET /api/sync?fields=index`,
  puis détail (sans embeddings) des seuls morceaux nouveaux ou réanalysés, par
  lots de 500 ; les morceaux disparus sont retirés, mais un manifeste vide
  n'efface jamais la table. Run `audiomuse-sync` dans l'historique ;
  `navidrome-playlists.sh` le lance avant la génération (un échec n'empêche pas
  de générer). Nouvelles playlists : **« Course »** (morceaux écoutés entre
  `PLAYLIST_COURSE_BPM_MIN` et `_MAX` BPM, demi-tempo toléré),
  **« Calmes et peu écoutés »** (ambiance « relaxed », ≤ `PLAYLIST_CALMES_MAX_PLAYS`
  écoutes) et **« Énergiques oubliées »** (les plus énergiques des pépites
  oubliées). `NavidromeRepository::getPlayCountsByMediaFileId()` découpe
  désormais ses requêtes par lots de 500.
- **Playlists décrites en texte** (issue #258) — sur `/playlists`, une phrase
  (« piano calme, pluie ») + un nombre de morceaux (+ un plafond d'écoutes
  facultatif) crée une playlist Navidrome à partir de la recherche texte CLAP
  d'AudioMuse-AI (`POST /api/clap/search`), dans l'ordre de pertinence.
  Enregistrée (table `described_playlist`, migration
  `Version20261007220000`), elle apparaît dans « Playlists générées » (slug
  `decrite-<id>`) et se régénère avec les autres ; « Retirer » arrête sa
  régénération sans supprimer la playlist Navidrome. `PlaylistGenerator`
  accepte des fournisseurs de définitions issues des données
  (`PlaylistDefinitionProviderInterface`, tag
  `app.playlist_definition_provider`). Les erreurs d'AudioMuse remontent avec
  leur `error_message` (ex. CLAP désactivé).
- **Playlist « Du connu vers l'oubli »** (issue #259) — un parcours sonore
  d'AudioMuse-AI (`/api/find_path`) qui glisse d'un morceau du top des 30
  derniers jours vers une pépite oubliée, par des titres soniquement proches,
  dans l'ordre du chemin. Extrémités tirées au hasard à chaque génération ;
  jusqu'à 3 paires tentées si AudioMuse ne trouve pas de chemin, puis échec
  (la playlist existante est conservée). Réglages `PLAYLIST_PARCOURS_LENGTH`
  (25) et `PLAYLIST_PARCOURS_START_DAYS` (30), seuils `PLAYLIST_PEPITES_*`
  pour l'arrivée. Nouvelle `AudioMuseClient::findPath()` ; délai des appels
  AudioMuse porté de 30 à 60 s.

## [1.4.1] - 2026-10-07

### Corrigé

- **« Mix de la semaine » ne contenait plus aucune découverte** (issue #255).
  AudioMuse-AI (≥ 3.6) renvoie la réponse de `/api/similar_tracks` en liste à
  la racine du JSON, et non plus sous `similar_songs` : chaque seed revenait
  vide, sans erreur, et la playlist ne contenait que ses seeds. Les deux formes
  sont désormais lues. Si **aucun** seed ne ramène de similaire, la génération
  échoue au lieu d'écraser la playlist par les seuls seeds.
- **AudioMuse : clé envoyée dans le mauvais en-tête** (issue #256). La clé
  part maintenant en `Authorization: Bearer` (l'`API_TOKEN` d'AudioMuse), au
  lieu de `X-API-Key` qu'AudioMuse n'a jamais lu. Un 401/403 fait échouer la
  génération du mix (`AudioMuseAuthException`) au lieu d'être avalé ; un 404
  (morceau non analysé) reste ignoré. `.env.dist` précise la valeur attendue.
- **`app:lastfm:fetch --max-scrobbles=0` ne récupérait plus rien** (issue #253).
  Documentée comme « pas de limite », la valeur `0` était lue comme un plafond
  à zéro : la boucle s'arrêtait avant le premier scrobble, le run finissait en
  `success` avec `fetched=0` et le curseur smart-date ne bougeait pas. Le
  `navidrome-sync.sh` versionné passant cette option, **plus aucun scrobble
  n'était importé** par le cycle nocturne. `0` (ou négatif) = pas de limite ;
  l'option est retirée du script.

## [1.4.0] - 2026-08-23

### Ajouté

- **API JSON `GET /api/stats/daily` (+ `/{day}`)** — séries quotidiennes
  d'écoute agrégées (issue #250), authentifiées par token Bearer
  (`APP_API_TOKEN`). Deux sources nommées (`?source=navidrome|lastfm`), jours
  découpés en heure locale (`APP_TIMEZONE`) et **zéro-remplis**. Par jour :
  morceaux, distincts, artistes, albums, `duration_seconds` +
  `duration_coverage_pct` (durée via `media_file`, rapprochée par `scrobble_sync`
  côté Last.fm), `loved_added` (toujours `annotation.starred_at`) et top artiste.
  Firewall `^/api` stateless + `ApiTokenAuthenticator` (fail-closed si token
  vide), `DailyListeningStatsService`, requêtes par jour sur
  `NavidromeRepository` / `ScrobbleRepository`.

### Modifié

- **`Kernel`** pose désormais aussi `TZ` (C runtime) depuis `APP_TIMEZONE`, pour
  que le bucketing SQLite `'localtime'` de l'API corresponde au fuseau PHP.

## [1.3.0] - 2026-07-17

### Ajouté

- **Playlist « Pépites redécouvertes »** — morceaux rejoués dans le dernier mois
  après ~12 mois de silence, et déjà écoutés avant ce silence (fenêtre de 24
  mois) : de vraies re-découvertes, en aléatoire. Nouvelle
  `PepitesRedecouvertesDefinition` +
  `NavidromeRepository::findRediscoveredGems()` (requête sur l'historique par
  écoute `scrobbles`). Fenêtres configurables via
  `PLAYLIST_PEPITES_REDECOUVERTES_{WINDOW,SILENCE,RECENT}_MONTHS`.

## [1.2.0] - 2026-07-01

### Ajouté

- **Bouton « ↻ Rematcher » par morceau sur `/navidrome/unmatched`** — pour
  déboguer au cas par cas : purge le cache négatif du couple, relance une
  tentative de matching et affiche le résultat (stratégie + cible sur succès,
  ou raison du diagnostic sur échec). Sur succès, les scrobbles du couple sont
  remis en `pending` pour insertion au prochain sync. Lecture seule → n'arrête
  pas Navidrome. Nouvelle route `app_navidrome_unmatched_retry` +
  `ScrobbleSyncRepository::resetCoupleToPending()`.

## [1.1.0] - 2026-07-01

### Ajouté

- **`scripts/navidrome-stats.sh`** — wrapper cron dédié au recalcul des stats
  (`app:stats:compute`, `app:lastfm:stats:compute`, `app:navidrome:stats:compute`).
  Lecture seule, n'arrête pas Navidrome et ne fait pas de backup → cronnable
  fréquemment, y compris en journée. Best-effort (un échec n'interrompt pas les
  autres).

## [1.0.0] - 2026-07-01

Première version taguée de la réécriture v2 (Symfony 7 / PHP 8.4 / FrankenPHP).
L'ancienne POC reste accessible via le tag `poc-v0`.

### Ajouté

- **Import Last.fm** : commande `app:lastfm:fetch` (+ déclenchement UI), table
  `scrobbles` comme source de vérité, suivi de dates intelligent, page
  d'historique des scrobbles avec filtres et statut de matching.
- **Matching & alias** : cascade de matching (`ScrobbleMatcher`), cache de
  matching positif/négatif, génération automatique d'alias
  (`app:aliases:generate`) et suggestions en ligne via MusicBrainz
  (`app:aliases:musicbrainz`).
- **Synchronisation Navidrome** : écriture des écoutes dans `scrobbles`
  (Navidrome ≥ 0.55), arrêt/redémarrage du conteneur, backups automatiques,
  checkpoints intermédiaires pendant les longs runs, résilience aux erreurs
  Last.fm transitoires, commandes `sync-navidrome`, `rematch`,
  `requeue-unmatched`, `wipe-scrobbles`.
- **Synchronisation Strawberry** : import, upload/download, suivi des
  non-matchés et traitement.
- **Loves** : synchronisation des favoris Last.fm ↔ Navidrome (dans les deux
  sens).
- **Playlists** : génération « plugin » via l'API Subsonic (create/replace),
  description en commentaire, activation par playlist, et un large jeu de
  définitions (Hit parade, Retour en arrière, Mix de la semaine, Kickstart,
  Happy birthday, Vieilles/Très vieilles pépites, coups de cœur, découvertes
  récentes, fidèles compagnons, tops mois/année/all-time…).
- **Recommandations** : moteur d'artistes Last.fm avec snapshot asynchrone,
  source ListenBrainz, page de revue et ajout à Lidarr en 1 clic.
- **Stats & dashboard** : commande `app:stats`, pages de stats Last.fm et
  Navidrome, disparité Last.fm ↔ Navidrome, écran « Stats non-matchés »,
  courbe de couverture, streaks d'écoute, heatmap d'activité 12 mois,
  historique quotidien de la bibliothèque, tops artistes/albums/morceaux avec
  filtres de date.
- **Diagnostic** : explication « pourquoi non-matché » sur `/navidrome/unmatched`,
  liens Lidarr / MusicBrainz.
- **Interface** : refonte « Console » (thème sombre, sidebar, design system),
  nouvelle charte graphique, navigation responsive, page d'aide `/help`.
- **Outillage / crontab** : wrappers bash versionnés partageant `navidrome-lib.sh`
  (config via `.env`, notif Gotify) — `navidrome-backup.sh`, `navidrome-sync.sh`
  (cycle de maintenance), `navidrome-rematch.sh`, `navidrome-rematch-full.sh`,
  `navidrome-unmatched-requeue.sh`, `navidrome-playlists.sh`.
- **Infrastructure** : worker Symfony Messenger (transport Doctrine/SQLite),
  `RunHistoryRecorder`, `Notifier` (Gotify/Slack/Discord/Pushover),
  `BackupService`, sessions persistantes ; CI (phpcs, PHPStan, PHPUnit, lint
  Twig, build Docker).

[Non publié]: https://github.com/kgaut/navidrome-tools/compare/2.5.4...HEAD
[2.5.4]: https://github.com/kgaut/navidrome-tools/compare/2.5.3...2.5.4
[2.5.3]: https://github.com/kgaut/navidrome-tools/compare/2.5.2...2.5.3
[2.5.2]: https://github.com/kgaut/navidrome-tools/compare/2.5.1...2.5.2
[2.5.1]: https://github.com/kgaut/navidrome-tools/compare/2.5.0...2.5.1
[2.5.0]: https://github.com/kgaut/navidrome-tools/compare/2.4.0...2.5.0
[2.4.0]: https://github.com/kgaut/navidrome-tools/compare/2.3.1...2.4.0
[2.3.1]: https://github.com/kgaut/navidrome-tools/compare/2.3.0...2.3.1
[2.3.0]: https://github.com/kgaut/navidrome-tools/compare/2.2.3...2.3.0
[2.2.3]: https://github.com/kgaut/navidrome-tools/compare/2.2.2...2.2.3
[2.2.2]: https://github.com/kgaut/navidrome-tools/compare/2.2.1...2.2.2
[2.2.1]: https://github.com/kgaut/navidrome-tools/compare/2.2.0...2.2.1
[2.2.0]: https://github.com/kgaut/navidrome-tools/compare/2.1.1...2.2.0
[2.1.1]: https://github.com/kgaut/navidrome-tools/compare/2.1.0...2.1.1
[2.1.0]: https://github.com/kgaut/navidrome-tools/compare/2.0.1...2.1.0
[2.0.1]: https://github.com/kgaut/navidrome-tools/compare/2.0.0...2.0.1
[2.0.0]: https://github.com/kgaut/navidrome-tools/compare/1.13.1...2.0.0
[1.13.1]: https://github.com/kgaut/navidrome-tools/compare/1.13.0...1.13.1
[1.13.0]: https://github.com/kgaut/navidrome-tools/compare/1.12.0...1.13.0
[1.12.0]: https://github.com/kgaut/navidrome-tools/compare/1.11.1...1.12.0
[1.11.1]: https://github.com/kgaut/navidrome-tools/compare/1.11.0...1.11.1
[1.11.0]: https://github.com/kgaut/navidrome-tools/compare/1.10.1...1.11.0
[1.10.1]: https://github.com/kgaut/navidrome-tools/compare/1.10.0...1.10.1
[1.10.0]: https://github.com/kgaut/navidrome-tools/compare/1.9.1...1.10.0
[1.9.1]: https://github.com/kgaut/navidrome-tools/compare/1.9.0...1.9.1
[1.9.0]: https://github.com/kgaut/navidrome-tools/compare/1.8.2...1.9.0
[1.8.2]: https://github.com/kgaut/navidrome-tools/compare/1.8.1...1.8.2
[1.8.1]: https://github.com/kgaut/navidrome-tools/compare/1.8.0...1.8.1
[1.8.0]: https://github.com/kgaut/navidrome-tools/compare/1.7.0...1.8.0
[1.7.0]: https://github.com/kgaut/navidrome-tools/compare/1.6.3...1.7.0
[1.6.3]: https://github.com/kgaut/navidrome-tools/compare/1.6.2...1.6.3
[1.6.2]: https://github.com/kgaut/navidrome-tools/compare/1.6.1...1.6.2
[1.6.1]: https://github.com/kgaut/navidrome-tools/compare/1.6.0...1.6.1
[1.6.0]: https://github.com/kgaut/navidrome-tools/compare/1.5.2...1.6.0
[1.5.2]: https://github.com/kgaut/navidrome-tools/compare/1.5.1...1.5.2
[1.5.1]: https://github.com/kgaut/navidrome-tools/compare/1.5.0...1.5.1
[1.5.0]: https://github.com/kgaut/navidrome-tools/compare/1.4.1...1.5.0
[1.4.1]: https://github.com/kgaut/navidrome-tools/compare/1.4.0...1.4.1
[1.4.0]: https://github.com/kgaut/navidrome-tools/compare/1.3.0...1.4.0
[1.3.0]: https://github.com/kgaut/navidrome-tools/compare/1.2.0...1.3.0
[1.2.0]: https://github.com/kgaut/navidrome-tools/compare/1.1.0...1.2.0
[1.1.0]: https://github.com/kgaut/navidrome-tools/compare/1.0.0...1.1.0
[1.0.0]: https://github.com/kgaut/navidrome-tools/releases/tag/1.0.0
