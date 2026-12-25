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

# ---------- Modifications simultanées ----------
SIMU=cccccccc-0000-4000-8000-000000000002
seed_fixture_song "{\"uuid\":\"$SIMU\",\"title\":\"Morceau Partagé\",\"author\":\"Test\",\"song_key\":\"G\",\"tempo\":100,\"lyrics\":\"[G]Une ligne\",\"tablature\":\"  e|--3--|\\n  B|--0--|\",\"owner_member_id\":3}"
champs() { # champs base ou choix du formulaire donné : arguments curl, un par ligne
  grep -o 'name="\(base\|seen\)\[[a-z_]*\]" value="[0-9a-f]*"' <<<"$1" | sed 's/name="\(.*\)" value="\(.*\)"/\1=\2/'
}
editer() { # editer JARRE "champs de la page" CHAMP=VALEUR… : page renvoyée, puis code
  local jarre=$1 args=() c defaut; mapfile -t base <<<"$2"; shift 2
  for c in "${base[@]}"; do [ -n "$c" ] && args+=(--data-urlencode "$c"); done
  for defaut in "title=Morceau Partagé" "author=Test" "song_key=G" "capo=" "tempo=100" "duration=" "video_url=" \
      "$(printf 'tablature=  e|--3--|\r\n  B|--0--|')" "chords[0]=G" "chords[1]="; do
    [[ " $*" == *" ${defaut%%=*}="* ]] || args+=(--data-urlencode "$defaut")
  done
  for c in "$@"; do args+=(--data-urlencode "$c"); done
  curl -s -b "$jarre" -w '~%{http_code}' --data-urlencode "csrf=$(csrf "$jarre" /sets/new)" "${args[@]}" $BASE/songs/$SIMU/edit
}
fiche() { sql "SELECT ${1:-tempo} FROM partitions_songs WHERE uuid='$SIMU'"; }
versions() { sql "SELECT COUNT(*) FROM partitions_song_versions WHERE song_uuid='$SIMU'"; }
PAGE_A=$(page $JAR2 /songs/$SIMU/edit); BASE_A=$(champs "$PAGE_A")
check "simultané : empreinte de chaque champ" "8" "$(grep -c '^base\[' <<<"$BASE_A")"
check "simultané : l'administrateur change le tempo" "~302" "$(editer $JAR "$BASE_A" tempo=110)"
check "simultané : autre champ accepté" "~302" "$(editer $JAR2 "$BASE_A" capo=2)"
check "simultané : les deux changements gardés" "=110~2=" "=$(fiche tempo)~$(fiche capo)="
check "simultané : tablature intacte" "  e|--3--|" "$(fiche tablature)"
NB_V=$(versions)
CONFLIT=$(editer $JAR2 "$BASE_A" tempo=120 capo=2 "title=Autre titre")
check "simultané : même champ, refus" "~409" "$CONFLIT"
check "simultané : ma saisie montrée" 'Ma saisie : <span class="conflict-value">120' "$CONFLIT"
check "simultané : l'autre valeur montrée" 'Déjà enregistré : <span class="conflict-value">110' "$CONFLIT"
check_absent "simultané : un champ changé d'un seul côté n'est pas en conflit" "<legend>Titre" "$CONFLIT"
check "simultané : rien d'enregistré" "=110~Morceau Partagé~$NB_V=" "=$(fiche)~$(fiche title)~$(versions)="
BASE_C=$(champs "$CONFLIT")
check "simultané : sans choix, toujours refusé" "~409" "$(editer $JAR2 "$BASE_C" tempo=120 capo=2)"
MODE=$(editer $JAR2 "$BASE_C" tempo=120 capo=2 switch=text)
check "simultané : conflit gardé au changement de mode" "Déjà enregistré" "$MODE"
sql_exec "UPDATE partitions_songs SET tempo=111 WHERE uuid='$SIMU'"
check "simultané : choix périmé refusé" "conflict-value\">111" "$(editer $JAR2 "$BASE_C" tempo=120 capo=2 "choice[tempo]=mine")"
sql_exec "UPDATE partitions_songs SET tempo=110 WHERE uuid='$SIMU'"
check "simultané : garder l'autre valeur" "~302" "$(editer $JAR2 "$BASE_C" tempo=120 capo=3 "choice[tempo]=theirs")"
check "simultané : autre valeur gardée, le reste enregistré" "=110~3=" "=$(fiche)~$(fiche capo)="
sql_exec "UPDATE partitions_songs SET capo=2 WHERE uuid='$SIMU'"
check "simultané : garder sa saisie" "~302" "$(editer $JAR2 "$BASE_C" tempo=120 capo=2 "choice[tempo]=mine")"
check "simultané : saisie enregistrée" "=120=" "=$(fiche)="
check "simultané : page d'avant la mise à jour acceptée" "~302" "$(editer $JAR2 "" tempo=90)"
check "simultané : page d'avant la mise à jour enregistrée" "=90=" "=$(fiche)="
check "simultané : deux fois la même valeur" "~302" "$(editer $JAR2 "$BASE_A" tempo=90)"
# Annotations du groupe : même règle
BASE_N=$(champs "$(page $JAR3 /songs/$SIMU)")
annoter() { # annoter JARRE CHAMP=VALEUR…
  local jarre=$1 args=() c; shift
  while read -r c; do args+=(--data-urlencode "$c"); done <<<"$BASE_N"
  for c in "$@"; do args+=(--data-urlencode "$c"); done
  curl -s -b "$jarre" -w '~%{http_code}' --data-urlencode "csrf=$(csrf "$jarre" /sets/new)" "${args[@]}" $BASE/songs/$SIMU/annotations
}
check "simultané : annotations, premier" "~302" "$(annoter $JAR2 "comments=Finir en douceur" "years=2025, 2024")"
check "simultané : annotations, autre champ" "~302" "$(annoter $JAR3 "duration=3:30")"
NOTE=$(page $JAR3 /songs/$SIMU)
for t in "Finir en douceur" "2024, 2025" "Durée 3:30"; do check "simultané : annotation gardée, $t" "$t" "$NOTE"; done
NOTE=$(annoter $JAR3 "comments=Finir fort" "duration=4:00")
check "simultané : annotation, refus" "~409" "$NOTE"
check "simultané : annotation, l'autre valeur montrée" "Finir en douceur</span>" "$NOTE"
check "simultané : annotation, saisie montrée" "Finir fort</span>" "$NOTE"
check "simultané : annotation, rien d'enregistré" "Durée 3:30" "$(page $JAR3 /songs/$SIMU)"
BASE_N=$(champs "$NOTE")
check "simultané : annotation, choix" "~302" "$(annoter $JAR3 "comments=Finir fort" "duration=4:00" "choice[comments]=mine" "choice[duration]=mine")"
check "simultané : annotation, saisie enregistrée" "Finir fort" "$(page $JAR3 /songs/$SIMU)"

# ---------- Capo personnel ----------
CAPO=cccccccc-0000-4000-8000-000000000003
seed_fixture_song "{\"uuid\":\"$CAPO\",\"title\":\"Morceau Capo\",\"author\":\"Test\",\"song_key\":\"G\",\"capo\":2,\"tempo\":100,\"lyrics\":\"## Couplet\\n[G]Une ligne [D/F#]toute simple\\n[Em7] [C]\"}"
capo_page() { page "$1" "/songs/$CAPO/play${2:-}"; }
accords() { grep -o '<div id="sheet".*<div id="metro-dots"' <<<"$1" | grep -o '<span class="ch\(ord-only\)\?">[^<]\+' | sed 's/.*>//' | tr '\n' ' '; }
choix() { grep -o "name=\"capo\" value=\"$2\".*" <<<"$1" | sed 's/<\/li>.*//'; }
P=$(capo_page $JAR2)
check "capo : sans choix, accords du groupe" "G D/F# Em7 C " "$(accords "$P")"
check "capo : bouton du groupe" '>Capo 2 <' "$P"
check "capo : hauteur entendue" "sonne en A" "$P"
check "capo : capo du groupe repéré" "capo du groupe" "$(choix "$P" 2)"
check "capo : accords montrés pour chaque choix" "F C/E Dm7 Bb" "$(choix "$P" 4)"
check "capo : accords à vide signalés" "accords à vide" "$(choix "$P" 2)"
check_absent "capo : barrés non signalés" "accords à vide" "$(choix "$P" 1)"
check "capo : choix enregistré" "302" "$(poster $JAR2 /songs/$CAPO/capo -d "capo=5&item=0")"
P=$(capo_page $JAR2)
check "capo : accords suivent (capo 5 au lieu de 2)" "=E B/D# C#m7 A =" "=$(accords "$P")="
check "capo : bouton du choix" '>Capo 5 · sonne en A <' "$P"
check "capo : même hauteur entendue" "sonne en A" "$P"
check "capo : propre à chaque membre" "G D/F# Em7 C " "$(accords "$(capo_page $JAR3)")"
check "capo : la fiche garde celui du groupe" "Capo 2</span>" "$(page $JAR2 /songs/$CAPO)"
check_absent "capo : la fiche garde ses accords" "B/D#" "$(page $JAR2 /songs/$CAPO)"
CSET=$(nouveau_set $JAR2 "Set capo" shared ""); CLIGNE=$(ajouter_au_set $JAR2 $CSET $CAPO)
DANS="?set=$CSET&item=$CLIGNE"
check "capo : le choix du morceau sert dans le set" "E B/D# C#m7 A " "$(accords "$(capo_page $JAR2 "$DANS")")"
poster $JAR2 /sets/$CSET/items/$CLIGNE -d "transpose=3&capo=1" > /dev/null
check "capo : set transposé, autre capo du groupe" "Bb F/A Gm7 Eb " "$(accords "$(capo_page $JAR3 "$DANS")")"
check "capo : choix personnel dans ce set" "F# C#/F D#m7 B " "$(accords "$(capo_page $JAR2 "$DANS")")"
check "capo : choix pour ce set" "302" "$(poster $JAR2 /songs/$CAPO/capo -d "capo=4&item=$CLIGNE")"
check "capo : accords dans ce set" "G D/F# Em7 C " "$(accords "$(capo_page $JAR2 "$DANS")")"
check "capo : le morceau garde le sien" "E B/D# C#m7 A " "$(accords "$(capo_page $JAR2)")"
poster $JAR2 /songs/$CAPO/capo -d "capo=1&item=$CLIGNE" > /dev/null
check "capo : revenir au groupe dans ce set malgré le choix du morceau" ">Capo 1 <" "$(capo_page $JAR2 "$DANS")"
CPDF=$(page $JAR2 /sets/$CSET/pdf | head -c 4); check "capo : livret du set intact" "%PDF" "$CPDF"
poster $JAR2 /sets/$CSET/duplicate > /dev/null; CSET2=$(sql "SELECT MAX(id) FROM partitions_sets")
check "capo : copié avec le set" "=1=" "=$(sql "SELECT c.capo FROM partitions_member_capos c JOIN partitions_set_items i ON i.id=c.set_item_id WHERE i.set_id=$CSET2")="
poster $JAR2 /sets/$CSET/items/$CLIGNE/remove > /dev/null
check "capo : parti avec la ligne du set" "=0=" "=$(sql "SELECT COUNT(*) FROM partitions_member_capos WHERE set_item_id=$CLIGNE")="
poster $JAR2 /songs/$CAPO/capo -d "capo=2&item=0" > /dev/null
check "capo : celui du groupe ne laisse rien" "=0=" "=$(sql "SELECT COUNT(*) FROM partitions_member_capos WHERE song_uuid='$CAPO' AND set_item_id=0")="
for v in 12 -1 abc ""; do check "capo : « $v » refusé" "422" "$(poster $JAR2 /songs/$CAPO/capo -d "capo=$v&item=0")"; done
check "capo : ligne d'un autre morceau refusée" "404" "$(poster $JAR2 /songs/$CAPO/capo -d "capo=3&item=1")"
check "capo : jeton CSRF exigé" "419" "$(code -b $JAR2 -d "capo=3&item=0" $BASE/songs/$CAPO/capo)"
CPRIVE=$(nouveau_set $JAR3 "Set capo privé" private ""); CLP=$(ajouter_au_set $JAR3 $CPRIVE $CAPO)
check "capo : set privé d'un autre refusé" "404" "$(poster $JAR2 /songs/$CAPO/capo -d "capo=3&item=$CLP")"

# ---------- Notes personnelles ----------
NOTES=cccccccc-0000-4000-8000-000000000004
seed_fixture_song "{\"uuid\":\"$NOTES\",\"title\":\"Morceau Annoté\",\"author\":\"Test\",\"song_key\":\"G\",\"lyrics\":\"## Couplet\\n[G]Une première ligne\\n[C]Une ligne répétée\\n\\n[G] | [D]\\n[C]Une ligne répétée\",\"owner_member_id\":3}"
notes_page() { page "$1" /songs/$NOTES/play; }
reperes() { grep -o 'data-line="[0-9a-f]*"' <<<"$(notes_page $JAR2)" | cut -d'"' -f2 | sed -n "$1p"; }
noter() { # noter JARRE LIGNE TEXTE [ID] : réponse, puis code
  curl -s -b "$1" -w '~%{http_code}' --data-urlencode "csrf=$(csrf "$1" /sets/new)" -d "line=$2&id=${4:-}" --data-urlencode "note=$3" $BASE/songs/$NOTES/notes
}
note_id() { sql "SELECT id FROM partitions_member_notes WHERE song_uuid='$NOTES' AND note LIKE '$1%'"; }
paroles() { sql_exec "UPDATE partitions_songs SET lyrics='$1' WHERE uuid='$NOTES'"; }
check "notes : lignes repérées, sauf la vide" "5" "$(notes_page $JAR2 | grep -o 'data-line=' | grep -c .)"
check "notes : lignes identiques distinguées" "5" "$(notes_page $JAR2 | grep -o 'data-line="[0-9a-f]*"' | sort -u | grep -c .)"
L_DEUX=$(reperes 5)
check "notes : enregistrée" "~200" "$(noter $JAR2 $L_DEUX "Attention <b>break</b>")"
P=$(notes_page $JAR2)
check "notes : texte échappé" "Attention &lt;b&gt;break&lt;/b&gt;" "$P"
check "notes : juste au-dessus de sa ligne" "&lt;/b&gt;</span></div><div data-line=\"$L_DEUX\"" "$P"
check_absent "notes : invisible pour un autre membre" "Attention" "$(notes_page $JAR3)"
check_absent "notes : invisible pour l'administrateur" "Attention" "$(notes_page $JAR)"
check_absent "notes : absente de la fiche" "Attention" "$(page $JAR2 /songs/$NOTES)"
check "notes : note générale" "~200" "$(noter $JAR2 general "Guitare en open de sol")"
check "notes : générale en haut" 'data-duration=""><div class="my-note"' "$(notes_page $JAR2)"
L_UNE=$(reperes 2); noter $JAR2 $L_UNE "Doucement" > /dev/null
poster $JAR2 /songs/$NOTES/capo -d "capo=3&item=0" > /dev/null
check "notes : gardées avec un autre capo" "Doucement</span></div><div data-line=\"$L_UNE\"" "$(notes_page $JAR2)"
NSET=$(nouveau_set $JAR2 "Set notes" shared ""); NLIGNE=$(ajouter_au_set $JAR2 $NSET $NOTES)
check "notes : suivent le morceau dans les sets" "Doucement" "$(page $JAR2 "/songs/$NOTES/play?set=$NSET&item=$NLIGNE")"
paroles "[C]Une ligne répétée
Nouvelle ligne
[Am]Une première [D]ligne
[C]Une ligne répétée"
P=$(notes_page $JAR2)
check "notes : suit sa ligne déplacée, accords changés" "Doucement</span></div><div data-line=\"$L_UNE\"" "$P"
check_absent "notes : rien à replacer" "À replacer" "$P"
paroles "[G]Une ligne réécrite"
P=$(notes_page $JAR2)
check "notes : ligne réécrite, note à replacer" "À replacer, était sur « Une première ligne »" "$P"
check "notes : aucune perdue" "3" "$(grep -o 'class="my-note' <<<"$P" | grep -c .)"
check "notes : à replacer, texte modifiable sur place" "À replacer" "$(noter $JAR2 $L_UNE "Doucement ici" "$(note_id Doucement)")"
L_NEUVE=$(reperes 1)
check "notes : replacée" "~200" "$(noter $JAR2 $L_NEUVE "Doucement ici" "$(note_id Doucement)")"
check "notes : replacée sur la nouvelle ligne" "Doucement ici</span></div><div data-line=\"$L_NEUVE\"" "$(notes_page $JAR2)"
check "notes : ajoutée à celle de la ligne" 'Doucement ici\nAttention' "$(noter $JAR2 $L_NEUVE "Attention" "$(note_id Attention)")"
check "notes : ligne disparue refusée" "~409" "$(noter $JAR2 $L_DEUX "Perdue")"
check "notes : trop longue refusée" "~422" "$(noter $JAR2 general "$(printf 'x%.0s' {1..501})")"
check "notes : 500 caractères accentués acceptés" "~200" "$(noter $JAR3 general "$(printf 'é%.0s' {1..500})")"
NOTE_AUTRE=$(sql "SELECT id FROM partitions_member_notes WHERE member_id<>3 AND song_uuid='$NOTES'")
noter $JAR2 general "" "$NOTE_AUTRE" > /dev/null
check "notes : celle d'un autre intouchable" "=1=" "=$(sql "SELECT COUNT(*) FROM partitions_member_notes WHERE id=$NOTE_AUTRE")="
noter $JAR2 general "" "$(note_id Guitare)" > /dev/null
check_absent "notes : effacée" "Guitare en open" "$(notes_page $JAR2)"
poster $JAR /admin/members/3/impersonate -c $JAR > /dev/null
P=$(notes_page $JAR)
check "notes : administrateur « en tant que »" "en tant que" "$P"
check_absent "notes : cachées « en tant que »" "Doucement ici" "$P"
check_absent "notes : pas de bouton « en tant que »" 'id="notes-btn"' "$P"
check "notes : écriture refusée « en tant que »" "~403" "$(noter $JAR general "Intrus")"
poster $JAR /logout -c $JAR > /dev/null
check "notes : sans CSRF refusé" "419" "$(code -b $JAR2 -d "line=general&note=x" $BASE/songs/$NOTES/notes)"
check "notes : connexion exigée" "302" "$(code -d "line=general&note=x" $BASE/songs/$NOTES/notes)"
poster $JAR2 /sets/$NSET/items/$NLIGNE/remove > /dev/null
poster $JAR2 /songs/$NOTES/trash > /dev/null; poster $JAR /songs/$NOTES/purge > /dev/null
check "notes : effacées avec la partition" "=0=" "=$(sql "SELECT (SELECT COUNT(*) FROM partitions_member_notes WHERE song_uuid='$NOTES')+(SELECT COUNT(*) FROM partitions_member_capos WHERE song_uuid='$NOTES')")="
