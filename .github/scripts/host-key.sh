#!/usr/bin/env bash
# Identité du serveur OVH, vérifiée avant tout déploiement : la clé présentée
# n'est acceptée que si son empreinte est celle épinglée ici. Sinon, le
# déploiement s'arrête au lieu de faire confiance à un inconnu.
# Si OVH change la clé, faire confirmer la nouvelle empreinte par son support
# avant de la remplacer ici.
set -euo pipefail

EMPREINTE="SHA256:VJqZT9gcqZ0ESxSihz8RmP6A6Yy3wZ3tPLavlzsYAj8" # ssh.cluster100.hosting.ovh.net, ED25519

: "${OVH_HOST:?Variable OVH_HOST absente}"
mkdir -p ~/.ssh && chmod 700 ~/.ssh
recue="$(mktemp)"
trap 'rm -f "$recue"' EXIT
ssh-keyscan -T 15 -t ed25519 "$OVH_HOST" > "$recue" 2>/dev/null || true
if ! [ -s "$recue" ]; then
  echo "::error::Le serveur $OVH_HOST n'a pas donné sa clé SSH."
  exit 1
fi
obtenue="$(ssh-keygen -lf "$recue" | awk '{ print $2 }')"
if [ "$obtenue" != "$EMPREINTE" ]; then
  echo "::error::Clé SSH du serveur inattendue : $obtenue au lieu de $EMPREINTE. Déploiement arrêté."
  exit 1
fi
cp "$recue" ~/.ssh/known_hosts
chmod 644 ~/.ssh/known_hosts
echo "Serveur reconnu : $obtenue"
