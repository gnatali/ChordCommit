# ChordCommit

Gestionnaire de partitions de guitare et de ukulélé auto-hébergé pour un groupe de
musique : bibliothèque commune privée, accords alignés au-dessus des
paroles, sets de concert, mode « Jouer » sur téléphone, dépôts de
partitions relus par l'administrateur.

*Self-hosted chord-sheet manager for a music group: private shared
library, chords aligned over lyrics, concert set lists, phone play
mode with metronome and autoscroll, member deposits with review.
PHP 8.2+, no framework, no Composer, MySQL or SQLite.*

Conçu pour tourner sur un hébergement mutualisé classique (Apache +
PHP + MySQL) comme sur un petit serveur, sans dépendance externe :
aucun framework, aucun Composer, aucune bibliothèque tierce, les
données restent chez vous.

## Fonctionnalités

- **Bibliothèque privée** : rien n'est visible sans connexion, le site
  est fermé aux moteurs de recherche (`robots.txt`, `noindex`).
  Recherche titre/auteur, tris (titre, auteur, année, durée) avec
  ascenseur par lettre, filtres (dont les partitions avec ou sans texte).
- **Partitions publiques ou privées** par musicien : chacun voit les
  partitions du groupe plus les siennes ; l'administrateur voit tout.
- **Corbeille** : une partition supprimée par son propriétaire ou
  l'administrateur se restaure avec son historique, ses fichiers et sa
  place dans les sets. Suppression refusée si un set partagé à venir ou
  sans date la contient ; suppression définitive par l'administrateur.
- **Éditeur visuel mot à mot** : toucher un mot (ou un fragment de mot)
  pour y poser un accord, suites d'accords sur un même mot, historique
  des versions restaurable, édition réservée au propriétaire et à
  l'administrateur. Un **mode texte** corrige aussi les paroles et les
  sections, accords entre crochets ; passer d'un mode à l'autre garde la
  saisie en cours.
- **Modifications simultanées** : quand deux personnes modifient la même
  partition ou ses annotations, les champs différents sont réunis ; si
  elles ont changé le même, la seconde choisit la valeur à garder.
- **Diagrammes d'accords** générés en SVG, doigtés éditables par
  morceau, barrés déduits automatiquement du doigté.
- **Guitare ou ukulélé** (sol-do-mi-la) : l'instrument se choisit à la
  création ou dans l'éditeur, avec ses diagrammes, son éditeur d'accord et
  sa bibliothèque de doigtés ; filtre et badge dans la liste. Sur la fiche
  et en mode Jouer, chacun peut afficher la partition pour l'autre
  instrument : départ sans capo, accords recalculés pour sonner pareil,
  choix gardé par musicien et par morceau. Les dépôts reconnaissent le
  ukulélé (doigtés à 4 chiffres, accordage, tablature à 4 cordes).
- **Transposition**, tonalité, capo, tempo, tablature, lien vidéo.
- **Mode « Jouer »** : plein écran, défilement automatique à vitesse réglable
  ou selon la durée du morceau (choix gardé dans le profil),
  première et dernière ligne au milieu de l'écran,
  taille du texte réglable et gardée dans le profil, métronome (bouton ♩
  avec le tempo sur téléphone, réglages visibles ailleurs), écran
  gardé allumé en plein écran ou non (Wake Lock), liste du set par-dessus la partition et titre suivant annoncé.
- **Capo personnel** en mode Jouer : chaque musicien choisit son capo, ses
  accords changent pour sonner comme le groupe, et les choix qui donnent
  le plus d'accords à vide sont signalés. Choix gardé par morceau, ou par
  morceau d'un set. Fiche et impressions gardent les accords du groupe.
- **Notes personnelles** en mode Jouer, sur une ligne ou en haut de la
  partition, visibles de leur seul auteur. Elles suivent leur ligne quand
  la partition change ; ligne réécrite, elles attendent en haut.
- **Hors-ligne en concert** : bouton « Préparer le set hors-ligne » sur
  chaque set, pages visitées gardées aussi. Réseau d'abord, copie locale
  au bout de 3 secondes si le réseau est faible. Les copies survivent
  aux mises à jour du site et sont effacées à la déconnexion.
- **Sets de concert** partagés ou privés, liste par groupes (à venir,
  sans date, passés), lecture séparée de l'édition, parties, durées calculées,
  morceaux rangés par glisser-déposer (souris, doigt ou clavier) avec
  enregistrement immédiat et annulation, répertoire à côté du set sur
  grand écran, pauses, morceaux surlignés,
  impression en trois présentations (affiche, conducteur, scène),
  annotations du groupe (« qui joue quoi »), variantes de jeu par
  membre et par morceau (Slide, 12 cordes, Cajon…) avec surcharges
  par set.
- **Dépôts de partitions** PDF/DOCX par les membres, privés par défaut,
  détection de doublons et de mises à jour, relecture par
  l'administrateur via l'API de republication unitaire (voir plus bas).
- **Dépôt par photo** depuis le téléphone : une photo par page (12 au
  plus), feuille repérée et redressée, ordre modifiable, le tout réuni
  en un PDF. Les pages non envoyées restent sur l'appareil jusqu'à
  l'envoi ou la déconnexion. À la relecture, Tesseract (hébergé sur le
  site, `public/assets/tesseract-7.0.0/`) lit les photos dans le
  navigateur : paroles et accords imprimés remplissent le brouillon.
- **Relecture des dépôts sur le site**, sans programme extérieur :
  chaque PDF ou DOCX est analysé au dépôt (accords, sections, tablature),
  l'administrateur corrige le brouillon à côté de l'original, puis publie,
  remplace la fiche existante, garde les deux ou refuse avec un motif.
  Un texte collé s'analyse de la même façon.
- **Membres sans compte** : un musicien sans e-mail ni compétences
  numériques figure dans l'annuaire, les annotations et les sets ;
  une invitation ultérieure se rattache à sa fiche.
- **Français ou anglais** : chacun choisit la langue du site et de ses
  e-mails dans son profil ; l'administrateur la choisit pour un membre
  invité. Sans compte, la page de connexion suit la langue du navigateur
  et propose l'autre. Titres, paroles, noms et variantes restent tels
  qu'ils ont été saisis.
- **Comptes** : invitation par e-mail, mots de passe Argon2id, clés
  d'accès (passkeys WebAuthn, implémentation maison), « rester
  connecté » 90 jours révocable, impersonation administrateur
  (« se connecter en tant que… », journalisée), journal des
  modifications réservé à l'administrateur.
- **Export PDF** sans dépendance : générateur minimal intégré,
  accords au-dessus des mots.
- **E-mails** : pilote `smtp` (relais SMTP authentifié, compte
  d'authentification et adresse d'expédition dissociables), `mail()`
  ou journal local pour les tests.

## Format des partitions

Les paroles sont stockées en texte, l'accord entre crochets juste
avant le fragment de mot qu'il surmonte — y compris à l'intérieur
d'un mot :

```
## Couplet 1
[G]Livin' on Tulsa [D]time
hardco[D]re, [C][G]suite d'accords sur un mot
```

`##` marque un titre de section (affiché en rouge, hors paroles).
Une suite d'accords avant un même mot s'écrit en crochets adjacents
`[C][G]mot`, jamais `[C G]mot`.

## Prérequis

- PHP 8.2 ou plus, extensions : `pdo_mysql` ou `pdo_sqlite`,
  `mbstring`, `fileinfo`, `dom` (dépôts DOCX), `gd` (avatars), `openssl` (passkeys).
- MySQL/MariaDB en production, ou SQLite pour un petit groupe ou les
  tests : même code, DSN configurable. Les tables sont préfixées
  `partitions_`, la base peut donc être partagée avec autre chose.
- Apache avec `.htaccess` (ou équivalent : tout router vers
  `public/index.php`), HTTPS recommandé (passkeys et cookies).
- Un dossier `storage/` inscriptible par PHP, hors racine web.

## Installation

```bash
git clone https://github.com/gnatali/ChordCommit.git
cd ChordCommit
cp config.example.php config.php   # puis remplir : base, URL, e-mails, jeton
php bin/migrate.php
php bin/create-admin.php "Votre nom" admin@example.fr 'mot-de-passe-long'
```

Pointer ensuite la racine web du domaine sur `public/` — seul ce
dossier doit être exposé ; `src/`, `storage/` et `config.php`
restent hors de l'arborescence servie. Avec `cookie_secure` à `true`,
une page ouverte en `http://` se rouvre d'elle-même en `https://`
(script dans la page, sans risque de boucle derrière un répartiteur).
Une redirection dans `public/.htaccess` reste possible en plus, une
fois le certificat en place.

`config.php` contient les secrets (base de données, SMTP, jeton de
synchronisation) : il est dans `.gitignore` et ne doit jamais être
commité. `config.example.php` documente chaque réglage.

Sauvegarde : la base de données **et** `storage/` (pièces jointes et
dépôts y vivent).

## Tester en local

Prérequis : PHP 8.2+ avec `pdo_sqlite`, `mbstring`, `fileinfo`,
`curl` ; Node pour les tests JavaScript (optionnel).

```bash
bash tests/run_tests.sh
```

Le script travaille dans une copie temporaire (votre `config.php` et
`storage/` ne sont pas touchés), y crée un `config.php` de test (SQLite, e-mails en journal
local), lance le serveur PHP intégré et joue la suite d'intégration :
migrations, comptes et invitations, passkeys (authenticator virtuel
ES256), bibliothèque, éditeurs, sets, dépôts, API, journal.

Le hors-ligne est testé deux fois : `tests/test_service_worker.js`
(réseau et caches simulés, toujours joué) et
`tests/test_offline_browser.js` (vrai Chromium, réseau coupé puis lent),
joué seulement si [Playwright](https://playwright.dev) est installé.
Même condition pour `tests/test_set_order_browser.js` (déplacer les
morceaux d'un set à la souris, au doigt et au clavier),
`tests/test_set_print_browser.js` (pages imprimées),
`tests/test_set_play_browser.js` (liste du set en mode Jouer,
morceau suivant et précédent sans quitter le plein écran),
`tests/test_play_text_size_browser.js` (taille du texte en mode Jouer),
`tests/test_play_scroll_mode_browser.js` (défilement à vitesse réglable ou selon la durée),
`tests/test_play_center_browser.js` (première et dernière ligne au milieu),
`tests/test_play_smooth_browser.js` (défilement automatique sans tremblement),
`tests/test_play_wake_lock_browser.js` (pas de mise en veille),
`tests/test_app_mobile_browser.js` (allure d'application sur téléphone,
inchangée au-delà de 640 px),
`tests/test_langue_browser.js` (aucun texte resté en français sur le site
en anglais) et
`tests/test_set_songs_browser.js` (répertoire à côté du set).

À chaque changement de `public/assets/` ou de `public/sw.js`, augmenter
ensemble tous les `?v=` de `src/` (`grep -rn '?v=' src`) et `VERSION` dans
`public/sw.js` : une URL versionnée est servie depuis le cache.

Textes affichés : les écrire en français dans le code, passés à `t('…')`
en PHP ou à `T('…')` en JavaScript, et ajouter leur traduction dans
`src/lang/en.php` ou `public/assets/lang.js`. Un texte sans traduction
s'affiche en français ; `php tests/test_i18n.php` signale les oublis.

La suite complète se joue aussi sur MySQL ou MariaDB (extension `pdo_mysql`) en
indiquant une base **vide** ; une base contenant déjà des tables est
refusée :

```bash
CHORDCOMMIT_TEST_DSN='mysql:host=127.0.0.1;dbname=chordcommit_test;charset=utf8mb4' \
CHORDCOMMIT_TEST_USER=root CHORDCOMMIT_TEST_PASSWORD=test \
bash tests/run_tests.sh
```

Pour explorer à la main :

```bash
php bin/migrate.php
php bin/create-admin.php "Admin" admin@example.fr 'mot-de-passe-long'
php -S 127.0.0.1:8791 -t public public/index.php
```

## Arborescence

```
config.example.php   modèle de configuration (copier en config.php)
public/              racine web (seul dossier exposé)
  index.php          point d'entrée : charge src/, puis essaie les routes
  assets/            style.css, play.js (métronome, défilement),
                     play-menu.js, play-annotate.js (instrument, capo, mode Répétition),
                     set-offline.js (préparation d'un set),
                     deposit-photo.js (dépôt par photo),
                     photo-read.js (lecture des photos), tesseract-7.0.0/, favicon.svg
  sw.js              service worker hors-ligne
src/bootstrap.php    config, PDO, session, CSRF, journal, e-mails, rendu
src/routes/          une page ou action par bloc, un fichier par domaine
                     (auth, songs, sets, deposits, admin, api…)
src/i18n.php         langues : t(), choix de la langue ; textes anglais dans src/lang/en.php
src/page.php         gabarit HTML commun et réponses JSON
src/songs.php, sets.php, set_print.php, deposits.php, deposit_photos.php, photo_reading.php, deposit_review.php, members.php, avatars.php,
    variants.php, sync.php, passkey_pages.php, editor_page.php,
    song_trash.php, concurrent_edit.php, capo.php, play_menu.php, instruments.php, annotations.php
                     fonctions de chaque domaine, utilisées par les routes
src/editor.php       modèle d'édition sans perte des accords/paroles
src/chord_editor.php éditeur visuel de diagrammes d'accords
src/webauthn.php     clés d'accès : CBOR minimal, COSE vers PEM, ES256/RS256/EdDSA
src/pdf.php          générateur PDF minimal
src/pdf_reader.php   lecteur PDF : caractères et positions (pdf_fonts.php : tables)
src/docx_reader.php  lecteur DOCX : positions recalculées d'après les polices
src/sheet_analysis.php
                     analyse d'une partition déposée : accords, sections, tablature
migrations/          migrations SQL versionnées, MySQL et SQLite
bin/migrate.php      applique les migrations
bin/create-admin.php crée le premier administrateur
storage/             fichiers joints et dépôts (hors public, accès direct refusé)
tests/               suite d'intégration et tests unitaires
```

## API de relecture des dépôts

Les dépôts se relisent désormais sur le site (`/deposits/{id}/relecture`) :
chaque fichier est analysé au dépôt, l'administrateur corrige le brouillon
à côté de l'original, puis publie, remplace, garde les deux ou refuse.
L'API ci-dessous sert à l'ancien circuit de relecture hors du site, encore
actif le temps de la transition. Elle republie **fiche par fiche** : aucune
réécriture globale n'est possible. L'API est authentifiée par un jeton secret
(en-tête `X-Sync-Token`, défini dans `config.php`) :

- `GET /api/sync/deposits` — dépôts en attente de relecture ;
- `GET /api/sync/deposits/{id}/file` — fichier déposé ;
- `GET /api/sync/songs/{uuid}` — fiche actuelle, pour comparaison ;
- `POST /api/sync/republish` — republication unitaire, création ou
  remplacement à identité conservée, conflit signalé (409) si la
  fiche a été éditée sur le site depuis la relecture, jamais
  d'écrasement silencieux ;
- `POST /api/sync/deposits/{id}/status` — intégré ou refusé (motif).

## Sécurité

- Mots de passe Argon2id, CSRF sur tous les formulaires, sessions
  HttpOnly/SameSite (+ Secure en HTTPS), limitation des échecs de
  connexion.
- Changement de mot de passe : toutes les sessions ouvertes du compte
  se ferment, les autres liens de réinitialisation en attente aussi.
- « Mot de passe oublié » : 3 demandes par e-mail et 20 par adresse IP
  et par heure, que le compte existe ou non ; jetons expirés purgés.
- En-têtes de sécurité (CSP, HSTS en HTTPS, `nosniff`, cadres refusés)
  envoyés par PHP, donc sans toucher au `.htaccess` du serveur.
- Édition, restauration, séparation d'accord, doigtés et duplication de
  set en transaction : tout est enregistré, ou rien.
- « Rester connecté » : jeton 90 jours, seule l'empreinte SHA-256 du
  validateur est en base, rotation à chaque usage, révocation à la
  déconnexion et au changement de mot de passe.
- Passkeys : défi à usage unique, compteur anti-clonage, clé publique
  seule en base.
- Fichiers déposés stockés hors dossier public, servis après contrôle
  d'accès et du type réel (`finfo`).
- Visibilités vérifiées côté serveur sur chaque surface (liste,
  fiche, mode Jouer, fichiers, PDF, sets, annotations) ; un set privé
  n'est visible que de son propriétaire, administrateur compris.

## Déploiement automatique (GitHub Actions)

Le dépôt contient un workflow de déploiement vers un hébergement
mutualisé en SSH (`.github/workflows/deploy.yml`) : toute pull
request vers `main` lance la suite de tests complète en CI (SQLite,
MySQL et MariaDB), sans déploiement ; tout push sur `main` la relance, puis — si la variable de
dépôt `OVH_DEPLOY_ENABLED` vaut `true` — sauvegarde le serveur (code
et tables `partitions_`, dans `~/backups/`, 10 conservées),
synchronise `public/`, `src/`, `migrations/` et `bin/` par rsync,
applique les migrations et contrôle la page de connexion. Les
fichiers propres au serveur ne sont jamais écrasés : `config.php`,
`storage/`, `public/.htaccess`, `public/favicon.ico`,
`public/.user.ini`. Un lancement manuel du workflow propose un mode
simulation (`dry_run`) qui liste les changements sans rien écrire.

Configuration dans *Settings → Secrets and variables → Actions* :
secret `OVH_SSH_KEY` (clé privée SSH dédiée au déploiement, dont la
clé publique est installée sur le compte d'hébergement), variables
`OVH_HOST`, `OVH_USER`, `OVH_PATH`, `OVH_URL` et
`OVH_DEPLOY_ENABLED`. L'empreinte SSH du serveur est épinglée dans
`.github/scripts/host-key.sh` : à adapter si votre hébergeur n'est pas le même.

## Licence

Copyright © 2026 Guillaume (gnatali).

ChordCommit est un logiciel libre sous licence
[GNU Affero General Public License v3](LICENSE) : vous pouvez
l'utiliser, l'étudier, le modifier et le redistribuer ; si vous le
proposez en service en ligne, vous devez en publier le code source
correspondant.

Aucune partition n'est fournie avec le logiciel : le contenu que vous
y déposez reste le vôtre, et il vous appartient de respecter les
droits des auteurs des morceaux.
