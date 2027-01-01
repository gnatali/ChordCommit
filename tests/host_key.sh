#!/usr/bin/env bash
# Identité du serveur de déploiement (.github/scripts/host-key.sh), sans réseau :
# ssh-keyscan et ssh-keygen sont remplacés par des leurres.
set -u
cd "$(dirname "$0")/.."
T=$(mktemp -d); trap 'rm -rf "$T"' EXIT
mkdir "$T/bin"
printf '#!/bin/sh\n[ -n "$CLE" ] || exit 1\necho "$CLE"\n' > "$T/bin/ssh-keyscan"
printf '#!/bin/sh\necho "256 $VUE serveur (ED25519)"\n' > "$T/bin/ssh-keygen"
chmod +x "$T/bin/"*
BONNE=$(sed -n 's/^EMPREINTE="\([^"]*\)".*/\1/p' .github/scripts/host-key.sh)
echecs=0
essai() { # essai "nom" clé empreinte "code attendu, known_hosts écrit ou non"
  rm -rf "$T/home"; mkdir "$T/home"
  HOME="$T/home" PATH="$T/bin:$PATH" CLE="$2" VUE="$3" OVH_HOST=serveur bash .github/scripts/host-key.sh > /dev/null 2>&1
  local obtenu="$?"
  [ -s "$T/home/.ssh/known_hosts" ] && obtenu="$obtenu écrit" || obtenu="$obtenu absent"
  if [ "$obtenu" = "$4" ]; then echo "OK   $1"; else echo "ÉCHEC $1 ($obtenu)"; echecs=1; fi
}
essai "empreinte attendue : serveur accepté" "serveur ssh-ed25519 AAAA" "$BONNE" "0 écrit"
essai "autre empreinte : refusé" "serveur ssh-ed25519 BBBB" "SHA256:autre" "1 absent"
essai "aucune clé reçue : refusé" "" "$BONNE" "1 absent"
[ $echecs -eq 0 ] && echo "Identité du serveur : tout est vert"
