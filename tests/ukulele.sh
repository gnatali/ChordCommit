# Partitions de ukulélé : création, édition, doigtés, choix de l'instrument, dépôts.
# Inclus par tests/run_tests.sh après corbeille_edition_capo_notes.sh, dont il
# utilise aussi les fonctions (page, poster, champs, accords…).

editer_uke() { # editer_uke JARRE "champs de la page" CHAMP=VALEUR… : page renvoyée, puis code
  local jarre=$1 args=() c defaut; mapfile -t base <<<"$2"; shift 2
  for c in "${base[@]}"; do [ -n "$c" ] && args+=(--data-urlencode "$c"); done
  for defaut in "title=Bateau de Papier" "author=Test" "song_key=C" "capo=2" "tempo=90" "duration=" "video_url=" "tablature="; do
    [[ " $*" == *" ${defaut%%=*}="* ]] || args+=(--data-urlencode "$defaut")
  done
  for c in "$@"; do args+=(--data-urlencode "$c"); done
  curl -s -b "$jarre" -w '~%{http_code}' --data-urlencode "csrf=$(csrf "$jarre" /sets/new)" "${args[@]}" $BASE/songs/$UKE/edit
}
doigter() { # doigter JARRE UUID ACCORD DOIGTÉ [champ=valeur…] : réponse JSON
  local jarre=$1 uuid=$2 nom=$3 doigte=$4; shift 4
  curl -s -b "$jarre" -H 'X-Requested-With: fetch' --data-urlencode "csrf=$(csrf "$jarre" /sets/new)" \
    --data-urlencode "original_name=$nom" --data-urlencode "name=$nom" -d "fingering=$doigte&base_fret=1" "$@" $BASE/songs/$uuid/chord-fingering
}
uke_champ() { sql "SELECT $1 FROM partitions_songs WHERE uuid='$UKE'"; }
diagrammes() { grep -o 'doigté [0-9x]*' <<<"$1" | cut -d' ' -f2 | sort -u | tr '\n' ' '; }

# ---------- Création, liste, fiche ----------
check "ukulélé : proposé à la création" '<option value="ukulele">Ukulélé</option>' "$(page $JAR2 /songs/new)"
poster $JAR2 /songs/new --data-urlencode "title=Bateau de Papier" -d "author=Test&song_key=C&capo=2&tempo=90&visibility=public&instrument=ukulele&confirm_similar=1" \
  --data-urlencode "lyrics=## Couplet
[C]Petit bateau [Am]vogue
[F]Vers le [G7]large" > /dev/null
UKE=$(sql "SELECT uuid FROM partitions_songs WHERE title='Bateau de Papier'")
check "ukulélé : enregistré" "=ukulele=" "=$(uke_champ instrument)="
FICHE_UKE=$(page $JAR2 /songs/$UKE)
check "ukulélé : diagrammes à 4 cordes" "=0003 0212 2000 2010 =" "=$(diagrammes "$FICHE_UKE")="
check "ukulélé : badge sur la fiche" 'badge-instrument">Ukulélé' "$FICHE_UKE"
check "ukulélé : filtre de la liste" "Bateau de Papier" "$(page $JAR2 "/songs?instrument=ukulele")"
check_absent "ukulélé : filtre, pas de guitare" "Morceau Capo" "$(page $JAR2 "/songs?instrument=ukulele")"
check_absent "guitare : filtre, pas de ukulélé" "Bateau de Papier" "$(page $JAR2 "/songs?instrument=guitar")"
check "ukulélé : badge dans la liste" 'badge-instrument">Ukulélé' "$(page $JAR2 "/songs?instrument=ukulele")"
check "instrument : filtre illisible ignoré" "200" "$(code -b $JAR2 "$BASE/songs?instrument[]=x")"
check_absent "guitare : aucun badge sur la fiche" 'badge-instrument' "$(page $JAR2 /songs/$CAPO)"
poster $JAR2 /songs/new -d "title=Instrument Inventé&author=Test&instrument=banjo&confirm_similar=1" > /dev/null
check "instrument : valeur inconnue, guitare" "=guitar=" "=$(sql "SELECT instrument FROM partitions_songs WHERE title='Instrument Inventé'")="

# ---------- Doigtés ----------
EDITEUR=$(page $JAR2 /songs/$UKE/edit)
check "ukulélé : éditeur d'accord accordé en sol-do-mi-la" 'data-open-midi="[67,60,64,69]"' "$EDITEUR"
check "guitare : éditeur d'accord à 6 cordes" 'data-open-midi="[40,45,50,55,59,64]"' "$(page $JAR /songs/$CAPO/edit)"
check "ukulélé : doigté à 6 cordes refusé" '"ok":false' "$(doigter $JAR2 $UKE C x32010)"
check "ukulélé : doigté du morceau" '"ok":true' "$(doigter $JAR2 $UKE C 5433)"
check "ukulélé : page de guitare périmée refusée" "a changé : rechargez" "$(doigter $JAR2 $UKE C 5433 -d instrument=guitar)"
check "ukulélé : doigté du morceau affiché" "5433 " "$(diagrammes "$(page $JAR2 /songs/$UKE)")"
check "ukulélé : bibliothèque partagée" '"ok":true' "$(doigter $JAR $UKE Am 2003 -d scope=shared)"
check "ukulélé : bibliothèque partagée affichée" "2003 " "$(diagrammes "$(page $JAR2 /songs/$UKE)")"
seed_fixture_song '{"uuid":"dddddddd-0000-4000-8000-000000000001","title":"Guitare Témoin","author":"Test","lyrics":"[Am]Une ligne [C]simple"}'
GUITARE=dddddddd-0000-4000-8000-000000000001
check "guitare : bibliothèque du ukulélé sans effet" "=x02210 x32010 =" "=$(diagrammes "$(page $JAR2 /songs/$GUITARE)")="

# ---------- Édition et historique ----------
check "ukulélé : page d'avant la mise à jour garde l'instrument" "~302" "$(editer_uke $JAR2 "" tempo=95)"
check "ukulélé : instrument gardé" "=ukulele 95=" "=$(uke_champ instrument) $(uke_champ tempo)="
BASE_U=$(champs "$(page $JAR2 /songs/$UKE/edit)")
check "instrument : changé par l'administrateur" "~302" "$(editer_uke $JAR "$BASE_U" tempo=95 instrument=guitar)"
check "instrument : changé dans l'historique" "song.edit" "$(sql "SELECT action FROM partitions_journal WHERE entity_id='$UKE' ORDER BY id DESC LIMIT 1")"
FICHE_UKE=$(page $JAR2 /songs/$UKE)
check "instrument : les doigtés de ukulélé ne vont pas à la guitare" "x32010" "$(diagrammes "$FICHE_UKE")"
check_absent "instrument : pas de 5433 à la guitare" "5433" "$(diagrammes "$FICHE_UKE")"
sql_exec "UPDATE partitions_songs SET instrument='ukulele' WHERE uuid='$UKE'"
VERSION=$(sql "SELECT MAX(id) FROM partitions_song_versions WHERE song_uuid='$UKE'")
check "historique : instrument de la version" "=ukulele=" "=$(sql "SELECT instrument FROM partitions_song_versions WHERE id=$VERSION")="
sql_exec "UPDATE partitions_songs SET instrument='guitar' WHERE uuid='$UKE'"
poster $JAR2 /songs/$UKE/versions/$VERSION/restore > /dev/null
check "historique : instrument restauré" "=ukulele=" "=$(uke_champ instrument)="
check "historique : doigtés restaurés pour le bon instrument" "=ukulele=" "=$(sql "SELECT instrument FROM partitions_song_chord_fingerings WHERE song_uuid='$UKE' AND chord_name='C'")="

# ---------- Passer d'un instrument à l'autre ----------
jouer() { page "$1" "/songs/$UKE/play${2:-}"; }
choisir() { poster "$1" /songs/$UKE/instrument -d "instrument=$2&item=${3:-0}" "${@:4}"; }
P=$(jouer $JAR2)
check "jouer : instrument de la partition par défaut" "C Am F G7 " "$(accords "$P")"
check "jouer : instrument sous le titre" ' · Ukulélé' "$P"
check "jouer : passer à la guitare" "302" "$(choisir $JAR2 guitar)"
P=$(jouer $JAR2)
check "jouer : guitare sans capo, même hauteur entendue" "=D Bm G A7 =" "=$(accords "$P")="
check "jouer : diagrammes de guitare" "xx0232" "$(diagrammes "$P")"
check_absent "jouer : plus de capo du groupe à la guitare" 'capo 2<' "$P"
check "jouer : choix propre à chaque membre" "C Am F G7 " "$(accords "$(jouer $JAR3)")"
poster $JAR2 /songs/$UKE/capo -d "capo=2&item=0&instrument=guitar" > /dev/null
check "jouer : capo à la guitare" "=C Am F G7 =" "=$(accords "$(jouer $JAR2)")="
choisir $JAR2 ukulele > /dev/null
check "jouer : retour à l'instrument de la partition, rien de gardé" "=0=" "=$(sql "SELECT COUNT(*) FROM partitions_member_instruments WHERE song_uuid='$UKE'")="
poster $JAR2 /songs/$UKE/capo -d "capo=0&item=0" > /dev/null
check "jouer : capo du ukulélé" "=D Bm G A7 =" "=$(accords "$(jouer $JAR2)")="
choisir $JAR2 guitar > /dev/null
check "jouer : un capo par instrument" "Guitare · capo 2 · sonne en" "$(jouer $JAR2)"
check "instrument inconnu refusé" "422" "$(choisir $JAR2 banjo)"
check "instrument illisible refusé" "422" "$(poster $JAR2 /songs/$UKE/instrument -d "instrument[]=guitar")"
check "instrument : jeton CSRF exigé" "419" "$(code -b $JAR2 -d "instrument=guitar" $BASE/songs/$UKE/instrument)"
check "instrument : connexion exigée" "302" "$(code -d "instrument=guitar" $BASE/songs/$UKE/instrument)"
# Fiche et PDF
FICHE_UKE=$(page $JAR2 /songs/$UKE)
check "fiche : affichée pour la guitare" "Partition écrite pour ukulélé, affichée pour guitare" "$FICHE_UKE"
check "fiche : accords qui s'entendent" "Tonalité D" "$FICHE_UKE"
check "fiche : PDF du même instrument" "/pdf?instrument=guitar" "$FICHE_UKE"
page $JAR2 "/songs/$UKE/pdf" > /tmp/uke.pdf; page $JAR2 "/songs/$UKE/pdf?instrument=guitar" > /tmp/guitare.pdf
check "PDF : doigtés du ukulélé" "0212" "$(strings /tmp/uke.pdf)"
check "PDF : doigtés de guitare" "xx0232" "$(strings /tmp/guitare.pdf)"
# Dans un set : hauteur du set, capo du set réservé à l'instrument de la partition
USET=$(nouveau_set $JAR2 "Set ukulélé" shared ""); ULIGNE=$(ajouter_au_set $JAR2 $USET $UKE)
poster $JAR2 /sets/$USET/items/$ULIGNE -d "transpose=1&capo=3" > /dev/null
DANS="?set=$USET&item=$ULIGNE"
check "set : ukulélé, accords et capo du set" "C# A#m F# G#7 " "$(accords "$(jouer $JAR3 "$DANS")" | sed 's/Db/C#/;s/Bbm/A#m/;s/Gb/F#/;s/Ab7/G#7/')"
choisir $JAR3 guitar $ULIGNE > /dev/null
check "set : guitare sans capo, même hauteur entendue" "=E C#m A B7 =" "=$(accords "$(jouer $JAR3 "$DANS")")="
check "set : badge de l'instrument" 'badge-instrument">Ukulélé' "$(page $JAR2 /sets/$USET)"
check "set : revenir au morceau du set" "/play?set=$USET&item=$ULIGNE" "$(curl -s -o /dev/null -w '%{redirect_url}' -b $JAR3 -d "csrf=$(csrf $JAR3 /sets/new)&instrument=guitar&item=$ULIGNE" $BASE/songs/$UKE/instrument)"

# ---------- API Muse ----------
muse() { curl -s -H 'X-Sync-Token: jeton-de-test-local' "$@"; }
check "API : instrument du ukulélé" '"instrument":"ukulele"' "$(muse $BASE/api/sync/songs/$UKE)"
check_absent "API : fiche de guitare inchangée" '"instrument"' "$(muse $BASE/api/sync/songs/$GUITARE)"
REV=$(muse $BASE/api/sync/songs/$UKE | grep -o '"revision":"[a-f0-9]*"' | head -1 | cut -d'"' -f4)
check "API : remplacement sans instrument" '"action":"replaced"' "$(muse -H 'Content-Type: application/json' \
  -d "{\"mode\":\"replace\",\"target_uuid\":\"$UKE\",\"expected_revision\":\"$REV\",\"title\":\"Bateau de Papier\",\"author\":\"Test\",\"song_key\":\"C\",\"capo\":2,\"lyrics\":\"[C]Petit bateau neuf\"}" $BASE/api/sync/republish)"
check "API : instrument gardé" "=ukulele=" "=$(uke_champ instrument)="

# ---------- Dépôts ----------
printf 'Accordage : G C E A\n\nC (0003)      G7 (0212)\nUn chat dort au soleil\n' > /tmp/uke.txt
UDOCX=/tmp/ukulele.docx
php -r '
  $p = ""; foreach (file("/tmp/uke.txt", FILE_IGNORE_NEW_LINES) as $l) $p .= "<w:p><w:r><w:rPr><w:rFonts w:ascii=\"Courier New\" w:hAnsi=\"Courier New\"/></w:rPr><w:t xml:space=\"preserve\">" . htmlspecialchars($l) . "</w:t></w:r></w:p>";
  $w = "http://schemas.openxmlformats.org/wordprocessingml/2006/main";
  $fichiers = ["[Content_Types].xml" => "<?xml version=\"1.0\"?><Types xmlns=\"http://schemas.openxmlformats.org/package/2006/content-types\"><Default Extension=\"xml\" ContentType=\"application/xml\"/></Types>",
    "word/document.xml" => "<?xml version=\"1.0\"?><w:document xmlns:w=\"$w\"><w:body>$p</w:body></w:document>"];
  $corps = $table = "";
  foreach ($fichiers as $nom => $c) {
    $h = pack("vvvvvVVVvv", 20, 0, 0, 0, 33, crc32($c), strlen($c), strlen($c), strlen($nom), 0);
    $table .= "PK\x01\x02" . pack("v", 20) . $h . pack("vvvVV", 0, 0, 0, 0, strlen($corps)) . $nom;
    $corps .= "PK\x03\x04" . $h . $nom . $c;
  }
  file_put_contents($argv[1], $corps . $table . "PK\x05\x06" . pack("vvvvVVv", 0, 0, 2, 2, strlen($table), strlen($corps), 0));' $UDOCX
UDEP=$(deposer $UDOCX $DOCX_TYPE "Chat au soleil")
check "dépôt : ukulélé reconnu" "=ukulele=" "=$(sql "SELECT instrument FROM partitions_deposit_drafts WHERE deposit_id=$UDEP")="
P=$(curl -s -b $JAR -c $JAR $BASE/deposits/$UDEP/relecture)
check "dépôt : instrument proposé à la relecture" '<option value="ukulele" selected>' "$P"
check "dépôt : à vérifier par l'administrateur" "vérifiez l’instrument" "$P"
relire $UDEP create "$P" title="Chat au soleil" author="Test" "lyrics=[C]Un chat dort" instrument=ukulele > /dev/null
check "dépôt : publié pour ukulélé" "=ukulele=" "=$(sql "SELECT instrument FROM partitions_songs WHERE title='Chat au soleil'")="
CHAT=$(sql "SELECT uuid FROM partitions_songs WHERE title='Chat au soleil'")
curl -s -b $JAR2 -o /dev/null -F "csrf=$(csrf $JAR2 /songs/$CHAT)" -F "file=@tests/fixtures/partition-traitement-texte.docx;type=$DOCX_TYPE" $BASE/songs/$CHAT/update-deposit
UMAJ=$(sql "SELECT MAX(id) FROM partitions_deposits")
check "dépôt : mise à jour sans indice, instrument de la fiche" "=ukulele=" "=$(sql "SELECT instrument FROM partitions_deposit_drafts WHERE deposit_id=$UMAJ")="
P=$(curl -s -b $JAR -c $JAR $BASE/deposits/$UMAJ/relecture)
relire $UMAJ replace "$P" title="Chat au soleil" author="Test" "lyrics=[C]Un chat ronfle" instrument=guitar > /dev/null
check "dépôt : instrument corrigé au remplacement" "=guitar=" "=$(sql "SELECT instrument FROM partitions_songs WHERE uuid='$CHAT'")="

# ---------- Suppression définitive ----------
poster $JAR2 /sets/$USET/items/$ULIGNE/remove > /dev/null
poster $JAR2 /songs/$UKE/trash > /dev/null; poster $JAR /songs/$UKE/purge > /dev/null
check "ukulélé : choix et doigtés effacés avec la partition" "=0=" "=$(sql "SELECT (SELECT COUNT(*) FROM partitions_songs WHERE uuid='$UKE')+(SELECT COUNT(*) FROM partitions_member_instruments WHERE song_uuid='$UKE')+(SELECT COUNT(*) FROM partitions_member_capos WHERE song_uuid='$UKE')+(SELECT COUNT(*) FROM partitions_song_chord_fingerings WHERE song_uuid='$UKE')")="
