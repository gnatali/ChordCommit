# Corbeille, modifications simultanées, capo et notes personnels.
# Inclus par tests/run_tests.sh, dont il utilise les fonctions et les comptes :
# $JAR (administrateur), $JAR2 (Laurent, membre 3), $JAR3 (autre membre).

poster() { # poster JARRE CHEMIN [champs curl…] : code HTTP
  local jarre=$1 chemin=$2; shift 2
  code -b "$jarre" --data-urlencode "csrf=$(csrf "$jarre" /sets/new)" "$@" "$BASE$chemin"
}
page() { curl -s -b "$1" "$BASE$2"; }
nouveau_set() { # nouveau_set JARRE NOM VISIBILITÉ DATE : identifiant
  poster "$1" /sets/new --data-urlencode "name=$2" -d "visibility=$3&event_date=$4" > /dev/null
  sql "SELECT MAX(id) FROM partitions_sets"
}
ajouter_au_set() { # ajouter_au_set JARRE SET UUID : identifiant de la ligne
  poster "$1" "/sets/$2/items" -d "song_uuid=$3&part_id=$(sql "SELECT MIN(id) FROM partitions_set_parts WHERE set_id=$2")" > /dev/null
  sql "SELECT MAX(id) FROM partitions_set_items WHERE set_id=$2"
}

# ---------- Corbeille ----------
CORB=cccccccc-0000-4000-8000-000000000001
CORB_FICHIER=$(printf '%%PDF-1.4 corbeille' | base64)
seed_fixture_song "{\"uuid\":\"$CORB\",\"title\":\"Morceau Jetable\",\"author\":\"Test\",\"lyrics\":\"[G]Une ligne\",\"owner_member_id\":3,\"files\":[{\"filename\":\"jetable.pdf\",\"content_base64\":\"$CORB_FICHIER\"}]}"
CORB_CHEMIN=storage/$(sql "SELECT storage_path FROM partitions_song_files WHERE song_uuid='$CORB'")
check "corbeille : bouton du propriétaire" "/songs/$CORB/trash\"" "$(page $JAR2 /songs/$CORB)"
check_absent "corbeille : pas de bouton pour les autres" "/songs/$CORB/trash" "$(page $JAR3 /songs/$CORB)"
check "corbeille : suppression par un autre refusée" "403" "$(poster $JAR3 /songs/$CORB/trash)"
check "corbeille : sans CSRF refusé" "419" "$(code -b $JAR2 -X POST $BASE/songs/$CORB/trash)"
CORB_SET=$(nouveau_set $JAR2 "Fête du lac" shared "")
CORB_LIGNE=$(ajouter_au_set $JAR2 $CORB_SET $CORB)
check "corbeille : set sans date nommé" "Fête du lac" "$(page $JAR2 /songs/$CORB/trash)"
check "corbeille : set sans date, refus" "409" "$(poster $JAR2 /songs/$CORB/trash)"
sql_exec "UPDATE partitions_sets SET event_date='$(date +%F)' WHERE id=$CORB_SET"
check "corbeille : set du jour, refus" "409" "$(poster $JAR2 /songs/$CORB/trash)"
check "corbeille : refus sans effet" "=1=" "=$(sql "SELECT COUNT(*) FROM partitions_songs WHERE uuid='$CORB' AND deleted_at IS NULL")="
sql_exec "UPDATE partitions_sets SET event_date='2020-01-01' WHERE id=$CORB_SET"
CORB_PRIVE=$(nouveau_set $JAR3 "Répétition secrète" private "")
ajouter_au_set $JAR3 $CORB_PRIVE $CORB > /dev/null
CORB_PAGE=$(page $JAR2 /songs/$CORB/trash)
check "corbeille : set passé annoncé" "Fête du lac" "$CORB_PAGE"
check "corbeille : set privé d'un autre signalé" "set privé d’un autre musicien" "$CORB_PAGE"
check_absent "corbeille : set privé d'un autre jamais nommé" "Répétition secrète" "$CORB_PAGE"
check "corbeille : set passé, accepté" "302" "$(poster $JAR2 /songs/$CORB/trash)"
check "corbeille : confirmation" "vous pouvez la restaurer" "$(page $JAR2 /songs/trash)"
check_absent "corbeille : absente de la liste" "Morceau Jetable" "$(page $JAR2 /songs)"
check "corbeille : fiche introuvable" "404" "$(code -b $JAR2 $BASE/songs/$CORB)"
check "corbeille : listée pour le propriétaire" "Morceau Jetable" "$(page $JAR2 /songs/trash)"
check_absent "corbeille : pas de suppression définitive pour un membre" "/purge" "$(page $JAR2 /songs/trash)"
check_absent "corbeille : invisible pour un autre membre" "Morceau Jetable" "$(page $JAR3 /songs/trash)"
check "corbeille : l'administrateur voit tout" "/songs/$CORB/purge" "$(page $JAR /songs/trash)"
check "corbeille : ligne du set passé" "supprimé du répertoire" "$(page $JAR2 /sets/$CORB_SET)"
check "corbeille : hors du compte du set" "0 morceau" "$(page $JAR2 /sets/$CORB_SET)"
check "corbeille : hors du compte de la liste des sets" "=0=" "=$(page $JAR2 /sets | grep -o "href=\"/sets/$CORB_SET\".*" | head -1 | sed 's/<\/li>.*//' | grep -c '1 morceau')="
check "corbeille : restauration par un autre refusée" "404" "$(poster $JAR3 /songs/$CORB/untrash)"
check "corbeille : définitive interdite au membre" "403" "$(poster $JAR2 /songs/$CORB/purge)"
poster $JAR /songs/$CORB/purge > /dev/null
check "corbeille : définitive refusée, encore dans un set" "=1=" "=$(sql "SELECT COUNT(*) FROM partitions_songs WHERE uuid='$CORB'")="
check "corbeille : restauration" "302" "$(poster $JAR2 /songs/$CORB/untrash)"
check "corbeille : fichier retrouvé" "jetable.pdf" "$(page $JAR2 /songs/$CORB)"
check "corbeille : place retrouvée dans le set" "item=$CORB_LIGNE" "$(page $JAR2 /sets/$CORB_SET)"
check "corbeille : journal" "2" "$(sql "SELECT COUNT(*) FROM partitions_journal WHERE entity_id='$CORB' AND action IN ('song.trash','song.untrash')")"
poster $JAR2 /songs/$CORB/annotations -d "years=2019&comments=Intro" > /dev/null
poster $JAR2 /songs/$CORB/trash > /dev/null
sql_exec "UPDATE partitions_sets SET deleted_at='2026-01-01 00:00:00' WHERE id IN ($CORB_SET,$CORB_PRIVE)"
check "corbeille : suppression définitive" "302" "$(poster $JAR /songs/$CORB/purge)"
check "corbeille : tout est effacé" "=0=" "=$(sql "SELECT (SELECT COUNT(*) FROM partitions_songs WHERE uuid='$CORB')+(SELECT COUNT(*) FROM partitions_song_years WHERE song_uuid='$CORB')+(SELECT COUNT(*) FROM partitions_song_files WHERE song_uuid='$CORB')+(SELECT COUNT(*) FROM partitions_set_items WHERE song_uuid='$CORB')")="
check "corbeille : fichier effacé du disque" "absent" "$([ -f "$CORB_CHEMIN" ] && echo encore || echo absent)"
