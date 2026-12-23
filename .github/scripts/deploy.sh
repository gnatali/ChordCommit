#!/usr/bin/env bash
# Déploiement ChordCommit vers l'hébergement OVH, lancé par GitHub Actions
# (voir .github/workflows/deploy.yml). Peut aussi être lancé à la main avec
# les mêmes variables d'environnement et une clé SSH dans ~/.ssh/id_ed25519.
#
# Principes :
# - synchronisation dossier par dossier, jamais de --delete sur tout le home
#   (l'application vit à la racine du compte d'hébergement) ;
# - fichiers serveur jamais écrasés : config.php, storage/ (données),
#   public/.htaccess (redirections propres au site), public/favicon.ico,
#   public/.user.ini, .ovhconfig, .ssh/ ;
# - sauvegarde code + tables partitions_ avant tout déploiement réel ;
# - migration puis contrôle santé ; tout échec fait échouer l'Action.
set -euo pipefail

: "${OVH_HOST:?Variable OVH_HOST absente}"
: "${OVH_USER:?Variable OVH_USER absente}"
OVH_PATH="${OVH_PATH:-.}"
DRY_RUN="${DRY_RUN:-0}"
SHA="${GITHUB_SHA:-manuel}"
REMOTE="$OVH_USER@$OVH_HOST"
SSH=(ssh -i "$HOME/.ssh/id_ed25519" -o IdentitiesOnly=yes
     -o StrictHostKeyChecking=yes -o ConnectTimeout=15)
RSYNC_SSH="ssh -i $HOME/.ssh/id_ed25519 -o IdentitiesOnly=yes -o StrictHostKeyChecking=yes -o ConnectTimeout=15"

cd "$(dirname "$0")/../.."

echo "== Connexion SSH à $REMOTE =="
"${SSH[@]}" "$REMOTE" 'echo "connecté : $(whoami)@$(hostname), $(php -v | head -1)"'

if [ "$DRY_RUN" = "1" ]; then
  echo "== SIMULATION : changements qui seraient synchronisés =="
  RSYNC_OPTS=(-azn --delete --itemize-changes)
else
  echo "== Sauvegarde serveur (code + tables partitions_) =="
  "${SSH[@]}" "$REMOTE" "cd '$OVH_PATH' && php -- '$SHA'" < .github/scripts/remote-backup.php
  RSYNC_OPTS=(-az --delete)
fi

sync_dir() { # sync_dir <dossier> [exclusions rsync...]
  local dir="$1"; shift
  echo "-- $dir/"
  rsync "${RSYNC_OPTS[@]}" -e "$RSYNC_SSH" "$@" "$dir/" "$REMOTE:$OVH_PATH/$dir/"
}

echo "== Synchronisation =="
# src/ avant public/ : index.php charge les fichiers de src/, qui doivent donc
# déjà être en place quand sa nouvelle version arrive.
sync_dir src
sync_dir public --exclude '.htaccess' --exclude 'favicon.ico' --exclude '.user.ini'
sync_dir migrations
sync_dir bin
echo "-- config.example.php et storage/.htaccess"
rsync "${RSYNC_OPTS[@]}" -e "$RSYNC_SSH" config.example.php "$REMOTE:$OVH_PATH/config.example.php"
rsync "${RSYNC_OPTS[@]}" -e "$RSYNC_SSH" storage/.htaccess "$REMOTE:$OVH_PATH/storage/.htaccess"

if [ "$DRY_RUN" = "1" ]; then
  echo "== Simulation terminée : rien n'a été écrit sur le serveur =="
  exit 0
fi

echo "== Permissions, migration, marqueur de déploiement =="
"${SSH[@]}" "$REMOTE" "cd '$OVH_PATH' && \
  find public src migrations bin -type d -exec chmod 755 {} + && \
  find public src migrations bin -type f -exec chmod 644 {} + && \
  chmod 700 storage && chmod 600 config.php && \
  php bin/migrate.php && \
  printf 'commit %s\ndéployé le %s UTC\n' '$SHA' \"\$(date -u '+%Y-%m-%d %H:%M:%S')\" > deploy-info.txt && \
  cat deploy-info.txt"

if [ -n "${OVH_URL:-}" ]; then
  echo "== Contrôle santé : $OVH_URL/login =="
  page="$(curl -fsS --max-time 30 "$OVH_URL/login")"
  grep -q 'noindex' <<<"$page" || { echo "::error::noindex absent de la page de connexion"; exit 1; }
  grep -qi 'Partitions' <<<"$page" || { echo "::error::page de connexion inattendue"; exit 1; }
  echo "OK : page de connexion servie, noindex présent"
fi

echo "== Déploiement terminé =="
