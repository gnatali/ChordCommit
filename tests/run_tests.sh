#!/usr/bin/env bash
# Tests d'intégration locaux : serveur PHP intégré + curl, sur SQLite par
# défaut. Aucun service externe, aucun e-mail réel (mail_driver=log).
#
# Pour jouer la même suite sur MySQL/MariaDB, fournir une base VIDE :
#   CHORDCOMMIT_TEST_DSN='mysql:host=127.0.0.1;dbname=test;charset=utf8mb4' \
#   CHORDCOMMIT_TEST_USER=... CHORDCOMMIT_TEST_PASSWORD=... bash tests/run_tests.sh
# Une base contenant déjà des tables est refusée : rien n'y est effacé.
set -u
set +o pipefail # grep -q ferme le tuyau dès le motif trouvé : echo en SIGPIPE ferait échouer le pipeline sous pipefail (CI)
cd "$(dirname "$0")/.."
# Toute la suite tourne dans une copie temporaire : le config.php, la base
# et les fichiers de storage/ du dossier de travail ne sont jamais touchés.
if [ -z "${CHORDCOMMIT_TEST_COPY:-}" ]; then
  COPY=$(mktemp -d) || exit 1
  trap 'rm -rf "$COPY"' EXIT
  tar -cf - --exclude=./config.php --exclude=./storage --exclude=./.git . | tar -xf - -C "$COPY" || exit 1
  mkdir "$COPY/storage" && cp storage/.htaccess "$COPY/storage/" || exit 1
  CHORDCOMMIT_TEST_COPY=1 bash "$COPY/tests/run_tests.sh"
  exit $?
fi
PORT=8791
BASE="http://127.0.0.1:$PORT"
PASS=0; FAIL=0
check() { # check "nom" "motif attendu" "contenu"
  if [[ "$3" == *"$2"* ]]; then PASS=$((PASS+1)); echo "OK   $1";
  else FAIL=$((FAIL+1)); echo "ÉCHEC $1 (motif absent : $2)"; fi
}
check_absent() { # check_absent "nom" "motif interdit" "contenu"
  if [[ "$3" == *"$2"* ]]; then FAIL=$((FAIL+1)); echo "ÉCHEC $1 (motif présent : $2)";
  else PASS=$((PASS+1)); echo "OK   $1"; fi
}
check_before() { # check_before "nom" "premier motif" "second motif" "contenu"
  local a b
  a=$(echo "$4" | grep -boF "$2" | head -1 | cut -d: -f1)
  b=$(echo "$4" | grep -boF "$3" | head -1 | cut -d: -f1)
  if [ -n "$a" ] && [ -n "$b" ] && [ "$a" -lt "$b" ]; then PASS=$((PASS+1)); echo "OK   $1";
  else FAIL=$((FAIL+1)); echo "ÉCHEC $1 ($2 pas avant $3)"; fi
}

export CHORDCOMMIT_TEST_DSN="${CHORDCOMMIT_TEST_DSN:-}"
case "$CHORDCOMMIT_TEST_DSN" in
  ''|mysql:*) ;;
  *) echo "CHORDCOMMIT_TEST_DSN doit commencer par mysql: (ou rester vide pour SQLite)"; exit 1 ;;
esac
rm -f storage/test.sqlite storage/mail.log
cat > config.php <<'EOF'
<?php
return [
    'db_dsn' => getenv('CHORDCOMMIT_TEST_DSN') ?: 'sqlite:' . __DIR__ . '/storage/test.sqlite',
    'db_user' => getenv('CHORDCOMMIT_TEST_USER') ?: null,
    'db_password' => getenv('CHORDCOMMIT_TEST_PASSWORD') ?: null,
    'sync_token' => 'jeton-de-test-local',
    'base_url' => 'http://127.0.0.1:8791',
    'mail_from' => 'partitions@example.fr',
    'admin_email' => 'admin@example.fr',
    'mail_driver' => 'log',
    'storage_dir' => __DIR__ . '/storage',
    'max_upload_bytes' => 20 * 1024 * 1024,
    'cookie_secure' => false,
];
EOF

# Une base MySQL fournie doit être joignable et vide (jamais une vraie base).
if [ -n "$CHORDCOMMIT_TEST_DSN" ]; then
  php -r '
    try { $p = require "tests/base_test.php"; $n = count($p->query("SHOW TABLES")->fetchAll()); }
    catch (Throwable $e) { fwrite(STDERR, "Base de test injoignable : " . $e->getMessage() . "\n"); exit(1); }
    if ($n > 0) { fwrite(STDERR, "Base de test refusée : elle contient déjà $n table(s).\n"); exit(1); }
    echo "Base de test : MySQL/MariaDB ", $p->query("SELECT VERSION()")->fetchColumn(), "\n";
  ' || exit 1
else
  echo "Base de test : SQLite"
fi

# Avant les migrations : sur MySQL, ce test emprunte la base vide puis la vide.
VARIANT_OUT=$(php tests/test_variant_migration.php 2>&1)
check "migration 014 : fusion héritée 5B" "Migration variante : tout est vert" "$VARIANT_OUT"
grep -v '^OK' <<<"$VARIANT_OUT" | grep -v 'tout est vert'

php bin/migrate.php > /tmp/migrate.out 2>&1
check "migrations appliquées" "001_init : appliquée" "$(cat /tmp/migrate.out)"
check "migrations menées à terme" "Migrations terminées." "$(cat /tmp/migrate.out)"
php bin/migrate.php > /tmp/migrate2.out 2>&1
check "migrations idempotentes" "déjà appliquée" "$(cat /tmp/migrate2.out)"
check "config e-mail : smtp_from dissocié de smtp_user" "Config e-mail : tout est vert" "$(php tests/test_mail_config.php)"
check "structure : index.php, src/ et routes" "Structure : tout est vert" "$(php tests/test_structure.php 2>&1)"
LANGUES=$(php tests/test_i18n.php 2>&1)
echo "$LANGUES"
check "langues : textes traduits, choix du navigateur" "Langues : tout est vert" "$LANGUES"
check "recherche morceau set : filtre accents/auteur" "Recherche morceau set : tout est vert" "$(node tests/test_set_song_picker.js 2>&1)"

ANALYSE=$(php tests/test_sheet_analysis.php 2>&1)
check "analyse des PDF, DOCX et textes" "Analyse des partitions : tout est vert" "$ANALYSE"
grep -v '^OK' <<<"$ANALYSE" | grep -v 'tout est vert'

php bin/create-admin.php "Admin" admin@example.fr 'motdepasse-admin' > /tmp/admin.out 2>&1
check "création admin" "Administrateur créé" "$(cat /tmp/admin.out)"

php -S 127.0.0.1:$PORT -t public public/index.php > /tmp/server.log 2>&1 &
SERVER=$!
trap 'kill $SERVER 2>/dev/null' EXIT
sleep 1

JAR=/tmp/cookies-admin.txt; rm -f $JAR
csrf() { curl -s -b $1 -c $1 "$BASE$2" | grep -o 'name="csrf" value="[a-f0-9]*"' | head -1 | sed 's/.*value="//;s/"//'; }

# Semis de test après dissociation finale : création par la republication
# unitaire du nouvel espace ; mutations d'état directement en base de test
# (l'ancienne publication globale est désactivée, 410).
api_create_song() { # JSON d'UNE fiche -> POST /api/sync/republish mode=create
  local body
  body=$(printf '%s' "$1" | php -r '$s=json_decode(stream_get_contents(STDIN),true); $s["mode"]="create"; $s["visibility"]=$s["visibility"]??"public"; echo json_encode($s,JSON_UNESCAPED_UNICODE);')
  curl -s -H 'X-Sync-Token: jeton-de-test-local' -H 'Content-Type: application/json' -d "$body" $BASE/api/sync/republish
}
seed_fixture_song() { # JSON d'UNE fiche -> upsert direct SQLite de test
  FIXTURE_JSON="$1" php -r '
    $s=json_decode(getenv("FIXTURE_JSON"),true);
    $p=require "tests/base_test.php";
    $st=$p->prepare("SELECT * FROM partitions_songs WHERE uuid=?");
    $st->execute([$s["uuid"]]); $old=$st->fetch(PDO::FETCH_ASSOC) ?: [];
    $v=function($k) use ($s,$old){ return array_key_exists($k,$s)?$s[$k]:($old[$k]??null); };
    $owner=!empty($old["owner_member_id"])?$old["owner_member_id"]:($s["owner_member_id"]??null);
    $vis=$s["visibility"]??($old["visibility"]??"public");
    $now=date("Y-m-d H:i:s");
    $vals=[$v("title")??"",$v("author"),$v("song_key"),$v("capo"),$v("tempo"),$v("difficulty"),$v("rhythm"),$v("chords"),$v("lyrics"),$v("tablature"),$v("video_url"),hash("sha256",json_encode($s)),$now,$owner,$vis];
    if($old){ $p->prepare("UPDATE partitions_songs SET title=?,author=?,song_key=?,capo=?,tempo=?,difficulty=?,rhythm=?,chords=?,lyrics=?,tablature=?,video_url=?,content_hash=?,published_at=?,owner_member_id=?,visibility=?,deleted_at=NULL WHERE uuid=?")->execute([...$vals,$s["uuid"]]); }
    else { $p->prepare("INSERT INTO partitions_songs (uuid,title,author,song_key,capo,tempo,difficulty,rhythm,chords,lyrics,tablature,video_url,content_hash,published_at,owner_member_id,visibility) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)")->execute([$s["uuid"],...$vals]); }
    foreach($s["files"]??[] as $f){ $c=base64_decode($f["content_base64"]); $h=hash("sha256",$c); $ext=strtolower(pathinfo($f["filename"],PATHINFO_EXTENSION)); if(!is_dir("storage/files")) mkdir("storage/files",0775,true); file_put_contents("storage/files/$h.$ext",$c); $q=$p->prepare("SELECT id FROM partitions_song_files WHERE song_uuid=? AND content_hash=?"); $q->execute([$s["uuid"],$h]); if(!$q->fetch()) $p->prepare("INSERT INTO partitions_song_files (song_uuid,filename,file_type,size_bytes,storage_path,content_hash,created_at) VALUES (?,?,?,?,?,?,?)")->execute([$s["uuid"],basename($f["filename"]),$ext,strlen($c),"files/$h.$ext",$h,$now]); }
  '
}
delete_fixture_song() {
  FIXTURE_UUID="$1" php -r '$p=require "tests/base_test.php"; $p->prepare("UPDATE partitions_songs SET deleted_at=? WHERE uuid=?")->execute([date("Y-m-d H:i:s"),getenv("FIXTURE_UUID")]);'
}

# Connexion admin
TOKEN=$(csrf $JAR /login)
curl -s -b $JAR -c $JAR -o /dev/null -d "csrf=$TOKEN&email=admin@example.fr&password=motdepasse-admin" $BASE/login
check "connexion admin" "Partitions" "$(curl -s -b $JAR $BASE/songs)"

# Membre sans compte (Gérard) + membre à inviter (Laurent)
TOKEN=$(csrf $JAR /admin)
curl -s -b $JAR -o /dev/null -d "csrf=$TOKEN&display_name=Gérard&instruments=Guitare" $BASE/admin/members
TOKEN=$(csrf $JAR /admin)
curl -s -b $JAR -o /dev/null -d "csrf=$TOKEN&display_name=Laurent&instruments=Basse" $BASE/admin/members
ADMIN_PAGE=$(curl -s -b $JAR $BASE/admin)
check "membre sans compte visible" "sans compte" "$ADMIN_PAGE"
check "Gérard dans l'annuaire" "Gérard" "$ADMIN_PAGE"

# Invitation de Laurent (membre id 3) : lien récupéré dans le journal mail local
TOKEN=$(csrf $JAR /admin)
curl -s -b $JAR -o /dev/null -d "csrf=$TOKEN&email=laurent@example.fr" $BASE/admin/members/3/invite
INVITE_TOKEN=$(grep -o 'invite?token=[a-f0-9]*' storage/mail.log | tail -1 | cut -d= -f2)
check "e-mail d'invitation émis" "Invitation" "$(cat storage/mail.log)"
JAR2=/tmp/cookies-laurent.txt; rm -f $JAR2
TOKEN=$(csrf $JAR2 "/invite?token=$INVITE_TOKEN")
curl -s -b $JAR2 -c $JAR2 -o /dev/null -d "csrf=$TOKEN&token=$INVITE_TOKEN&password=motdepasse-laurent" $BASE/invite
TOKEN=$(csrf $JAR2 /login)
curl -s -b $JAR2 -c $JAR2 -o /dev/null -d "csrf=$TOKEN&email=laurent@example.fr&password=motdepasse-laurent" $BASE/login
check "compte invité fonctionnel" "Partitions" "$(curl -s -b $JAR2 $BASE/songs)"
check "membre non-admin refusé sur /admin" "Réservé" "$(curl -s -b $JAR2 $BASE/admin)"

# API synchro : jeton refusé, ancienne publication globale désactivée (410,
# aucune écriture), création unitaire par republication, rejeu idempotent
check "API sans jeton refusée" "jeton invalide" "$(curl -s $BASE/api/sync/deposits)"
check "ancienne publication globale : 410" "410" \
"$(curl -s -o /tmp/old-publish.out -w '%{http_code}' -H 'X-Sync-Token: jeton-de-test-local' -H 'Content-Type: application/json' -d '{"songs":[{"uuid":"11111111-1111-4111-8111-111111111111","title":"Ne doit pas exister","lyrics":"[G]x"}]}' $BASE/api/sync/songs)"
check "ancienne publication globale : message" "publication globale désactivée" "$(cat /tmp/old-publish.out)"
check_absent "ancienne publication globale : aucune écriture" "Ne doit pas exister" "$(curl -s -b $JAR $BASE/songs)"
check "ancien miroir global : 410" "410" \
"$(curl -s -o /tmp/old-mirror.out -w '%{http_code}' -H 'X-Sync-Token: jeton-de-test-local' $BASE/api/sync/mirror)"
check "ancien miroir global : message" "miroir global désactivé" "$(cat /tmp/old-mirror.out)"
SONG='{"uuid":"11111111-1111-4111-8111-111111111111","title":"Tulsa Time","author":"Eric Clapton","song_key":"G","capo":0,"tempo":120,"difficulty":2,"rhythm":"Feu de camp","lyrics":"## Intro\n[Em7] [D/F#] [G] | [C] [G] [D] | [Em7] [D/F#] [G]\nCouplet 1\n[G]Livin on Tulsa [D]time [Zz9]again"}'
check "republication unitaire création" '"action":"created"' "$(api_create_song "$SONG")"
check "republication unitaire rejeu idempotent" '"action":"unchanged"' "$(api_create_song "$SONG")"
check "fiche visible dans la bibliothèque" "Tulsa Time" "$(curl -s -b $JAR $BASE/songs)"

# Annotations : catalogue global, variantes cochées par membre, fiche
UUID=11111111-1111-4111-8111-111111111111
TOKEN=$(csrf $JAR /songs/$UUID)
curl -s -b $JAR -o /dev/null -d "csrf=$TOKEN&duration=3:30&comments=Version groupe&added_year=2026&years=2025,2026" $BASE/songs/$UUID/annotations
ADMIN_PAGE=$(curl -s -b $JAR $BASE/admin)
check "catalogue variantes : section admin" "Variantes de jeu" "$ADMIN_PAGE"
check "catalogue variantes : 8 percussions reprises" "Cajon + pied" "$ADMIN_PAGE"
check "catalogue variantes : Shake + pied" "Shake + pied" "$ADMIN_PAGE"
check "variantes bulles : flux" 'class="variant-bubbles"' "$ADMIN_PAGE"
check "variantes bulles : nom usages croix" 'data-variant-label="Cajon" data-variant-usages="0"' "$ADMIN_PAGE"
check_before "variantes bulles : Cajon avant Cajon + pied" 'data-variant-label="Cajon"' 'data-variant-label="Cajon + pied"' "$ADMIN_PAGE"
check_before "variantes bulles : Maracas avant Œuf (accents ignorés)" 'data-variant-label="Maracas"' 'data-variant-label="Œuf"' "$ADMIN_PAGE"
check_before "variantes bulles : Œuf avant Poivron" 'data-variant-label="Œuf"' 'data-variant-label="Poivron"' "$ADMIN_PAGE"
check_before "variantes bulles : Shake avant Tambourin" 'data-variant-label="Shake"' 'data-variant-label="Tambourin"' "$ADMIN_PAGE"
check_absent "variantes bulles : plus de numéro d'ordre" 'name="sort_order"' "$ADMIN_PAGE"
check_absent "variantes bulles : plus de Supprimer libellé" 'Supprimer « Cajon »</button>' "$ADMIN_PAGE"
check "variantes bulles : popup édition" 'id="variant-edit-dialog"' "$ADMIN_PAGE"
check "variantes bulles : aperçu popup" 'id="variant-edit-preview"' "$ADMIN_PAGE"
check "variantes bulles : confirmation suppression" 'onsubmit="return confirm(this.dataset.confirm)"' "$ADMIN_PAGE"
TOKEN=$(csrf $JAR /admin)
curl -s -b $JAR -o /dev/null --data-urlencode "csrf=$TOKEN" -d "label=Slide&color=%23a0e8b0" $BASE/admin/variants
TOKEN=$(csrf $JAR /admin)
curl -s -b $JAR -o /dev/null --data-urlencode "csrf=$TOKEN" -d "label=12 Cordes&color=%233a5f2a" $BASE/admin/variants
TOKEN=$(csrf $JAR /admin)
curl -s -b $JAR -o /dev/null --data-urlencode "csrf=$TOKEN" -d "label=Cajon&color=%23000000" $BASE/admin/variants
check "catalogue variantes : doublon refusé" "existe déjà" "$(curl -s -b $JAR $BASE/admin)"
ADMIN_PAGE=$(curl -s -b $JAR $BASE/admin)
check "variante claire : texte noir" 'class="variant-bubble fond-clair" data-variant-label="Slide"' "$ADMIN_PAGE"
check "variante foncée : texte blanc" 'class="variant-bubble" data-variant-label="12 Cordes"' "$ADMIN_PAGE"
SLIDE_ID=$(php -r '$p=require "tests/base_test.php"; echo $p->query("SELECT id FROM partitions_config_options WHERE label='\''Slide'\''")->fetchColumn();')
DOUZE_ID=$(php -r '$p=require "tests/base_test.php"; echo $p->query("SELECT id FROM partitions_config_options WHERE label='\''12 Cordes'\''")->fetchColumn();')
CAJON_ID=$(php -r '$p=require "tests/base_test.php"; echo $p->query("SELECT id FROM partitions_config_options WHERE label='\''Cajon'\''")->fetchColumn();')
# Gérard (sans compte) : Slide, 12 Cordes et Cajon cochées via sa fiche admin
TOKEN=$(csrf $JAR /admin/members/2/edit)
curl -s -b $JAR -o /dev/null -d "csrf=$TOKEN&variants[]=$SLIDE_ID&variants[]=$DOUZE_ID&variants[]=$CAJON_ID" $BASE/admin/members/2/variants
check "variantes membre sans compte : cochées" "Variantes de Gérard enregistrées" "$(curl -s -b $JAR $BASE/admin/members/2/edit)"
TOKEN=$(csrf $JAR /songs/$UUID)
curl -s -b $JAR -o /dev/null -d "csrf=$TOKEN&member_id=2&config_option_id=$SLIDE_ID" $BASE/songs/$UUID/config
# Laurent n'a pas Slide cochée : refus serveur, aucune écriture
TOKEN=$(csrf $JAR /songs/$UUID)
curl -s -b $JAR -o /dev/null -d "csrf=$TOKEN&member_id=3&config_option_id=$SLIDE_ID" $BASE/songs/$UUID/config
FICHE=$(curl -s -b $JAR $BASE/songs/$UUID)
check "variante non cochée refusée" "Variante non cochée pour Laurent" "$FICHE"
check_absent "variante non cochée : pas d'annotation Laurent" "Laurent : Slide" "$FICHE"
check "configuration habituelle affichée" "Gérard : Slide" "$FICHE"
check "variante claire : texte noir sur la fiche" 'class="badge badge-member fond-clair"' "$FICHE"
check_absent "fiche : plus de ligne Percussions" "Percussions :" "$FICHE"
check_absent "fiche : plus de formulaire percussion" "Ajouter cette percussion" "$FICHE"
check "fiche : options filtrées par membre" 'data-member-id="2"' "$FICHE"
check "durée de référence affichée" "Durée 3:30" "$FICHE"
check "filtre par année" "Tulsa Time" "$(curl -s -b $JAR "$BASE/songs?year=2026")"
check "ligne d'accords Intro complète" '<span class="chord-only">Em7</span><span class="chord-only">D/F#</span><span class="chord-only">G</span><span class="bar">|</span><span class="chord-only">C</span>' "$FICHE"
# Diagnostic CI (PHP 8.5) : montrer le rendu réel de la ligne d'accords
check "cadre Accords présent" 'details class="chords-box"' "$FICHE"
check "diagramme Em7" 'doigté 022030' "$FICHE"
check "diagramme D/F#" 'doigté 2x0232' "$FICHE"
check "accord inconnu sans diagramme inventé" 'doigté à compléter' "$FICHE"
check "transposition +2 (G->A)" "Tonalité A" "$(curl -s -b $JAR "$BASE/songs/$UUID?transpose=2")"
# Lisibilité du formulaire d'annotations : sections, aides, état actuel, boutons
check "annotations : section morceau" "Le morceau dans le groupe" "$FICHE"
check "annotations : section qui joue quoi" "Qui joue quoi sur ce morceau" "$FICHE"
check "annotations : état actuel" "Actuellement enregistré" "$FICHE"
check "annotations : aide année d'ajout" "Année où le groupe a commencé" "$FICHE"
check "annotations : aide années de répertoire" "séparées par des virgules" "$FICHE"
check "annotations : aide variante" "façon habituelle de jouer" "$FICHE"
check_absent "annotations : plus de couleur par fiche" "Couleur de la pastille" "$FICHE"
check_absent "annotations : plus d'aperçu couleur fiche" 'id="color-preview"' "$FICHE"
check "annotations : bouton morceau explicite" "Enregistrer les annotations du morceau" "$FICHE"
check "annotations : bouton variante explicite" "Définir la variante" "$FICHE"
check_absent "annotations : bouton percussion supprimé" "Ajouter cette percussion" "$FICHE"
# Blocs dépliables fermés par défaut + aides en hints (?) (v48)
check "bloc morceau : dépliable fermé" 'aria-controls="champs-morceau-groupe"' "$FICHE"
check "bloc morceau : champs masqués fermé" 'id="champs-morceau-groupe" hidden' "$FICHE"
check "bloc qui joue quoi : dépliable fermé" 'aria-controls="champs-qui-joue-quoi"' "$FICHE"
check "bloc qui joue quoi : champs masqués fermé" 'id="champs-qui-joue-quoi" hidden' "$FICHE"
check "blocs : bouton Déplier chevron" 'class="block-toggle" aria-expanded="false"' "$FICHE"
check_before "bloc morceau : état visible avant champs masqués" "Actuellement enregistré" 'id="champs-morceau-groupe" hidden' "$FICHE"
check "hint : aide section morceau" 'aria-label="Aide : Le morceau dans le groupe"' "$FICHE"
check "hint : texte exact section morceau" "La durée sert au total des sets" "$FICHE"
check "hint : aide durée" 'aria-label="Aide : Durée de référence"' "$FICHE"
check "hint : bulle tooltip" 'class="hint-pop" role="tooltip"' "$FICHE"
check_absent "aides : plus de field-help en flux" 'class="field-help"' "$FICHE"
check_absent "aides : plus d'annot-intro en flux" 'class="annot-intro"' "$FICHE"
check "hints : script global un toucher" 'closest(".hint-btn")' "$FICHE"
check "hints : bulle dans viewport" "window.innerWidth-margin-width" "$FICHE"
check "blocs : script dépliage" 'closest(".block-toggle")' "$FICHE"
# Formulaires v51/v52 : grilles esprit POC, champs courts en ligne, alignés en bas
check "formulaires : grille annotations" 'class="form-grid"' "$FICHE"
check_before "formulaires : années avant commentaires (POC)" "Année d’ajout" "Commentaires du groupe" "$FICHE"
check "formulaires : assets v83" 'style.css?v=83' "$FICHE"
CSS=$(curl -s $BASE/assets/style.css)
check "formulaires v52 : champs alignés en bas" 'align-content: space-between' "$CSS"
check "formulaires v52 : grille étirée" 'align-items: stretch' "$CSS"
EDITPAGE=$(curl -s -b $JAR $BASE/songs/$UUID/edit)
check "édition : aide mot à mot en hint" 'aria-label="Aide : Accords, mot à mot"' "$EDITPAGE"
check "édition : aide palette en hint" 'aria-label="Aide : Sélecteur d’accords"' "$EDITPAGE"
check_absent "édition : plus d'aide palette en flux" 'edit-palette-help' "$EDITPAGE"
check "édition : aide accord visuel en hint" 'aria-label="Aide : Éditer l’accord"' "$EDITPAGE"
check "formulaires : édition titre/auteur moitié" 'class="edit-half">Titre' "$EDITPAGE"
check "formulaires : édition vidéo large" 'class="field-wide">Vidéo' "$EDITPAGE"
check "formulaires v52 : libellé Durée court" '<label>Durée <input name="duration" placeholder="m:ss, ex. 3:30"' "$EDITPAGE"
check_absent "formulaires v52 : plus de libellé Durée long" 'Durée (minutes:secondes)' "$EDITPAGE"
check_absent "édition : plus de chord-ctx en flux" 'chord-ctx' "$EDITPAGE"
PROFILEPAGE=$(curl -s -b $JAR $BASE/profile)
check "profil : aide clés en hint" 'aria-label="Aide : Mes clés d’accès"' "$PROFILEPAGE"
check "profil : aide instruments en hint" 'aria-label="Aide : Instruments du membre"' "$PROFILEPAGE"
DEPOSITPAGE=$(curl -s -b $JAR $BASE/deposits/new)
check "dépôt : aide visibilité en hint" 'aria-label="Aide : Visibilité après publication"' "$DEPOSITPAGE"
check_absent "dépôt : plus de field-help en flux" 'class="field-help"' "$DEPOSITPAGE"
check "dépôt : variante liste globale" '<option value="Cajon">Cajon</option>' "$DEPOSITPAGE"
check "formulaires : grille dépôt" 'class="form-grid"' "$DEPOSITPAGE"
check_before "formulaires : dépôt durée/variante avant commentaires" "Durée (optionnel)" "Commentaires (optionnel)" "$DEPOSITPAGE"
check_before "dépôt : variantes alphabétiques" '<option value="Cajon + pied">' '<option value="Maracas">' "$DEPOSITPAGE"
check_before "dépôt : Œuf avant Poivron" '<option value="Œuf">' '<option value="Poivron">' "$DEPOSITPAGE"
check_absent "dépôt : plus de champ percussion" 'name="percussion_label"' "$DEPOSITPAGE"

# --- Liste : difficulté/rythme retirés, tris, ascenseur par lettre ---
# Fiches supplémentaires : article initial, accent, chiffre, années/durées variées
EXTRA_OUT=""
EXTRA_OUT="$EXTRA_OUT$(api_create_song '{"uuid":"22222222-2222-4222-8222-222222222222","title":"La ballade des gens heureux","author":"Gérard Lenorman","song_key":"F","tempo":120,"difficulty":5,"rhythm":"Swing","lyrics":"[G]Ballade"}')"
EXTRA_OUT="$EXTRA_OUT$(api_create_song '{"uuid":"33333333-3333-4333-8333-333333333333","title":"Été indien","author":"Joe Dassin","song_key":"Am","tempo":90,"difficulty":1,"rhythm":"Lent","lyrics":"[Am]Ete"}')"
EXTRA_OUT="$EXTRA_OUT$(api_create_song '{"uuid":"44444444-4444-4444-8444-444444444444","title":"9 to 5","author":"Dolly Parton","song_key":"F#","tempo":105,"lyrics":"[F#]Nine"}')"
EXTRA_OUT="$EXTRA_OUT$(api_create_song '{"uuid":"55555555-5555-4555-8555-555555555555","title":"Milonga","author":"","song_key":"Dm","tempo":80,"lyrics":"[Dm]Milonga"}')"
check "republication fiches tri : 4 créées" "4" "$(printf '%s' "$EXTRA_OUT" | grep -o '"action":"created"' | wc -l | tr -d ' ')"
for spec in "22222222-2222-4222-8222-222222222222 2:00 2024" "33333333-3333-4333-8333-333333333333 5:00 2026" "44444444-4444-4444-8444-444444444444 3:00 2025"; do
  set -- $spec
  TOKEN=$(csrf $JAR /songs/$1)
  curl -s -b $JAR -o /dev/null -d "csrf=$TOKEN&duration=$2&added_year=$3" $BASE/songs/$1/annotations
done
LIST=$(curl -s -b $JAR $BASE/songs)
check_absent "liste : plus de filtre difficulté" 'name="difficulty"' "$LIST"
check_absent "liste : plus de filtre rythme" 'name="rhythm"' "$LIST"
FICHE=$(curl -s -b $JAR $BASE/songs/$UUID)
check_absent "fiche : rythme non affiché" "Feu de camp" "$FICHE"
check_absent "fiche : difficulté non affichée" "Difficulté" "$FICHE"
check_absent "mode Jouer : rythme non affiché" "Feu de camp" "$(curl -s -b $JAR $BASE/songs/$UUID/play)"
# Tri titre A→Z : # d'abord, article écarté (La ballade à B), accent ignoré (Été à E)
check_before "tri titre : chiffre avant lettres" "9 to 5" "La ballade" "$LIST"
check_before "tri titre : article La écarté (B avant E)" "La ballade" "Été indien" "$LIST"
check_before "tri titre : É rangé à E (avant T)" "Été indien" "Tulsa Time" "$LIST"
check "tri par défaut sélectionné" 'value="title_asc" selected' "$LIST"
# Ascenseur par lettre
check "ascenseur : présent en tri titre" 'class="alpha-index"' "$LIST"
check "ascenseur : ancre # active" 'href="#lettre-autre"' "$LIST"
check "ascenseur : ancre B (La ballade)" 'href="#lettre-B"' "$LIST"
check "ascenseur : ancre E (Été)" 'href="#lettre-E"' "$LIST"
check "ascenseur : lettre A inactive grisée" '<span class="alpha-off" aria-hidden="true"><b>A</b></span>' "$LIST"
check "ascenseur : cible ancrée sur le titre" 'id="lettre-B" class="song-row song-anchor"' "$LIST"
check_absent "liste : plus de badge tonalité" '<span class="badge">F</span>' "$LIST"
check_absent "liste : plus de tiret durée absente" '>—<' "$LIST"
check "liste mobile : titre et méta séparés" 'class="song-title"' "$LIST"
check "liste mobile : méta auteur/durée/année" 'class="song-meta muted"' "$LIST"
check "CSS mobile titre une ligne" '@media (max-width: 640px)' "$(curl -s $BASE/assets/style.css)"
# Autres tris
LIST_DESC=$(curl -s -b $JAR "$BASE/songs?sort=title_desc")
check_before "tri titre Z→A" "Tulsa Time" "Été indien" "$LIST_DESC"
check_before "tri titre Z→A : chiffre en dernier" "La ballade" "9 to 5" "$LIST_DESC"
check "ascenseur : présent en tri titre Z→A" 'class="alpha-index"' "$LIST_DESC"
check_before "ascenseur Z→A : lettres inversées" 'href="#lettre-T"' 'href="#lettre-E"' "$LIST_DESC"
check_before "ascenseur Z→A : # en dernier" 'href="#lettre-B"' 'href="#lettre-autre"' "$LIST_DESC"
check "ascenseur Z→A : ancre T sur Tulsa" 'id="lettre-T" class="song-row song-anchor"' "$LIST_DESC"
LIST_AUTHOR=$(curl -s -b $JAR "$BASE/songs?sort=author_asc")
check_before "tri auteur : Dolly avant Eric" "9 to 5" "Tulsa Time" "$LIST_AUTHOR"
check_before "tri auteur : Gérard avant Joe" "La ballade" "Été indien" "$LIST_AUTHOR"
check "tri auteur conservé dans le select" 'value="author_asc" selected' "$LIST_AUTHOR"
check "ascenseur : présent en tri auteur" 'class="alpha-index"' "$LIST_AUTHOR"
check "ascenseur auteur : ancre D (Dolly)" 'href="#lettre-D"' "$LIST_AUTHOR"
check "ascenseur auteur : ancre G (Gérard)" 'href="#lettre-G"' "$LIST_AUTHOR"
check "ascenseur auteur : sans auteur en #" 'href="#lettre-autre"' "$LIST_AUTHOR"
check_before "tri auteur : sans auteur en premier" "Milonga" "9 to 5" "$LIST_AUTHOR"
LIST_YD=$(curl -s -b $JAR "$BASE/songs?sort=year_desc")
check_before "tri année récent : 2026 avant 2025" "Été indien" "9 to 5" "$LIST_YD"
check_before "tri année récent : 2025 avant 2024" "9 to 5" "La ballade" "$LIST_YD"
LIST_YA=$(curl -s -b $JAR "$BASE/songs?sort=year_asc")
check_before "tri année ancien : 2024 avant 2025" "La ballade" "9 to 5" "$LIST_YA"
check "tri année : en-tête 2026" '<li class="year-group">2026</li>' "$LIST_YD"
check_before "tri année : en-tête avant ses titres" 'year-group">2026' "Été indien" "$LIST_YD"
check_before "tri année : en-têtes en ordre" 'year-group">2026' 'year-group">2025' "$LIST_YD"
check "tri année : groupe sans année" '<li class="year-group">Sans année</li>' "$LIST_YD"
check_before "tri année : sans année en fin" "La ballade" 'year-group">Sans année' "$LIST_YD"
check_before "tri année ancien : sans année en fin aussi" 'year-group">2026' 'year-group">Sans année' "$LIST_YA"
check_absent "ascenseur : absent en tri année" 'class="alpha-index"' "$LIST_YD"
LIST_DA=$(curl -s -b $JAR "$BASE/songs?sort=duration_asc")
check_before "tri durée court d'abord" "La ballade" "9 to 5" "$LIST_DA"
check_before "tri durée : 3:30 avant 5:00" "Tulsa Time" "Été indien" "$LIST_DA"
LIST_DD=$(curl -s -b $JAR "$BASE/songs?sort=duration_desc")
check_before "tri durée long d'abord" "Été indien" "Tulsa Time" "$LIST_DD"
check "tri invalide : repli titre A→Z" 'value="title_asc" selected' "$(curl -s -b $JAR "$BASE/songs?sort=nimporte")"
check_before "recherche + tri combinés" "La ballade" "Tulsa Time" "$(curl -s -b $JAR "$BASE/songs?q=a&sort=title_asc")"

# Set partagé, partie, élément, surcharges et durées calculées
TOKEN=$(csrf $JAR /sets/new)
curl -s -b $JAR -o /dev/null -d "csrf=$TOKEN&name=Concert test&event_date=2026-08-01&place=Calvignac&visibility=shared" $BASE/sets/new
TOKEN=$(csrf $JAR /sets/1)
curl -s -b $JAR -o /dev/null -d "csrf=$TOKEN&song_uuid=$UUID&part_id=1" $BASE/sets/1/items
TOKEN=$(csrf $JAR /sets/1)
curl -s -b $JAR -o /dev/null -d "csrf=$TOKEN&label=Rappel" $BASE/sets/1/parts
# Surcharge durée 4:00 + transposition + note, sur l'élément 1
TOKEN=$(csrf $JAR /sets/1)
curl -s -b $JAR -o /dev/null --data-urlencode "csrf=$TOKEN" \
  -d "transpose=2&capo=3&duration_override=4:00&choir_level=1&recording=multitrack" \
  --data-urlencode "note=Intro slide" $BASE/sets/1/items/1
# Surcharge variante : Gérard en 12 Cordes pour ce concert (cochée)
TOKEN=$(csrf $JAR /sets/1)
curl -s -b $JAR -o /dev/null -d "csrf=$TOKEN&member_id=2&config_option_id=$DOUZE_ID" $BASE/sets/1/items/1/override-config
# Surcharge non cochée (Shake) refusée
SHAKE_ID=$(php -r '$p=require "tests/base_test.php"; echo $p->query("SELECT id FROM partitions_config_options WHERE label='\''Shake'\''")->fetchColumn();')
TOKEN=$(csrf $JAR /sets/1)
curl -s -b $JAR -o /dev/null -d "csrf=$TOKEN&member_id=2&config_option_id=$SHAKE_ID" $BASE/sets/1/items/1/override-config
check "surcharge non cochée refusée" "Variante non cochée pour Gérard" "$(curl -s -b $JAR $BASE/sets/1)"
SETPAGE=$(curl -s -b $JAR $BASE/sets/1/edit)
check "durée surchargée du set" "4:00 (adaptée)" "$SETPAGE"
check "durée totale calculée" "1 morceau · 4:00" "$SETPAGE"
check "liste des sets : nombre et durée adaptée" "1 morceau · 4:00" "$(curl -s -b $JAR $BASE/sets)"
SONG_VIS() { php -r '$p=require "tests/base_test.php"; $p->prepare("UPDATE partitions_songs SET visibility=? WHERE uuid=?")->execute([$argv[1],$argv[2]]);' "$1" "$UUID"; }
SONG_VIS private
check "liste des sets : privée d'un autre non comptée" "0 morceau<" "$(curl -s -b $JAR2 $BASE/sets)"
check "liste des sets : privée comptée pour l'admin" "1 morceau · 4:00" "$(curl -s -b $JAR $BASE/sets)"
SONG_VIS public
check "set : listes de variantes envoyées une fois" 'data-member-id="2"' "${SETPAGE##*<template id=\"variant-options\">}"
check_absent "set : pas de liste de variantes par morceau" 'data-member-id' "${SETPAGE%%<template id=\"variant-options\">*}"
check "surcharge configuration visible" "Gérard : 12 Cordes *" "$SETPAGE"
check_absent "set : plus de surcharge percussion" "Surcharge percussion" "$SETPAGE"
check "tonalité transposée dans le set" ">A<" "$SETPAGE"
check "note libre du set" "Intro slide" "$SETPAGE"
check "ajout set : formulaire recherche par complétion" 'class="set-add-song-form"' "$SETPAGE"
check "ajout set : script de complétion v83" '/assets/set-song-picker.js?v=83' "$SETPAGE"
check "ajout set : aide saisie titre/auteur" 'la liste se filtre en direct' "$SETPAGE"
check "ajout set : repli select sans JS" '<select name="song_uuid" required>' "$SETPAGE"
check "ajout set : partie inchangée" '<select name="part_id">' "$SETPAGE"
# Édition collaborative par Laurent (membre non propriétaire)
TOKEN=$(csrf $JAR2 /sets/1)
curl -s -b $JAR2 -o /dev/null --data-urlencode "csrf=$TOKEN" -d "label=Set 2" $BASE/sets/1/parts
check "set partagé éditable par un autre membre" "Set 2" "$(curl -s -b $JAR $BASE/sets/1/edit)"

# Set privé de Laurent : propriétaire seul, admin compris (21/12/2026)
TOKEN=$(csrf $JAR2 /sets/new)
curl -s -b $JAR2 -o /dev/null -d "csrf=$TOKEN&name=Set prive Laurent&visibility=private" $BASE/sets/new
PRIVATE_SET=$(php -r '$p=require "tests/base_test.php"; $st=$p->prepare("SELECT id FROM partitions_sets WHERE name=?"); $st->execute(["Set prive Laurent"]); echo $st->fetchColumn();')
PRIVATE_PART=$(PRIVATE_SET=$PRIVATE_SET php -r '$p=require "tests/base_test.php"; $st=$p->prepare("SELECT id FROM partitions_set_parts WHERE set_id=?"); $st->execute([(int)getenv("PRIVATE_SET")]); echo $st->fetchColumn();')
TOKEN=$(csrf $JAR2 /sets/$PRIVATE_SET)
curl -s -b $JAR2 -o /dev/null -d "csrf=$TOKEN&song_uuid=$UUID&part_id=$PRIVATE_PART" $BASE/sets/$PRIVATE_SET/items
PRIVATE_ITEM=$(PRIVATE_SET=$PRIVATE_SET php -r '$p=require "tests/base_test.php"; $st=$p->prepare("SELECT id FROM partitions_set_items WHERE set_id=?"); $st->execute([(int)getenv("PRIVATE_SET")]); echo $st->fetchColumn();')
check "set privé : propriétaire le voit en liste" "Set prive Laurent" "$(curl -s -b $JAR2 $BASE/sets)"
check_absent "set privé : absent de la liste admin" "Set prive Laurent" "$(curl -s -b $JAR $BASE/sets)"
check "set privé : détail admin refusé" "Set introuvable" "$(curl -s -b $JAR $BASE/sets/$PRIVATE_SET)"
check "set privé : PDF admin refusé" "Set introuvable" "$(curl -s -b $JAR $BASE/sets/$PRIVATE_SET/pdf)"
check "set privé : Jouer admin refusé" "Set introuvable" "$(curl -s -b $JAR "$BASE/songs/$UUID/play?set=$PRIVATE_SET&item=$PRIVATE_ITEM")"
TOKEN=$(csrf $JAR /sets)
check "set privé : suppression admin refusée" "Set introuvable" "$(curl -s -b $JAR -d "csrf=$TOKEN" $BASE/sets/$PRIVATE_SET/delete)"
TOKEN=$(csrf $JAR /sets)
check "set privé : édition admin refusée" "Set introuvable" "$(curl -s -b $JAR -d "csrf=$TOKEN&label=Intrusion" $BASE/sets/$PRIVATE_SET/parts)"
check "set privé : propriétaire détail OK" "Set prive Laurent" "$(curl -s -b $JAR2 $BASE/sets/$PRIVATE_SET)"
curl -s -b $JAR2 -o /tmp/set-prive.pdf $BASE/sets/$PRIVATE_SET/pdf
check "set privé : propriétaire PDF OK" "%PDF" "$(head -c 4 /tmp/set-prive.pdf)"
check "set privé : propriétaire Jouer OK" "Tulsa Time" "$(curl -s -b $JAR2 "$BASE/songs/$UUID/play?set=$PRIVATE_SET&item=$PRIVATE_ITEM")"
# Duplication
TOKEN=$(csrf $JAR /sets/1)
curl -s -b $JAR -o /dev/null -d "csrf=$TOKEN" $BASE/sets/1/duplicate
check "duplication de set" "Concert test (copie)" "$(curl -s -b $JAR $BASE/sets)"
# Export PDF du set
curl -s -b $JAR -o /tmp/set.pdf $BASE/sets/1/pdf
check "export PDF du set" "%PDF" "$(head -c 4 /tmp/set.pdf)"
# Accords au-dessus des mots dans le PDF (test unitaire, 13 contrôles)
check "export PDF : accords au-dessus des mots" "rangée accords au-dessus" \
  "$(php tests/test_pdf.php)"
# Mode Jouer enchaîné
PLAY=$(curl -s -b $JAR "$BASE/songs/$UUID/play?set=1&item=1")
check "mode Jouer : annotations du set" "12 Cordes" "$PLAY"
check "mode Jouer : métronome présent" "Lancer le métronome" "$PLAY"
check "mode Jouer : barre compacte pictogrammes" 'id="scroll-btn" class="play-icon-btn primary"' "$PLAY"
check "mode Jouer : vitesse x/10 affichée" 'id="speed-label"' "$PLAY"
check "mode Jouer : pause flottante" 'id="float-pause"' "$PLAY"
check "mode Jouer : bouton réduire flottant" 'id="reduce-btn"' "$PLAY"
check "mode Jouer : plein écran" "Plein écran, masquer les contrôles" "$PLAY"
check "mode Jouer : icône réduire SVG agrandie" 'viewBox="0 0 24 24"' "$PLAY"
check_absent "mode Jouer : plus de gros boutons empilés" "▶ Défiler" "$PLAY"
PLAYJS=$(curl -s $BASE/assets/play.js)
check "mode Jouer : fullscreen natif avec repli interne" "requestFullscreen" "$PLAYJS"
check "mode Jouer : sortie plein écran synchronisée" "fullscreenchange" "$PLAYJS"
check "mode Jouer : jouer/pause flottant toujours présent" "floatPause.classList.toggle('on', immersive)" "$PLAYJS"
check "mode Jouer : défilement fractionnaire 9-90 px/s" "speed() * 9" "$PLAYJS"
check "mode Jouer : wake lock écran" "navigator.wakeLock.request('screen')" "$PLAYJS"
check "mode Jouer : wake lock relâché à la fermeture" "'pagehide', releaseWakeLock" "$PLAYJS"
check "mode Jouer : wake lock repris au retour visible" \
  "document.visibilityState === 'visible') acquireWakeLock()" "$PLAYJS"
check "mode Jouer : défilement manuel resynchronisé (simulation Node)" \
  "reprise sans retour arrière" "$(node tests/test_play_scroll.js)"
check "mode Jouer : remplissage curseur vitesse normalisé" \
  "((v - 1) / 9 * 100)" "$PLAYJS"
PLAYCSS=$(curl -s $BASE/assets/style.css)
check "mode Jouer : piste curseur vitesse bord à bord" \
  "linear-gradient(to right, #c98a12 0 var(--speed-fill)" "$PLAYCSS"

check "mode Jouer : la croix ramène au set" 'href="/sets/1" aria-label="Fermer le mode Jouer"' "$PLAY"
check "mode Jouer : liste du set" 'id="set-list"' "$PLAY"
check "mode Jouer : précédent et suivant en plein écran" 'id="float-next"' "$PLAY"
SEUL=$(curl -s -b $JAR "$BASE/songs/$UUID/play")
check "mode Jouer hors set : la croix ramène à la fiche" "href=\"/songs/$UUID\" aria-label=\"Fermer le mode Jouer\"" "$SEUL"
check_absent "mode Jouer hors set : pas de liste" 'set-list' "$SEUL"
check_absent "mode Jouer hors set : ni précédent ni suivant" 'float-set' "$SEUL"

# Dépôt PDF par Laurent, notification admin, récupération et statut via API
printf '%%PDF-1.4\n1 0 obj<</Type/Catalog>>endobj\n%%%%EOF\n' > /tmp/depot.pdf
TOKEN=$(csrf $JAR2 /deposits/new)
curl -s -b $JAR2 -o /dev/null -F "csrf=$TOKEN" -F "file=@/tmp/depot.pdf;type=application/pdf" \
  -F "title=I Feel Fine" -F "author=The Beatles" -F "duration=2:20" -F "config_label=Cajon" $BASE/deposits/new
check "dépôt en attente de relecture visible" "En attente de relecture" "$(curl -s -b $JAR2 $BASE/deposits)"
check "e-mail immédiat à l'admin" "Nouveau dépôt" "$(cat storage/mail.log)"
check "API dépôt : variante catalogue" '"config_label":"Cajon"' "$(curl -s -H 'X-Sync-Token: jeton-de-test-local' $BASE/api/sync/deposits)"
check_absent "API dépôt : plus de percussion_label" "percussion_label" "$(curl -s -H 'X-Sync-Token: jeton-de-test-local' $BASE/api/sync/deposits)"
check "API : dépôt récupérable" "I Feel Fine" \
  "$(curl -s -H 'X-Sync-Token: jeton-de-test-local' $BASE/api/sync/deposits)"
curl -s -H 'X-Sync-Token: jeton-de-test-local' -o /tmp/depot-recup.pdf $BASE/api/sync/deposits/1/file
check "API : fichier du dépôt récupéré" "%PDF" "$(head -c 4 /tmp/depot-recup.pdf)"
curl -s -H 'X-Sync-Token: jeton-de-test-local' -H 'Content-Type: application/json' \
  -d '{"status":"integre","song_uuid":"11111111-1111-4111-8111-111111111111"}' \
  $BASE/api/sync/deposits/1/status > /dev/null
check "statut intégré renvoyé" "Intégré" "$(curl -s -b $JAR2 $BASE/deposits?finalises=1)"
check "e-mail au déposant" "Votre partition est en ligne" "$(cat storage/mail.log)"
# Dépôt refusé par type
echo "pas un pdf" > /tmp/faux.pdf
TOKEN=$(csrf $JAR2 /deposits/new)
curl -s -b $JAR2 -o /dev/null -F "csrf=$TOKEN" -F "file=@/tmp/faux.pdf;type=application/pdf" \
  -F "title=Faux" -F "author=Personne" $BASE/deposits/new
check "faux PDF refusé" "Seuls les PDF et DOCX" "$(curl -s -b $JAR2 $BASE/deposits/new)"

# --- Gestion des utilisateurs (édition, configurations, invitations, suppression) ---
# Recherche et badges dans la liste admin
check "admin : recherche par nom" "Gérard" "$(curl -s -b $JAR "$BASE/admin?q=G%C3%A9rard")"
check "admin : recherche sans résultat" "Aucun membre ne correspond" "$(curl -s -b $JAR "$BASE/admin?q=ZZZ")"
check "admin : badge sans compte" "sans compte" "$(curl -s -b $JAR $BASE/admin)"
# Édition membre : instruments cases + libre, nom, actif
EDIT2=$(curl -s -b $JAR $BASE/admin/members/2/edit)
check "édition membre : cases instruments" 'value="12 cordes"' "$EDIT2"
check "édition membre : variantes cochées listées" "Slide" "$EDIT2"
TOKEN=$(csrf $JAR /admin/members/2/edit)
curl -s -b $JAR -o /dev/null --data-urlencode "csrf=$TOKEN" --data-urlencode "display_name=Gérard" \
  -d "instruments[]=Guitare&instruments[]=Slide&instruments[]=12+cordes&active=1" \
  --data-urlencode "instruments_free=Banjo" $BASE/admin/members/2/edit
check "édition membre : instruments enregistrés" "Banjo" "$(curl -s -b $JAR $BASE/admin/members/2/edit)"
# Catalogue global : ajout, renommage/recoloration/réordre, suppression libre et refusée si utilisée/cochée
TOKEN=$(csrf $JAR /admin)
curl -s -b $JAR -o /dev/null --data-urlencode "csrf=$TOKEN" -d "label=Normal&color=%233a5f2a" $BASE/admin/variants
NORMAL_ID=$(php -r '$p=require "tests/base_test.php"; echo $p->query("SELECT id FROM partitions_config_options WHERE label='\''Normal'\''")->fetchColumn();')
TOKEN=$(csrf $JAR /admin)
curl -s -b $JAR -o /dev/null --data-urlencode "csrf=$TOKEN" -d "label=Acoustique&color=%23112233" $BASE/admin/variants/$NORMAL_ID/edit
check "catalogue : variante renommée" "Acoustique" "$(curl -s -b $JAR $BASE/admin)"
TOKEN=$(csrf $JAR /admin)
curl -s -b $JAR -o /dev/null -d "csrf=$TOKEN" $BASE/admin/variants/$NORMAL_ID/delete
check "catalogue : inutilisée supprimée" "Variante supprimée de la liste" "$(curl -s -b $JAR $BASE/admin)"
TOKEN=$(csrf $JAR /admin)
curl -s -b $JAR -o /dev/null -d "csrf=$TOKEN" $BASE/admin/variants/$SLIDE_ID/delete
check "catalogue : utilisée/cochée suppression refusée" "Suppression refusée" "$(curl -s -b $JAR $BASE/admin)"
ADMIN_VARIANTS=$(curl -s -b $JAR $BASE/admin)
check "catalogue : compteur usages en bulle" 'data-variant-label="Slide" data-variant-usages="2"' "$ADMIN_VARIANTS"
check "catalogue : croix inactive si usages" 'disabled title="Utilisée 2 fois : suppression impossible"' "$ADMIN_VARIANTS"
check_before "catalogue : ordre alphabétique après ajouts" 'data-variant-label="12 Cordes"' 'data-variant-label="Cajon"' "$ADMIN_VARIANTS"
check "membre non-admin : catalogue refusé" "Réservé" "$(curl -s -b $JAR2 $BASE/admin)"
# Compte lié : e-mail en double refusé, promotion puis rétrogradation, auto-rétrogradation refusée
TOKEN=$(csrf $JAR /admin/members/3/edit)
curl -s -b $JAR -o /dev/null --data-urlencode "csrf=$TOKEN" -d "email=admin@example.fr&role=member" $BASE/admin/users/2/edit
check "e-mail en double refusé" "déjà utilisé" "$(curl -s -b $JAR $BASE/admin/members/3/edit)"
TOKEN=$(csrf $JAR /admin/members/3/edit)
curl -s -b $JAR -o /dev/null --data-urlencode "csrf=$TOKEN" -d "email=laurent@example.fr&role=admin" $BASE/admin/users/2/edit
check "promotion admin" "compte admin" "$(curl -s -b $JAR $BASE/admin)"
TOKEN=$(csrf $JAR /admin/members/1/edit)
curl -s -b $JAR -o /dev/null --data-urlencode "csrf=$TOKEN" -d "email=admin@example.fr&role=member" $BASE/admin/users/1/edit
check "auto-rétrogradation refusée" "vous rétrograder vous-même" "$(curl -s -b $JAR $BASE/admin/members/1/edit)"
TOKEN=$(csrf $JAR /admin/members/3/edit)
curl -s -b $JAR -o /dev/null --data-urlencode "csrf=$TOKEN" -d "email=laurent@example.fr&role=member" $BASE/admin/users/2/edit
check "rétrogradation par un autre admin" "compte membre" "$(curl -s -b $JAR $BASE/admin)"
check "dernière connexion affichée" "Dernière connexion" "$(curl -s -b $JAR $BASE/admin/members/3/edit)"
# Réinitialisation par l'admin : lien émis dans le journal mail local
TOKEN=$(csrf $JAR /admin/members/3/edit)
curl -s -b $JAR -o /dev/null -d "csrf=$TOKEN" $BASE/admin/users/2/reset-password
check "réinitialisation admin : e-mail émis" "L'administrateur vous envoie un lien" "$(cat storage/mail.log)"
# Invitations : renvoi (ancien lien invalidé) et révocation
TOKEN=$(csrf $JAR /admin)
curl -s -b $JAR -o /dev/null --data-urlencode "csrf=$TOKEN" --data-urlencode "display_name=Invité" -d "instruments[]=Chant" $BASE/admin/members
TOKEN=$(csrf $JAR /admin)
curl -s -b $JAR -o /dev/null -d "csrf=$TOKEN&email=invite@example.fr" $BASE/admin/members/4/invite
OLD_TOKEN=$(grep -o 'invite?token=[a-f0-9]*' storage/mail.log | tail -1 | cut -d= -f2)
INV_ID=$(curl -s -b $JAR $BASE/admin | grep -o '/admin/invitations/[0-9]*/resend' | head -1 | cut -d/ -f4)
TOKEN=$(csrf $JAR /admin)
curl -s -b $JAR -o /dev/null -d "csrf=$TOKEN" $BASE/admin/invitations/$INV_ID/resend
NEW_TOKEN=$(grep -o 'invite?token=[a-f0-9]*' storage/mail.log | tail -1 | cut -d= -f2)
check "invitation renvoyée : nouveau lien" "en attente" "$(curl -s -b $JAR $BASE/admin)"
check "ancien lien d'invitation invalidé" "invalide ou expirée" "$(curl -s "$BASE/invite?token=$OLD_TOKEN")"
INV_ID2=$(curl -s -b $JAR $BASE/admin | grep -o '/admin/invitations/[0-9]*/revoke' | head -1 | cut -d/ -f4)
TOKEN=$(csrf $JAR /admin)
curl -s -b $JAR -o /dev/null -d "csrf=$TOKEN" $BASE/admin/invitations/$INV_ID2/revoke
check "invitation révoquée affichée" "révoquée" "$(curl -s -b $JAR $BASE/admin)"
check "lien révoqué inutilisable" "invalide ou expirée" "$(curl -s "$BASE/invite?token=$NEW_TOKEN")"
# Suppression membre : refusée si annotations (Gérard) ou compte (Laurent), acceptée si libre (Invité)
TOKEN=$(csrf $JAR /admin/members/2/edit)
curl -s -b $JAR -o /dev/null -d "csrf=$TOKEN&confirm=1" $BASE/admin/members/2/delete
check "suppression membre annoté refusée" "Suppression refusée" "$(curl -s -b $JAR $BASE/admin/members/2/edit)"
check "suppression membre avec compte bloquée" "compte de connexion" "$(curl -s -b $JAR $BASE/admin/members/3/edit)"
TOKEN=$(csrf $JAR /admin/members/4/edit)
curl -s -b $JAR -o /dev/null -d "csrf=$TOKEN&confirm=1" $BASE/admin/members/4/delete
check "suppression membre libre" "Membre supprimé" "$(curl -s -b $JAR $BASE/admin)"

# --- Avatar par membre (admin, profil, affichage, accès) ---
check "avatar : repli initiales sans photo" "avatar-initials" "$(curl -s -b $JAR $BASE/admin)"
printf 'iVBORw0KGgoAAAANSUhEUgAAAAgAAAAICAIAAABLbSncAAAACXBIWXMAAA7EAAAOxAGVKw4bAAAAFElEQVQImWM8YWPDgA0wYRUdtBIA/xQBULaJOz8AAAAASUVORK5CYII=' | base64 -d > /tmp/avatar1.png
printf 'iVBORw0KGgoAAAANSUhEUgAAAAgAAAAICAIAAABLbSncAAAACXBIWXMAAA7EAAAOxAGVKw4bAAAAFElEQVQImWO0qTjBgA0wYRUdtBIALHMBjKya6EQAAAAASUVORK5CYII=' | base64 -d > /tmp/avatar2.png
TOKEN=$(csrf $JAR /admin/members/2/edit)
curl -s -b $JAR -o /dev/null -F "csrf=$TOKEN" -F "avatar=@/tmp/avatar1.png;type=image/png" $BASE/admin/members/2/avatar
check "avatar : envoi admin enregistré" "Photo enregistrée" "$(curl -s -b $JAR $BASE/admin/members/2/edit)"
check "avatar : photo dans la liste admin" 'src="/members/2/avatar' "$(curl -s -b $JAR $BASE/admin)"
check "avatar : photo dans les annotations partition" 'src="/members/2/avatar' "$(curl -s -b $JAR $BASE/songs/$UUID)"
check "avatar : photo dans la vue set" 'src="/members/2/avatar' "$(curl -s -b $JAR $BASE/sets/1)"
check "avatar : servi en image aux connectés" "image/" "$(curl -s -b $JAR -D - -o /dev/null $BASE/members/2/avatar | grep -i '^Content-Type:')"
check "avatar : accès non connecté refusé (302)" "302" "$(curl -s -o /dev/null -w '%{http_code}' $BASE/members/2/avatar)"
echo "pas une image" > /tmp/faux-avatar.png
TOKEN=$(csrf $JAR /admin/members/2/edit)
curl -s -b $JAR -o /dev/null -F "csrf=$TOKEN" -F "avatar=@/tmp/faux-avatar.png;type=image/png" $BASE/admin/members/2/avatar
check "avatar : faux fichier refusé" "Format d’image non accepté" "$(curl -s -b $JAR $BASE/admin/members/2/edit)"
TOKEN=$(csrf $JAR /admin/members/2/edit)
curl -s -b $JAR -o /dev/null -F "csrf=$TOKEN" -F "avatar=@/tmp/avatar2.png;type=image/png" $BASE/admin/members/2/avatar
check "avatar : remplacement, un seul fichier" "1" "$(ls storage/avatars/ | grep -c '^2-')"
# Profil membre : Laurent gère sa photo et ses instruments, pas son rôle
check "profil : page Mon profil" "Mon profil" "$(curl -s -b $JAR2 $BASE/profile)"
TOKEN=$(csrf $JAR2 /profile)
curl -s -b $JAR2 -o /dev/null -F "csrf=$TOKEN" -F "avatar=@/tmp/avatar1.png;type=image/png" $BASE/profile/avatar
check "profil : photo personnelle enregistrée" 'src="/members/3/avatar' "$(curl -s -b $JAR2 $BASE/profile)"
TOKEN=$(csrf $JAR2 /profile)
curl -s -b $JAR2 -o /dev/null --data-urlencode "csrf=$TOKEN" --data-urlencode "display_name=Laurent" \
  -d "instruments[]=Basse&instruments[]=Chant&variants[]=$SHAKE_ID&role=admin&email=pirate@example.fr" $BASE/profile
check "profil : instruments modifiés" "Chant" "$(curl -s -b $JAR2 $BASE/profile)"
check "profil : variantes cochées enregistrées" "value=\"$SHAKE_ID\" checked" "$(curl -s -b $JAR2 $BASE/profile)"
check "profil : section variantes" "Variantes de jeu par morceau" "$(curl -s -b $JAR2 $BASE/profile)"
# Taille du texte en mode Jouer : profil, bornes, mode Jouer
check "taille du texte : 100 % par défaut" 'name="play_text_size"' "$(curl -s -b $JAR2 $BASE/profile)"
check "taille du texte : mode Jouer à 100 %" 'data-size="100"' "$(curl -s -b $JAR2 $BASE/songs/$UUID/play)"
TOKEN=$(csrf $JAR2 /profile)
check "taille du texte : réglage enregistré" '{"size":150,"time":' "$(curl -s -b $JAR2 -d "csrf=$TOKEN&size=150" $BASE/profile/play-text-size)"
JOUER=$(curl -s -b $JAR2 $BASE/songs/$UUID/play)
check "taille du texte : appliquée dès le serveur" 'class="sheet play-sheet" style="--text-size:1.5"' "$JOUER"
check "taille du texte : rattachée au compte" 'data-size="150"' "$JOUER"
for T in 60 210 125 abc '' '150;x'; do
  check "taille du texte : « $T » refusée" "422" "$(curl -s -o /dev/null -w '%{http_code}' -b $JAR2 --data-urlencode "csrf=$TOKEN" --data-urlencode "size=$T" $BASE/profile/play-text-size)"
done
check "taille du texte : jeton CSRF exigé" "419" "$(curl -s -o /dev/null -w '%{http_code}' -b $JAR2 -d "size=90" $BASE/profile/play-text-size)"
check "taille du texte : connexion exigée" "302" "$(curl -s -o /dev/null -w '%{http_code}' -d "size=90" $BASE/profile/play-text-size)"
check "taille du texte : refus sans effet" 'data-size="150"' "$(curl -s -b $JAR2 $BASE/songs/$UUID/play)"
check "taille du texte : propre à chaque membre" 'data-size="100"' "$(curl -s -b $JAR $BASE/songs/$UUID/play)"
curl -s -b $JAR2 -o /dev/null --data-urlencode "csrf=$TOKEN" --data-urlencode "display_name=Laurent" \
  -d "instruments[]=Basse&instruments[]=Chant&variants[]=$SHAKE_ID&play_text_size=80" $BASE/profile
check "taille du texte : réglée depuis Mon profil" 'data-size="80"' "$(curl -s -b $JAR2 $BASE/songs/$UUID/play)"
# Mode de défilement : profil, valeurs refusées, durée du morceau ou du set
check "défilement : vitesse par défaut dans le profil" 'value="speed" checked' "$(curl -s -b $JAR2 $BASE/profile)"
JOUER=$(curl -s -b $JAR2 $BASE/songs/$UUID/play)
check "défilement : vitesse par défaut en mode Jouer" 'data-mode="speed"' "$JOUER"
check "défilement : durée du morceau portée par la page" 'data-duration="210"' "$JOUER"
check "défilement : durée adaptée au set prioritaire" 'data-duration="240"' "$(curl -s -b $JAR "$BASE/songs/$UUID/play?set=1&item=1")"
check "défilement : morceau sans durée" 'data-duration=""' "$(curl -s -b $JAR2 $BASE/songs/55555555-5555-4555-8555-555555555555/play)"
TOKEN=$(csrf $JAR2 /profile)
check "défilement : réglage enregistré" '{"mode":"duration","time":' "$(curl -s -b $JAR2 -d "csrf=$TOKEN&mode=duration" $BASE/profile/play-scroll-mode)"
check "défilement : choix gardé en mode Jouer" 'data-mode="duration"' "$(curl -s -b $JAR2 $BASE/songs/$UUID/play)"
for M in '' vitesse Speed 1; do
  check "défilement : « $M » refusé" "422" "$(curl -s -o /dev/null -w '%{http_code}' -b $JAR2 --data-urlencode "csrf=$TOKEN" --data-urlencode "mode=$M" $BASE/profile/play-scroll-mode)"
done
check "défilement : tableau refusé" "422" "$(curl -s -o /dev/null -w '%{http_code}' -b $JAR2 -d "csrf=$TOKEN&mode[]=speed" $BASE/profile/play-scroll-mode)"
check "défilement : jeton CSRF exigé" "419" "$(curl -s -o /dev/null -w '%{http_code}' -b $JAR2 -d "mode=speed" $BASE/profile/play-scroll-mode)"
check "défilement : connexion exigée" "302" "$(curl -s -o /dev/null -w '%{http_code}' -d "mode=speed" $BASE/profile/play-scroll-mode)"
check "défilement : refus sans effet, coché dans le profil" 'value="duration" checked' "$(curl -s -b $JAR2 $BASE/profile)"
check "défilement : propre à chaque membre" 'data-mode="speed"' "$(curl -s -b $JAR $BASE/songs/$UUID/play)"
curl -s -b $JAR2 -o /dev/null --data-urlencode "csrf=$TOKEN" --data-urlencode "display_name=Laurent" \
  -d "instruments[]=Basse&instruments[]=Chant&variants[]=$SHAKE_ID&play_scroll_mode=speed" $BASE/profile
JOUER=$(curl -s -b $JAR2 $BASE/songs/$UUID/play)
check "défilement : réglé depuis Mon profil" 'data-mode="speed"' "$JOUER"
check "défilement : la taille du texte ne bouge pas" 'data-size="80"' "$JOUER"
check "profil : rôle non modifiable soi-même" "Réservé" "$(curl -s -b $JAR2 $BASE/admin)"
TOKEN=$(csrf $JAR /admin/members/2/edit)
curl -s -b $JAR -o /dev/null -d "csrf=$TOKEN" $BASE/admin/members/2/avatar/delete
check "avatar : suppression" "Photo supprimée" "$(curl -s -b $JAR $BASE/admin/members/2/edit)"
check "avatar : 404 après suppression" "404" "$(curl -s -b $JAR -o /dev/null -w '%{http_code}' $BASE/members/2/avatar)"
check "avatar : fichier nettoyé" "0" "$(ls storage/avatars/ | grep -c '^2-' || true)"

# --- Avatar sans photo : lettres et couleur personnalisables, cercle, nav ---
check "avatar lettres : défaut initiales du nom" 'avatar-initials avatar-len-1' "$(curl -s -b $JAR $BASE/admin)"
NAV=$(curl -s -b $JAR $BASE/songs)
check "nav : avatar cliquable vers le profil" 'class="who avatar-profile-link" href="/profile"' "$NAV"
check "nav : libellé accessible avec le nom" 'aria-label="Éditer mon profil (Admin)"' "$NAV"
if [[ "$NAV" == *'>Admin</span>'* ]]; then FAIL=$((FAIL+1)); echo "ÉCHEC nav : nom encore affiché"; else PASS=$((PASS+1)); echo "OK   nav : nom remplacé par l'avatar"; fi
check "nav : bouton Sortir conservé" "Sortir" "$NAV"
TOKEN=$(csrf $JAR /admin/members/2/edit)
curl -s -b $JAR -o /dev/null --data-urlencode "csrf=$TOKEN" --data-urlencode "avatar_initials=GéR" \
  -d "avatar_color_preset=%23274b73" $BASE/admin/members/2/avatar-style
check "avatar lettres : personnalisation admin enregistrée" "Lettres et couleur" "$(curl -s -b $JAR $BASE/admin/members/2/edit)"
ADMIN_PAGE=$(curl -s -b $JAR $BASE/admin)
check "avatar lettres : lettres personnalisées en majuscules" '>GÉR<' "$ADMIN_PAGE"
check "avatar lettres : couleur palette appliquée" 'background:#274b73;color:#ffffff' "$ADMIN_PAGE"
check "avatar lettres : classe cercle 3 lettres" 'avatar-initials avatar-len-3' "$ADMIN_PAGE"
TOKEN=$(csrf $JAR /admin/members/2/edit)
curl -s -b $JAR -o /dev/null -d "csrf=$TOKEN&avatar_initials=ABCD&avatar_color_preset=%23274b73" $BASE/admin/members/2/avatar-style
check "avatar lettres : trop long refusé" "Lettres d’avatar invalides" "$(curl -s -b $JAR $BASE/admin/members/2/edit)"
TOKEN=$(csrf $JAR /admin/members/2/edit)
curl -s -b $JAR -o /dev/null --data-urlencode "csrf=$TOKEN" --data-urlencode "avatar_initials=G!" \
  -d "avatar_color_preset=%23274b73" $BASE/admin/members/2/avatar-style
check "avatar lettres : symbole refusé, valeur conservée" '>GÉR<' "$(curl -s -b $JAR $BASE/admin)"
TOKEN=$(csrf $JAR /admin/members/2/edit)
curl -s -b $JAR -o /dev/null -d "csrf=$TOKEN&avatar_initials=GR&avatar_color_preset=custom&avatar_color_custom=%23ffee00" $BASE/admin/members/2/avatar-style
check "avatar couleur libre claire : texte foncé lisible" 'background:#ffee00;color:#1a1a1a' "$(curl -s -b $JAR $BASE/admin)"
TOKEN=$(csrf $JAR /admin/members/2/edit)
curl -s -b $JAR -o /dev/null -d "csrf=$TOKEN&avatar_initials=GR&avatar_color_preset=rouge" $BASE/admin/members/2/avatar-style
check "avatar couleur invalide refusée" "Couleur d’avatar invalide" "$(curl -s -b $JAR $BASE/admin/members/2/edit)"
# Profil : Laurent personnalise, sa photo reste prioritaire dans la nav
TOKEN=$(csrf $JAR2 /profile)
curl -s -b $JAR2 -o /dev/null -d "csrf=$TOKEN&avatar_initials=LAU&avatar_color_preset=%233a5f2a" $BASE/profile/avatar-style
check "profil avatar : lettres enregistrées" "Lettres et couleur" "$(curl -s -b $JAR2 $BASE/profile)"
check "profil avatar : aperçu lettres personnalisées" '>LAU<' "$(curl -s -b $JAR2 $BASE/profile)"
check "avatar : photo prioritaire sur les lettres (nav)" 'src="/members/3/avatar' "$(curl -s -b $JAR2 $BASE/songs)"
TOKEN=$(csrf $JAR2 /profile)
curl -s -b $JAR2 -o /dev/null -d "csrf=$TOKEN" $BASE/profile/avatar/delete
check "avatar : lettres affichées après suppression photo" '>LAU<' "$(curl -s -b $JAR2 $BASE/songs)"
# Retour aux valeurs par défaut (vide + Défaut)
TOKEN=$(csrf $JAR /admin/members/2/edit)
curl -s -b $JAR -o /dev/null -d "csrf=$TOKEN&avatar_initials=&avatar_color_preset=" $BASE/admin/members/2/avatar-style
check "avatar lettres : retour au défaut" '>G<' "$(curl -s -b $JAR $BASE/admin)"


# --- Dépôts : annulation, récupération, téléchargement ---
# Troisième compte (autre membre) inséré directement pour les refus d'accès
php <<'PHP'
<?php
$p = require "tests/base_test.php";
$now = gmdate('Y-m-d H:i:s');
$p->exec("INSERT INTO partitions_members (display_name, instruments, active, created_at) VALUES ('Autre','',1,'$now')");
$id = $p->lastInsertId();
$st = $p->prepare("INSERT INTO partitions_users (member_id,email,password_hash,role,created_at) VALUES (?,?,?,?,'$now')");
$st->execute([$id, 'autre@example.fr', password_hash('motdepasse-autre', PASSWORD_ARGON2ID), 'member']);
PHP
JAR3=/tmp/cookies-autre.txt; rm -f $JAR3
TOKEN=$(csrf $JAR3 /login)
curl -s -b $JAR3 -c $JAR3 -o /dev/null -d "csrf=$TOKEN&email=autre@example.fr&password=motdepasse-autre" $BASE/login
check "autre membre connecté" "Partitions" "$(curl -s -b $JAR3 $BASE/songs)"
# Dépôt annulable (id 2) par Laurent
TOKEN=$(csrf $JAR2 /deposits/new)
curl -s -b $JAR2 -o /dev/null -F "csrf=$TOKEN" -F "file=@/tmp/depot.pdf;type=application/pdf" \
  -F "title=Annulable" -F "author=Quelquun" $BASE/deposits/new
check "dépôt annulable : état en attente" "En attente de relecture" "$(curl -s -b $JAR2 $BASE/deposits)"
check "dépôt annulable : poubelle active" 'class="trash-btn" title="Annuler le dépôt"' "$(curl -s -b $JAR2 $BASE/deposits)"
check "dépôt : titre lien de téléchargement" 'href="/deposits/2/download"' "$(curl -s -b $JAR2 $BASE/deposits)"
check_absent "dépôt : plus de bouton télécharger" '>Télécharger le fichier déposé<' "$(curl -s -b $JAR2 $BASE/deposits)"
check "dépôt : date française" "Déposé le $(date +%d/%m/%Y)" "$(curl -s -b $JAR2 $BASE/deposits)"
check "admin voit tous les dépôts" "Annulable" "$(curl -s -b $JAR $BASE/deposits)"
check_absent "autre membre ne voit pas le dépôt" "Annulable" "$(curl -s -b $JAR3 $BASE/deposits)"
# Téléchargement : propriétaire et admin OK, autre membre refusé
curl -s -b $JAR2 -D /tmp/dl-owner.headers -o /tmp/dl-owner.pdf $BASE/deposits/2/download
check "téléchargement déposant : PDF" "%PDF" "$(head -c 4 /tmp/dl-owner.pdf)"
check "téléchargement déposant : nom d'origine" 'filename="depot.pdf"' "$(cat /tmp/dl-owner.headers)"
check "téléchargement admin : PDF" "%PDF" "$(curl -s -b $JAR $BASE/deposits/2/download | head -c 4)"
check "téléchargement autre membre refusé" "Réservé au déposant" "$(curl -s -b $JAR3 $BASE/deposits/2/download)"
# Annulation par un autre membre refusée, par le déposant OK
TOKEN=$(csrf $JAR3 /deposits)
check "annulation autre membre refusée" "Réservé au déposant" \
  "$(curl -s -b $JAR3 -d "csrf=$TOKEN" $BASE/deposits/2/cancel)"
FILES_BEFORE=$(ls storage/deposits | wc -l)
TOKEN=$(csrf $JAR2 /deposits)
curl -s -b $JAR2 -o /dev/null -d "csrf=$TOKEN" $BASE/deposits/2/cancel
check "dépôt annulé affiché" "Annulé" "$(curl -s -b $JAR2 $BASE/deposits?finalises=1)"
check "fichier du dépôt annulé nettoyé" "$((FILES_BEFORE - 1))" "$(ls storage/deposits | wc -l | tr -d ' ')"
check_absent "dépôt annulé absent de l'API" "Annulable" \
  "$(curl -s -H 'X-Sync-Token: jeton-de-test-local' $BASE/api/sync/deposits)"
check "téléchargement dépôt annulé : introuvable" "Dépôt introuvable" \
  "$(curl -s -b $JAR2 $BASE/deposits/2/download)"
# Dépôt récupéré via API (id 3) : état daté, annulation impossible
TOKEN=$(csrf $JAR2 /deposits/new)
curl -s -b $JAR2 -o /dev/null -F "csrf=$TOKEN" -F "file=@/tmp/depot.pdf;type=application/pdf" \
  -F "title=Recupere" -F "author=Quelquun" $BASE/deposits/new
curl -s -H 'X-Sync-Token: jeton-de-test-local' -o /dev/null $BASE/api/sync/deposits/3/file
check "dépôt récupéré : badge court daté" "Récupéré le $(date +%d/%m) à" "$(curl -s -b $JAR2 $BASE/deposits)"
check "dépôt récupéré : poubelle grisée" "trash-btn is-disabled" "$(curl -s -b $JAR2 $BASE/deposits)"
check "dépôt récupéré : message du pourquoi au clic" "Déjà récupéré par Muse, en relecture : annulation impossible" "$(curl -s -b $JAR2 $BASE/deposits)"
TOKEN=$(csrf $JAR2 /deposits)
curl -s -b $JAR2 -o /dev/null -d "csrf=$TOKEN" $BASE/deposits/3/cancel
check "annulation après récupération refusée" "déjà en relecture ou traité" "$(curl -s -b $JAR2 $BASE/deposits)"
check "dépôt récupéré toujours dans l'API" "Recupere" \
  "$(curl -s -H 'X-Sync-Token: jeton-de-test-local' $BASE/api/sync/deposits)"
check "API dépôts : retrieved_at exposé" "retrieved_at" \
  "$(curl -s -H 'X-Sync-Token: jeton-de-test-local' $BASE/api/sync/deposits)"

# --- Doublons / mises à jour déclarées au dépôt ---
# Similaire bibliothèque : écran de choix, puis mise à jour rattachée (id 4)
TOKEN=$(csrf $JAR2 /deposits/new)
SCREEN=$(curl -s -b $JAR2 -F "csrf=$TOKEN" -F "file=@/tmp/depot.pdf;type=application/pdf" \
  -F "title=tulsa time" -F "author=Autre Auteur" $BASE/deposits/new)
check "doublon bibliothèque : écran de choix" "Une partition similaire existe déjà" "$SCREEN"
check "doublon bibliothèque : origine affichée" "déjà dans la bibliothèque du groupe" "$SCREEN"
check "doublon bibliothèque : choix mise à jour" "C’est une mise à jour de cette partition" "$SCREEN"
check "doublon bibliothèque : choix autre version" "C’est une autre version / un autre morceau" "$SCREEN"
TOKEN=$(echo "$SCREEN" | grep -o 'name="csrf" value="[a-f0-9]*"' | head -1 | sed 's/.*value="//;s/"//')
curl -s -b $JAR2 -o /dev/null -d "csrf=$TOKEN&choice=song:$UUID" $BASE/deposits/confirm
check "mise à jour déclarée : état page Dépôts" "Mise à jour de « Tulsa Time » — en attente de relecture" "$(curl -s -b $JAR2 $BASE/deposits)"
API_DEPS=$(curl -s -H 'X-Sync-Token: jeton-de-test-local' $BASE/api/sync/deposits)
check "API : update_of_song_uuid exposé" "\"update_of_song_uuid\":\"$UUID\"" "$API_DEPS"
check "API : declared_update exposé" '"declared_update":true' "$API_DEPS"
check "API : similaires exposés" '"similars"' "$API_DEPS"
check "API : cible présente signalée" '"update_target_missing":false' "$API_DEPS"
# Article écarté : « ballade… » détecte « La ballade… », autre version (id 5)
TOKEN=$(csrf $JAR2 /deposits/new)
SCREEN=$(curl -s -b $JAR2 -F "csrf=$TOKEN" -F "file=@/tmp/depot.pdf;type=application/pdf" \
  -F "title=ballade des gens heureux" -F "author=Gérard Lenorman" $BASE/deposits/new)
check "doublon article La écarté : écran" "La ballade des gens heureux" "$SCREEN"
TOKEN=$(echo "$SCREEN" | grep -o 'name="csrf" value="[a-f0-9]*"' | head -1 | sed 's/.*value="//;s/"//')
curl -s -b $JAR2 -o /dev/null -d "csrf=$TOKEN&choice=independent" $BASE/deposits/confirm
check "autre version : dépôt indépendant enregistré" "ballade des gens heureux" "$(curl -s -b $JAR2 $BASE/deposits)"
check_absent "autre version : pas de mention mise à jour" "Mise à jour de « La ballade" "$(curl -s -b $JAR2 $BASE/deposits)"
# Accent + article L' : « l'ete indien » détecte « Été indien », annulation
TOKEN=$(csrf $JAR2 /deposits/new)
SCREEN=$(curl -s -b $JAR2 -F "csrf=$TOKEN" -F "file=@/tmp/depot.pdf;type=application/pdf" \
  -F "title=l'ete indien" -F "author=Personne" $BASE/deposits/new)
check "doublon accent/article : Été indien détecté" "Été indien" "$SCREEN"
TOKEN=$(echo "$SCREEN" | grep -o 'name="csrf" value="[a-f0-9]*"' | head -1 | sed 's/.*value="//;s/"//')
curl -s -b $JAR2 -o /dev/null -d "csrf=$TOKEN&choice=cancel" $BASE/deposits/confirm
check_absent "annulation à l'écran similaire : aucun dépôt" "ete indien" "$(curl -s -b $JAR2 $BASE/deposits)"
check "annulation à l'écran similaire : fichier en attente nettoyé" "0" "$(ls storage/pending 2>/dev/null | wc -l | tr -d ' ')"
# Similaire dépôt en attente/en relecture (Recupere id 3) : rattachement dépôt (id 6)
TOKEN=$(csrf $JAR2 /deposits/new)
SCREEN=$(curl -s -b $JAR2 -F "csrf=$TOKEN" -F "file=@/tmp/depot.pdf;type=application/pdf" \
  -F "title=RECUPERE" -F "author=Quelquun" $BASE/deposits/new)
check "doublon dépôt en attente : origine affichée" "dépôt en attente de relecture" "$SCREEN"
TOKEN=$(echo "$SCREEN" | grep -o 'name="csrf" value="[a-f0-9]*"' | head -1 | sed 's/.*value="//;s/"//')
curl -s -b $JAR2 -o /dev/null -d "csrf=$TOKEN&choice=deposit:3" $BASE/deposits/confirm
check "mise à jour de dépôt : état page Dépôts" "Mise à jour de « Recupere »" "$(curl -s -b $JAR2 $BASE/deposits)"
check "API : update_of_deposit_id exposé" '"update_of_deposit_id":3' \
  "$(curl -s -H 'X-Sync-Token: jeton-de-test-local' $BASE/api/sync/deposits)"
# Similaires : nom du déposant tiers masqué, le sien reste identifié (21/12/2026)
TOKEN=$(csrf $JAR /deposits/new)
SCREEN=$(curl -s -b $JAR -F "csrf=$TOKEN" -F "file=@/tmp/depot.pdf;type=application/pdf" \
  -F "title=RECUPERE" -F "author=Quelquun" $BASE/deposits/new)
# Similaires restreints (21/12/2026) : le dépôt en attente de Laurent
# n'est pas révélé à l'admin déposant, aucun écran, dépôt enregistré.
check_absent "similaires : dépôt en attente d'autrui non révélé" "Une partition similaire existe déjà" "$SCREEN"
check_absent "similaires : nom du déposant tiers masqué" "par Laurent" "$SCREEN"
ADMIN_DEP=$(php -r '$p=require "tests/base_test.php"; echo $p->query("SELECT MAX(id) FROM partitions_deposits")->fetchColumn();')
TOKEN=$(csrf $JAR /deposits)
curl -s -b $JAR -o /dev/null -d "csrf=$TOKEN" $BASE/deposits/$ADMIN_DEP/cancel
TOKEN=$(csrf $JAR2 /deposits/new)
SCREEN=$(curl -s -b $JAR2 -F "csrf=$TOKEN" -F "file=@/tmp/depot.pdf;type=application/pdf" \
  -F "title=RECUPERE" -F "author=Quelquun" $BASE/deposits/new)
check "similaires : son propre dépôt reste identifié" "dépôt en attente de relecture par Laurent" "$SCREEN"
TOKEN=$(csrf $JAR2 /deposits)
curl -s -b $JAR2 -o /dev/null -d "csrf=$TOKEN&choice=cancel" $BASE/deposits/confirm
# Cible supprimée avant récupération : API signale update_target_missing
delete_fixture_song "$UUID"
check "API : cible supprimée signalée" '"update_target_missing":true' \
  "$(curl -s -H 'X-Sync-Token: jeton-de-test-local' $BASE/api/sync/deposits)"
# Tulsa reste supprimée jusqu'à sa restauration en fixture plus bas.
# Refus avec motif visible par le déposant (dépôt indépendant id 5)
curl -s -H 'X-Sync-Token: jeton-de-test-local' -H 'Content-Type: application/json' \
  -d '{"status":"refuse","refusal_reason":"Déjà au répertoire, version actuelle conservée."}' \
  $BASE/api/sync/deposits/5/status > /dev/null
check "refus : état affiché" "Refusé" "$(curl -s -b $JAR2 $BASE/deposits?finalises=1)"
check "refus : motif visible déposant" "Déjà au répertoire, version actuelle conservée." "$(curl -s -b $JAR2 $BASE/deposits?finalises=1)"

# Filtre dépôts finalisés : masqués par défaut, ?finalises=1 les réaffiche
DEPS_DEFAULT=$(curl -s -b $JAR2 $BASE/deposits)
check "filtre finalisés : case cochée par défaut" 'checked> Masquer les dépôts finalisés' "$DEPS_DEFAULT"
check_absent "filtre finalisés : intégré masqué par défaut" "I Feel Fine" "$DEPS_DEFAULT"
check_absent "filtre finalisés : annulé masqué par défaut" "Annulable" "$DEPS_DEFAULT"
check_absent "filtre finalisés : refusé masqué par défaut" "ballade des gens heureux" "$DEPS_DEFAULT"
check "filtre finalisés : en relecture visible" "Recupere" "$DEPS_DEFAULT"
check "filtre finalisés : en attente visible" "Mise à jour de « Tulsa Time »" "$DEPS_DEFAULT"
check "filtre finalisés : compteur masqués" "3 dépôts finalisés masqués" "$DEPS_DEFAULT"
DEPS_ADMIN_DEFAULT=$(curl -s -b $JAR $BASE/deposits)
check_absent "filtre finalisés admin : intégré masqué par défaut" "I Feel Fine" "$DEPS_ADMIN_DEFAULT"
check "filtre finalisés admin : en relecture visible" "Recupere" "$DEPS_ADMIN_DEFAULT"
DEPS_SHOWN=$(curl -s -b $JAR2 "$BASE/deposits?finalises=1")
check_absent "filtre finalisés décoché : case non cochée" 'checked> Masquer les dépôts finalisés' "$DEPS_SHOWN"
check "filtre finalisés décoché : intégré réaffiché" "I Feel Fine" "$DEPS_SHOWN"
check "filtre finalisés décoché : annulé réaffiché" "Annulable" "$DEPS_SHOWN"
check "filtre finalisés décoché : refusé réaffiché" "ballade des gens heureux" "$DEPS_SHOWN"

# Retrait d'un dépôt finalisé de la liste du déposant (masquage seul)
check "retrait : bouton sur dépôt intégré" 'action="/deposits/1/dismiss"' "$(curl -s -b $JAR2 $BASE/deposits?finalises=1)"
check "retrait : libellé explicite" "Retirer de ma liste" "$(curl -s -b $JAR2 $BASE/deposits?finalises=1)"
check_absent "retrait : pas de bouton si non finalisé" 'action="/deposits/3/dismiss"' "$(curl -s -b $JAR2 $BASE/deposits)"
TOKEN=$(csrf $JAR3 /deposits)
check "retrait autre membre refusé" "Réservé au déposant" \
  "$(curl -s -b $JAR3 -d "csrf=$TOKEN" $BASE/deposits/1/dismiss)"
TOKEN=$(csrf $JAR /deposits)
check "retrait admin à la place du déposant refusé" "Réservé au déposant" \
  "$(curl -s -b $JAR -d "csrf=$TOKEN" $BASE/deposits/1/dismiss)"
TOKEN=$(csrf $JAR2 /deposits)
curl -s -b $JAR2 -o /dev/null -d "csrf=$TOKEN" $BASE/deposits/3/dismiss
check "retrait avant finalisation refusé" "pas encore finalisé" "$(curl -s -b $JAR2 $BASE/deposits)"
check "dépôt non finalisé toujours visible" "Recupere" "$(curl -s -b $JAR2 $BASE/deposits)"
TOKEN=$(csrf $JAR2 /deposits)
curl -s -b $JAR2 -o /dev/null -d "csrf=$TOKEN" $BASE/deposits/1/dismiss
check_absent "dépôt intégré retiré : masqué déposant" "I Feel Fine" "$(curl -s -b $JAR2 $BASE/deposits)"
check "dépôt intégré retiré : visible admin" "I Feel Fine" "$(curl -s -b $JAR $BASE/deposits?finalises=1)"
check "dépôt retiré : mention admin" "retiré de la liste du déposant" "$(curl -s -b $JAR $BASE/deposits?finalises=1)"
check "dépôt retiré : fichier toujours téléchargeable admin" "%PDF" \
  "$(curl -s -b $JAR $BASE/deposits/1/download | head -c 4)"
TOKEN=$(csrf $JAR2 /deposits)
curl -s -b $JAR2 -o /dev/null -d "csrf=$TOKEN" $BASE/deposits/5/dismiss
check_absent "dépôt refusé retiré : masqué déposant" "ballade des gens heureux" "$(curl -s -b $JAR2 $BASE/deposits)"
check "dépôt refusé retiré : visible admin" "ballade des gens heureux" "$(curl -s -b $JAR $BASE/deposits?finalises=1)"
TOKEN=$(csrf $JAR2 /deposits)
curl -s -b $JAR2 -o /dev/null -d "csrf=$TOKEN" $BASE/deposits/2/dismiss
check_absent "dépôt annulé retiré : masqué déposant" "Annulable" "$(curl -s -b $JAR2 $BASE/deposits)"

# Filtre finalisés : état vide propre quand tout est masqué (autre membre)
php <<'PHP'
<?php
$p = require "tests/base_test.php";
$now = gmdate('Y-m-d H:i:s');
$uid = $p->query("SELECT id FROM partitions_users WHERE email = 'autre@example.fr'")->fetchColumn();
$st = $p->prepare("INSERT INTO partitions_deposits
  (user_id, title, author, filename, storage_path, file_type, size_bytes, status, deposited_at, processed_at)
  VALUES (?, 'FinaliseSeul', 'Quelquun', 'depot.pdf', 'deposits/x.pdf', 'pdf', 10, 'integre', '$now', '$now')");
$st->execute([$uid]);
PHP
DEPS_EMPTY=$(curl -s -b $JAR3 $BASE/deposits)
check "filtre finalisés : état vide propre" "Aucun dépôt en cours. 1 dépôt finalisé masqué." "$DEPS_EMPTY"
check_absent "filtre finalisés : seul finalisé masqué" "FinaliseSeul" "$DEPS_EMPTY"
check "filtre finalisés : seul finalisé réaffiché" "FinaliseSeul" "$(curl -s -b $JAR3 "$BASE/deposits?finalises=1")"

# « Rester connecté » : cookie persistant, rotation, révocations
check "rester connecté : case décochée par défaut" 'name="remember" value="1" id="remember-check"> Rester connecté' \
  "$(curl -s $BASE/login)"
remember_value() { awk '$6=="partitions_remember"{v=$7} END{print v}' "$1"; }
only_remember_jar() { # jar source, jar cible : ne garde que le cookie persistant
  grep -P '\tpartitions_remember\t' "$1" > "$2" || true
}
JAR4=/tmp/cookies-remember.txt; rm -f $JAR4
TOKEN=$(csrf $JAR4 /login)
HEADERS=$(curl -s -i -b $JAR4 -c $JAR4 -d "csrf=$TOKEN&email=laurent@example.fr&password=motdepasse-laurent&remember=1" $BASE/login)
check "rester connecté : cookie posé" "Set-Cookie: partitions_remember=" "$HEADERS"
check "rester connecté : cookie HttpOnly" "partitions_remember=" "$HEADERS"
echo "$HEADERS" | grep -i 'set-cookie: partitions_remember=' | grep -qi 'httponly' \
  && PASS=$((PASS+1)) && echo "OK   rester connecté : HttpOnly confirmé" \
  || { FAIL=$((FAIL+1)); echo "ÉCHEC rester connecté : HttpOnly absent"; }
echo "$HEADERS" | grep -i 'set-cookie: partitions_remember=' | grep -qi 'samesite=lax' \
  && PASS=$((PASS+1)) && echo "OK   rester connecté : SameSite=Lax" \
  || { FAIL=$((FAIL+1)); echo "ÉCHEC rester connecté : SameSite absent"; }
REM1=$(remember_value $JAR4)
HASHCHECK=$(REM1="$REM1" php -r '
  $p = require "tests/base_test.php";
  $r = $p->query("SELECT selector, validator_hash FROM partitions_remember_tokens")->fetch(PDO::FETCH_ASSOC);
  [$sel, $val] = explode(":", str_replace("%3A", ":", getenv("REM1")));
  echo ($r && $r["selector"] === $sel && strlen($r["validator_hash"]) === 64
        && $r["validator_hash"] === hash("sha256", $val)
        && $r["validator_hash"] !== $val) ? "hache-ok" : "hache-ko";')
check "rester connecté : jeton haché en base" "hache-ok" "$HASHCHECK"
# Retour sans session : connexion automatique + rotation du validateur
JAR5=/tmp/cookies-auto.txt; only_remember_jar $JAR4 $JAR5
check "rester connecté : retour sans session connecté" "Sortir" "$(curl -s -b $JAR5 -c $JAR5 $BASE/songs)"
REM2=$(remember_value $JAR5)
if [ -n "$REM2" ] && [ "$REM2" != "$REM1" ]; then PASS=$((PASS+1)); echo "OK   rester connecté : rotation du validateur";
else FAIL=$((FAIL+1)); echo "ÉCHEC rester connecté : pas de rotation"; fi
# Ancien validateur rejoué aussitôt (réponse perdue, deux onglets) : accepté
# avec un jeton indépendant, celui de l'autre réponse reste valable
JAR6=/tmp/cookies-faux.txt; only_remember_jar $JAR4 $JAR6
check "délai de grâce : ancien validateur récent accepté" "Sortir" "$(curl -s -b $JAR6 -c $JAR6 $BASE/songs)"
JAR9=/tmp/cookies-grace.txt; only_remember_jar $JAR6 $JAR9
check "délai de grâce : jeton indépendant utilisable" "Sortir" "$(curl -s -b $JAR9 -c $JAR9 $BASE/songs)"
only_remember_jar $JAR5 $JAR9
check "délai de grâce : jeton de l'autre réponse utilisable" "Sortir" "$(curl -s -b $JAR9 -c $JAR9 $BASE/songs)"
# Validateur précédent rejoué après le délai = falsifié : refusé et tout est révoqué
php -r '$p = require "tests/base_test.php";
  $p->exec("UPDATE partitions_remember_tokens SET rotated_at = \"2020-01-01 00:00:00\"");'
only_remember_jar $JAR5 $JAR6
FAUX=$(curl -sL -b $JAR6 -c $JAR6 $BASE/songs)
check "jeton falsifié : retour connexion" "Rester connecté" "$FAUX"
check_absent "jeton falsifié : pas connecté" "Sortir" "$FAUX"
check "jeton falsifié : révocation totale" "0" "$(php -r '
  $p = require "tests/base_test.php";
  echo $p->query("SELECT COUNT(*) FROM partitions_remember_tokens t
                    JOIN partitions_users u ON u.id = t.user_id
                   WHERE u.email = '\''laurent@example.fr'\''")->fetchColumn();')"
# Déconnexion : révocation du jeton courant
TOKEN=$(csrf $JAR4 /login)
curl -s -b $JAR4 -c $JAR4 -o /dev/null -d "csrf=$TOKEN&email=laurent@example.fr&password=motdepasse-laurent&remember=1" $BASE/login
only_remember_jar $JAR4 $JAR5
TOKEN=$(csrf $JAR4 /songs)
curl -s -b $JAR4 -c $JAR4 -o /dev/null -d "csrf=$TOKEN" $BASE/logout
check_absent "déconnexion : cookie persistant effacé" "partitions_remember" "$(remember_value $JAR4)"
DECO=$(curl -s -b $JAR5 -c $JAR5 $BASE/songs)
check_absent "déconnexion : ancien cookie refusé" "Sortir" "$DECO"
# Réinitialisation du mot de passe : tous les jetons révoqués
TOKEN=$(csrf $JAR4 /login)
curl -s -b $JAR4 -c $JAR4 -o /dev/null -d "csrf=$TOKEN&email=laurent@example.fr&password=motdepasse-laurent&remember=1" $BASE/login
only_remember_jar $JAR4 $JAR5
check "reset mot de passe : session ouverte avant" "Sortir" "$(curl -s -b $JAR2 $BASE/songs)"
TOKEN=$(csrf $JAR4 /forgot)
curl -s -b $JAR4 -c $JAR4 -o /dev/null -d "csrf=$TOKEN&email=laurent@example.fr" $BASE/forgot
RESET_TOKEN_AVANT=$(grep -o 'reset?token=[a-f0-9]*' storage/mail.log | tail -1 | cut -d= -f2)
curl -s -b $JAR4 -c $JAR4 -o /dev/null -d "csrf=$TOKEN&email=laurent@example.fr" $BASE/forgot
RESET_TOKEN=$(grep -o 'reset?token=[a-f0-9]*' storage/mail.log | tail -1 | cut -d= -f2)
TOKEN=$(csrf $JAR4 "/reset?token=$RESET_TOKEN")
curl -s -b $JAR4 -c $JAR4 -o /dev/null -d "csrf=$TOKEN&token=$RESET_TOKEN&password=motdepasse-laurent2" $BASE/reset
check_absent "reset mot de passe : ancien cookie refusé" "Sortir" "$(curl -s -b $JAR5 -c $JAR5 $BASE/songs)"
# Session ordinaire ouverte ailleurs avant le changement : fermée aussi
FERMEE=$(curl -sL -b $JAR2 -c $JAR2 $BASE/songs)
check "reset mot de passe : session ouverte ailleurs fermée" "Rester connecté" "$FERMEE"
check_absent "reset mot de passe : session ailleurs déconnectée" "Sortir" "$FERMEE"
check "reset mot de passe : session d'un autre compte conservée" "Sortir" "$(curl -s -b $JAR $BASE/songs)"
check "reset mot de passe : autre lien en attente annulé" "Lien invalide" "$(curl -s "$BASE/reset?token=$RESET_TOKEN_AVANT")"
TOKEN=$(csrf $JAR2 /login)
curl -s -b $JAR2 -c $JAR2 -o /dev/null -d "csrf=$TOKEN&email=laurent@example.fr&password=motdepasse-laurent2" $BASE/login
check "reset mot de passe : reconnexion avec le nouveau" "Sortir" "$(curl -s -b $JAR2 $BASE/songs)"
# Sans la case : pas de cookie persistant
JAR7=/tmp/cookies-sans-remember.txt; rm -f $JAR7
TOKEN=$(csrf $JAR7 /login)
HEADERS=$(curl -s -i -b $JAR7 -c $JAR7 -d "csrf=$TOKEN&email=laurent@example.fr&password=motdepasse-laurent2" $BASE/login)
check_absent "sans case : pas de cookie persistant" "partitions_remember" "$(remember_value $JAR7)"
check "sans case : connexion normale" "Sortir" "$(curl -s -b $JAR7 $BASE/songs)"
# Compte désactivé : connexion automatique refusée + jeton révoqué
JAR8=/tmp/cookies-autre-remember.txt; rm -f $JAR8
TOKEN=$(csrf $JAR8 /login)
curl -s -b $JAR8 -c $JAR8 -o /dev/null -d "csrf=$TOKEN&email=autre@example.fr&password=motdepasse-autre&remember=1" $BASE/login
only_remember_jar $JAR8 $JAR5
AUTRE_ID=$(php -r '$p = require "tests/base_test.php";
  echo $p->query("SELECT id FROM partitions_users WHERE email = '\''autre@example.fr'\''")->fetchColumn();')
TOKEN=$(csrf $JAR /admin)
curl -s -b $JAR -o /dev/null -d "csrf=$TOKEN" $BASE/admin/users/$AUTRE_ID/toggle
DESACTIVE=$(curl -sL -b $JAR5 -c $JAR5 $BASE/songs)
check "compte désactivé : retour connexion" "Rester connecté" "$DESACTIVE"
check_absent "compte désactivé : pas connecté" "Sortir" "$DESACTIVE"
TOKENS_AUTRE=$(AUTRE_ID="$AUTRE_ID" php -r '
  $p = require "tests/base_test.php";
  echo $p->query("SELECT COUNT(*) FROM partitions_remember_tokens WHERE user_id = " . (int)getenv("AUTRE_ID"))->fetchColumn();')
check "compte désactivé : jetons révoqués" "0" "$TOKENS_AUTRE"
TOKEN=$(csrf $JAR /admin)
curl -s -b $JAR -o /dev/null -d "csrf=$TOKEN" $BASE/admin/users/$AUTRE_ID/toggle


# Clés d'accès (passkeys) : authenticator virtuel ES256 + activation invitation
PKOUT=$(php tests/test_passkey.php "$BASE" laurent@example.fr 'motdepasse-laurent2' admin@example.fr 'motdepasse-admin' 2>&1)
echo "$PKOUT"
for marker in "passkey défi expiré refusé" "passkey EdDSA vérifiée" "passkey RS256 vérifiée" \
  "passkey section profil" "passkey enregistrement" "passkey resident key exigée" \
  "passkey options forme exacte" "passkey repli compatible Android présent" "passkey erreur TLS message dédié" \
  "passkey pkSupported défini avant usage" \
  "passkey erreur client journalisée" \
  "passkey listée au profil" "passkey carte compacte dates françaises" \
  "passkey renommage replié" "passkey renommage fonctionnel" "passkey carte admin" \
  "passkey bouton connexion" "passkey options connexion desktop" "passkey watchdog anti-blocage" "favicon présent" "passkey connexion sans e-mail" \
  "passkey session ouverte" "passkey défi rejoué refusé" "passkey compteur qui recule refusé" \
  "passkey révoquée refusée" "passkey ré-enregistrement après révocation" \
  "passkey compte désactivé refusé" "passkey connexion après réactivation" \
  "passkey mot de passe toujours OK" "activation redirige vers proposition clé" \
  "activation proposition affichée" "activation Plus tard vers accueil" \
  "activation création clé pendant activation" "activation clé utilisable à la connexion"; do
  check "$marker" "PASS:$marker" "$PKOUT"
done

# Pièce jointe d'une fiche supprimée : refusée à tous, admin compris (21/12/2026)
FILE_UUID=22222222-2222-4222-8222-222222222222
FILE_B64=$(printf '%%PDF-1.4 fichier joint' | base64 -w0)
seed_fixture_song "{\"uuid\":\"$FILE_UUID\",\"title\":\"Fiche Fichier\",\"author\":\"Test\",\"lyrics\":\"[G]la\",\"files\":[{\"filename\":\"fiche.pdf\",\"content_base64\":\"$FILE_B64\"}]}"
FILE_ID=$(FILE_UUID=$FILE_UUID php -r '$p=require "tests/base_test.php"; $st=$p->prepare("SELECT id FROM partitions_song_files WHERE song_uuid=?"); $st->execute([getenv("FILE_UUID")]); echo $st->fetchColumn();')
check "fichier fiche active : membre OK" "%PDF" "$(curl -s -b $JAR2 $BASE/files/$FILE_ID | head -c 4)"
check "fichier fiche active : admin OK" "%PDF" "$(curl -s -b $JAR $BASE/files/$FILE_ID | head -c 4)"
delete_fixture_song "$FILE_UUID"
check "fichier fiche supprimée : membre refusé" "Fichier introuvable" "$(curl -s -b $JAR2 $BASE/files/$FILE_ID)"
check "fichier fiche supprimée : admin refusé" "Fichier introuvable" "$(curl -s -b $JAR $BASE/files/$FILE_ID)"

# Journal réservé à l'admin (21/12/2026)
check "journal : membre refusé" "Journal réservé" "$(curl -s -b $JAR2 $BASE/journal)"
check_absent "journal : lien absent pour un membre" 'href="/journal"' "$(curl -s -b $JAR2 $BASE/songs)"
check "journal : lien présent pour l'admin" 'href="/journal"' "$(curl -s -b $JAR $BASE/songs)"


# Impersonation admin : naviguer en tant qu'autre musicien (21/12/2026)
check "impersonation : bouton sur fiche sans compte" "Se connecter en tant que Gérard" \
  "$(curl -s -b $JAR $BASE/admin/members/2/edit)"
TOKEN=$(csrf $JAR2 /songs)
check "impersonation : membre non-admin refusé" "Réservé" \
  "$(curl -s -b $JAR2 -d "csrf=$TOKEN" $BASE/admin/members/2/impersonate)"
# Bascule en tant que Gérard (sans compte ni e-mail)
TOKEN=$(csrf $JAR /admin/members/2/edit)
curl -s -b $JAR -c $JAR -o /dev/null -d "csrf=$TOKEN" $BASE/admin/members/2/impersonate
IMP=$(curl -s -b $JAR $BASE/songs)
check "impersonation sans compte : bandeau" "Vous naviguez en tant que" "$IMP"
check "impersonation sans compte : musicien nommé" "Gérard" "$IMP"
check "impersonation : Sortir devient retour admin" "Sortir (retour admin)" "$IMP"
check_absent "impersonation : pas de lien Admin" 'href="/admin"' "$IMP"
check_absent "impersonation : pas de lien Journal" 'href="/journal"' "$IMP"
check "impersonation : Admin refusé" "Réservé" "$(curl -s -b $JAR $BASE/admin)"
check "impersonation : Journal refusé" "Journal réservé" "$(curl -s -b $JAR $BASE/journal)"
check "impersonation : profil du musicien" "Gérard" "$(curl -s -b $JAR $BASE/profile)"
check "impersonation : variantes du musicien cochées" "value=\"$SLIDE_ID\" checked" "$(curl -s -b $JAR $BASE/profile)"
check "impersonation : clés bloquées au profil" "indisponible pendant une" "$(curl -s -b $JAR $BASE/profile)"
TOKEN=$(csrf $JAR /songs)
check "impersonation : création clé bloquée" "indisponible" \
  "$(curl -s -b $JAR -H 'Content-Type: application/json' -d "{\"csrf\":\"$TOKEN\"}" $BASE/passkeys/register/options)"
check "impersonation : mot de passe oublié bloqué" "Indisponible" \
  "$(curl -s -b $JAR -d "csrf=$TOKEN&email=x@example.fr" $BASE/forgot)"
check_absent "impersonation : set privé de Laurent invisible" "Set prive Laurent" \
  "$(curl -s -b $JAR $BASE/sets)"
check "impersonation : set privé de Laurent refusé" "Set introuvable" \
  "$(curl -s -b $JAR $BASE/sets/$PRIVATE_SET)"
# Set privé et dépôt créés en tant que Gérard (sans compte) : à lui
TOKEN=$(csrf $JAR /sets/new)
curl -s -b $JAR -o /dev/null -d "csrf=$TOKEN&name=Set prive Gerard&visibility=private" $BASE/sets/new
check "impersonation sans compte : son set privé visible" "Set prive Gerard" \
  "$(curl -s -b $JAR $BASE/sets)"
TOKEN=$(csrf $JAR /deposits/new)
curl -s -b $JAR -o /dev/null -F "csrf=$TOKEN" -F "file=@/tmp/depot.pdf;type=application/pdf" \
  -F "title=Depot Gerard" -F "author=Test" $BASE/deposits/new
check "impersonation sans compte : son dépôt visible" "Depot Gerard" \
  "$(curl -s -b $JAR $BASE/deposits)"
check_absent "impersonation : dépôts des autres invisibles" "I Feel Fine" \
  "$(curl -s -b $JAR "$BASE/deposits?finalises=1")"
check "impersonation : dépôt sans compte récupérable API" "Depot Gerard" \
  "$(curl -s -H 'X-Sync-Token: jeton-de-test-local' $BASE/api/sync/deposits)"
# Pas d'impersonation en chaîne
TOKEN=$(csrf $JAR /songs)
check "impersonation : pas de chaîne" "Réservé" \
  "$(curl -s -b $JAR -d "csrf=$TOKEN" $BASE/admin/members/3/impersonate)"
# Sortir = retour admin, sans déconnexion
TOKEN=$(csrf $JAR /songs)
curl -s -b $JAR -c $JAR -o /dev/null -d "csrf=$TOKEN" $BASE/logout
BACK=$(curl -s -b $JAR $BASE/songs)
check "impersonation : retour admin connecté" 'href="/admin"' "$BACK"
check_absent "impersonation : bandeau parti après retour" "Vous naviguez en tant que" "$BACK"
check_absent "impersonation : set privé Gérard invisible pour admin" "Set prive Gerard" \
  "$(curl -s -b $JAR $BASE/sets)"
# Bascule en tant que Laurent (avec compte) : ses sets privés et dépôts
TOKEN=$(csrf $JAR /admin/members/3/edit)
curl -s -b $JAR -c $JAR -o /dev/null -d "csrf=$TOKEN" $BASE/admin/members/3/impersonate
check "impersonation avec compte : bandeau Laurent" "Laurent" "$(curl -s -b $JAR $BASE/songs)"
check "impersonation avec compte : son set privé visible" "Set prive Laurent" \
  "$(curl -s -b $JAR $BASE/sets)"
TOKEN=$(csrf $JAR /deposits/new)
curl -s -b $JAR -o /dev/null -F "csrf=$TOKEN" -F "file=@/tmp/depot.pdf;type=application/pdf" \
  -F "title=Depot Laurent Imp" -F "author=Test" $BASE/deposits/new
check "impersonation avec compte : ses dépôts visibles" "Depot Laurent Imp" \
  "$(curl -s -b $JAR "$BASE/deposits?finalises=1")"
check_absent "impersonation avec compte : dépôt Gérard invisible" "Depot Gerard" \
  "$(curl -s -b $JAR "$BASE/deposits?finalises=1")"
TOKEN=$(csrf $JAR /songs)
curl -s -b $JAR -c $JAR -o /dev/null -d "csrf=$TOKEN" $BASE/logout
check "impersonation avec compte : retour admin" 'href="/admin"' "$(curl -s -b $JAR $BASE/songs)"


# --- Partitions privées par musicien (21/12/2026) ---
# Tulsa Time avait été supprimée en fixture : la restaurer publique en base
# de test (aucune route de publication globale ne le permet plus).
seed_fixture_song "{\"uuid\":\"$UUID\",\"title\":\"Tulsa Time\",\"author\":\"Eric Clapton\",\"lyrics\":\"[G]restaure\",\"visibility\":\"public\"}"
PRIV_UUID=33333333-3333-4333-8333-333333333333
PRIV_B64=$(printf '%%PDF-1.4 prive' | base64 -w0)
seed_fixture_song "{\"uuid\":\"$PRIV_UUID\",\"title\":\"Secret Laurent\",\"author\":\"Laurent\",\"lyrics\":\"[G]secret\",\"owner_member_id\":3,\"visibility\":\"private\",\"files\":[{\"filename\":\"secret.pdf\",\"content_base64\":\"$PRIV_B64\"}]}"
PRIV_FILE=$(PRIV_UUID=$PRIV_UUID php -r '$p=require "tests/base_test.php"; $st=$p->prepare("SELECT id FROM partitions_song_files WHERE song_uuid=?"); $st->execute([getenv("PRIV_UUID")]); echo $st->fetchColumn();')
check "privée : propriétaire la voit en liste" "Secret Laurent" "$(curl -s -b $JAR2 $BASE/songs)"
check "privée : badge propriétaire" "Privée" "$(curl -s -b $JAR2 $BASE/songs)"
check_absent "privée : absente liste autre membre" "Secret Laurent" "$(curl -s -b $JAR3 $BASE/songs)"
check_absent "privée : absente recherche autre membre" "Secret Laurent" "$(curl -s -b $JAR3 "$BASE/songs?q=Secret")"
check "privée : fiche autre membre refusée" "Partition introuvable" "$(curl -s -b $JAR3 $BASE/songs/$PRIV_UUID)"
check "privée : Jouer autre membre refusé" "Partition introuvable" "$(curl -s -b $JAR3 $BASE/songs/$PRIV_UUID/play)"
check "privée : PDF autre membre refusé" "Partition introuvable" "$(curl -s -b $JAR3 $BASE/songs/$PRIV_UUID/pdf)"
check "privée : fichier autre membre refusé" "Fichier introuvable" "$(curl -s -b $JAR3 $BASE/files/$PRIV_FILE)"
TOKEN=$(csrf $JAR3 /songs)
check "privée : annotations autre membre refusées" "Partition introuvable" \
  "$(curl -s -b $JAR3 -d "csrf=$TOKEN&comments=intrusion" $BASE/songs/$PRIV_UUID/annotations)"
check "privée : admin voit en liste avec badge nommé" "Privée — Laurent" "$(curl -s -b $JAR $BASE/songs)"
check "privée : fiche admin OK" "Secret Laurent" "$(curl -s -b $JAR $BASE/songs/$PRIV_UUID)"
check "privée : fichier propriétaire OK" "%PDF" "$(curl -s -b $JAR2 $BASE/files/$PRIV_FILE | head -c 4)"
check "filtre Mes partitions" "Secret Laurent" "$(curl -s -b $JAR2 "$BASE/songs?view=mine")"
check_absent "filtre Publiques exclut privée" "Secret Laurent" "$(curl -s -b $JAR2 "$BASE/songs?view=public")"
check "existant public inchangé" "Tulsa Time" "$(curl -s -b $JAR3 $BASE/songs)"
# Dépôt : privée par défaut, choix explicite transmis à l'API
check "dépôt : privée cochée par défaut" 'value="private" checked' "$(curl -s -b $JAR2 /dev/null; curl -s -b $JAR2 $BASE/deposits/new)"
TOKEN=$(csrf $JAR2 /deposits/new)
curl -s -b $JAR2 -o /dev/null -F "csrf=$TOKEN" -F "file=@/tmp/depot.pdf;type=application/pdf" \
  -F "title=Depot Prive Defaut" -F "author=Laurent" $BASE/deposits/new
TOKEN=$(csrf $JAR2 /deposits/new)
curl -s -b $JAR2 -o /dev/null -F "csrf=$TOKEN" -F "file=@/tmp/depot.pdf;type=application/pdf" \
  -F "title=Depot Public Choix" -F "author=Laurent" -F "visibility=public" $BASE/deposits/new
API_DEPS=$(curl -s -H 'X-Sync-Token: jeton-de-test-local' $BASE/api/sync/deposits)
check "API dépôt : owner_member_id exposé" '"owner_member_id":3' "$API_DEPS"
check "API dépôt : owner_name exposé" '"owner_name":"Laurent"' "$API_DEPS"
check "API dépôt : visibility privée par défaut" '"visibility":"private"' "$API_DEPS"
check "API dépôt : visibility publique choisie" '"visibility":"public"' "$API_DEPS"
check "dépôt privé : badge page Dépôts" "Privée" "$(curl -s -b $JAR2 $BASE/deposits)"
# Similaires restreints : autre membre ne voit pas la privée, propriétaire oui
TOKEN=$(csrf $JAR3 /deposits/new)
SCREEN=$(curl -s -b $JAR3 -F "csrf=$TOKEN" -F "file=@/tmp/depot.pdf;type=application/pdf" \
  -F "title=secret laurent" -F "author=Autre" $BASE/deposits/new)
check_absent "similaires : privée d'autrui non révélée" "Une partition similaire existe déjà" "$SCREEN"
AUTRE_DEP=$(php -r '$p=require "tests/base_test.php"; echo $p->query("SELECT MAX(id) FROM partitions_deposits")->fetchColumn();')
TOKEN=$(csrf $JAR3 /deposits)
curl -s -b $JAR3 -o /dev/null -d "csrf=$TOKEN" $BASE/deposits/$AUTRE_DEP/cancel
TOKEN=$(csrf $JAR2 /deposits/new)
SCREEN=$(curl -s -b $JAR2 -F "csrf=$TOKEN" -F "file=@/tmp/depot.pdf;type=application/pdf" \
  -F "title=secret laurent" -F "author=Laurent" $BASE/deposits/new)
check "similaires : sa propre privée détectée" "Une partition similaire existe déjà" "$SCREEN"
TOKEN=$(csrf $JAR2 /deposits)
curl -s -b $JAR2 -o /dev/null -d "csrf=$TOKEN&choice=cancel" $BASE/deposits/confirm
# Sets : partagé refuse la privée, privé du propriétaire l'accepte
TOKEN=$(csrf $JAR2 /sets/1)
curl -s -b $JAR2 -o /dev/null -d "csrf=$TOKEN&song_uuid=$PRIV_UUID&part_id=1" $BASE/sets/1/items
check "set partagé : ajout privée refusé explicite" "impossible de l’ajouter à un set partagé" \
  "$(curl -s -b $JAR2 $BASE/sets/1)"
check_absent "set partagé : privée absente du détail" "Secret Laurent" "$(curl -s -b $JAR3 $BASE/sets/1)"
TOKEN=$(csrf $JAR2 /sets/$PRIVATE_SET)
curl -s -b $JAR2 -o /dev/null -d "csrf=$TOKEN&song_uuid=$PRIV_UUID&part_id=$PRIVATE_PART" $BASE/sets/$PRIVATE_SET/items
check "set privé propriétaire : privée acceptée" "Secret Laurent" "$(curl -s -b $JAR2 $BASE/sets/$PRIVATE_SET)"
curl -s -b $JAR2 -o /tmp/set-prive2.pdf $BASE/sets/$PRIVATE_SET/pdf
check "set privé propriétaire : PDF généré" "%PDF" "$(head -c 4 /tmp/set-prive2.pdf)"
# Public -> privé interdit si dans un set partagé, sets nommés
TOKEN=$(csrf $JAR /songs/$UUID)
curl -s -b $JAR -o /dev/null -d "csrf=$TOKEN&visibility=private" $BASE/songs/$UUID/visibility
check "public->privé interdit set partagé nommé" "Concert test" "$(curl -s -b $JAR $BASE/songs/$UUID)"
check "public->privé interdit : toujours publique" "Tulsa Time" "$(curl -s -b $JAR3 $BASE/songs)"
check "ancienne API : public->privé impossible par publication globale" "publication globale désactivée" \
  "$(curl -s -H 'X-Sync-Token: jeton-de-test-local' -H 'Content-Type: application/json' \
     -d "{\"songs\":[{\"uuid\":\"$UUID\",\"title\":\"Tulsa Time\",\"author\":\"Eric Clapton\",\"lyrics\":\"[G]x\",\"owner_member_id\":1,\"visibility\":\"private\"}]}" \
     $BASE/api/sync/songs)"
check "ancienne API : Tulsa toujours publique après tentative" "Tulsa Time" "$(curl -s -b $JAR3 $BASE/songs)"
# Privé -> public avec similaire public : avertissement puis confirmation
PUB_UUID=44444444-4444-4444-8444-444444444444
seed_fixture_song "{\"uuid\":\"$PUB_UUID\",\"title\":\"Secret Laurent\",\"author\":\"Autre\",\"lyrics\":\"[G]public\",\"owner_member_id\":1,\"visibility\":\"public\"}"
TOKEN=$(csrf $JAR2 /songs/$PRIV_UUID)
WARN=$(curl -s -b $JAR2 -d "csrf=$TOKEN&visibility=public" $BASE/songs/$PRIV_UUID/visibility)
check "privé->public : avertissement similaire" "similaire est déjà visible" "$WARN"
check "privé->public : toujours privée avant confirmation" "Partition introuvable" \
  "$(curl -s -b $JAR3 $BASE/songs/$PRIV_UUID)"
TOKEN=$(csrf $JAR2 /songs/$PRIV_UUID)
curl -s -b $JAR2 -o /dev/null -d "csrf=$TOKEN&visibility=public&confirm_similar=1" $BASE/songs/$PRIV_UUID/visibility
check "privé->public confirmé : visible autre membre" "Secret Laurent" "$(curl -s -b $JAR3 $BASE/songs/$PRIV_UUID)"
TOKEN=$(csrf $JAR2 /songs/$PRIV_UUID)
curl -s -b $JAR2 -o /dev/null -d "csrf=$TOKEN&visibility=private" $BASE/songs/$PRIV_UUID/visibility
check "public->privé hors set partagé : redevient privée" "Partition introuvable" \
  "$(curl -s -b $JAR3 $BASE/songs/$PRIV_UUID)"
# Remplacement ciblé du nouvel espace : propriétaire d'origine conservé
PRIV_REV=$(curl -s -H 'X-Sync-Token: jeton-de-test-local' $BASE/api/sync/songs/$PRIV_UUID | grep -o '"revision":"[a-f0-9]*"' | head -1 | cut -d'"' -f4)
curl -s -H 'X-Sync-Token: jeton-de-test-local' -H 'Content-Type: application/json' \
  -d "{\"mode\":\"replace\",\"target_uuid\":\"$PRIV_UUID\",\"expected_revision\":\"$PRIV_REV\",\"title\":\"Secret Laurent\",\"author\":\"Laurent\",\"lyrics\":\"[G]v2\",\"owner_member_id\":1,\"visibility\":\"public\"}" \
  $BASE/api/sync/republish > /dev/null
check "remplacement : propriétaire d'origine conservé" "3" \
  "$(PRIV_UUID=$PRIV_UUID php -r '$p=require "tests/base_test.php"; $st=$p->prepare("SELECT owner_member_id FROM partitions_songs WHERE uuid=?"); $st->execute([getenv("PRIV_UUID")]); echo $st->fetchColumn();')"
# Impersonation : ses privées oui, celles des autres non, bascule des siennes
GERARD_UUID=55555555-5555-4555-8555-555555555555
seed_fixture_song "{\"uuid\":\"$GERARD_UUID\",\"title\":\"Secret Gerard\",\"author\":\"Gerard\",\"lyrics\":\"[G]g\",\"owner_member_id\":2,\"visibility\":\"private\"}"
TOKEN=$(csrf $JAR /admin/members/2)
curl -s -b $JAR -c $JAR -o /dev/null -d "csrf=$TOKEN" $BASE/admin/members/2/impersonate
check "impersonation : sa privée visible" "Secret Gerard" "$(curl -s -b $JAR $BASE/songs)"
check_absent "impersonation : privée d'autrui invisible" "$PRIV_UUID" "$(curl -s -b $JAR $BASE/songs)"
check "impersonation : privée d'autrui refusée" "Partition introuvable" "$(curl -s -b $JAR $BASE/songs/$PRIV_UUID)"
TOKEN=$(csrf $JAR /songs/$GERARD_UUID)
curl -s -b $JAR -o /dev/null -d "csrf=$TOKEN&visibility=public" $BASE/songs/$GERARD_UUID/visibility
check "impersonation : bascule de sa privée possible" "Secret Gerard" "$(curl -s -b $JAR3 $BASE/songs)"
TOKEN=$(csrf $JAR /songs)
curl -s -b $JAR -c $JAR -o /dev/null -d "csrf=$TOKEN" $BASE/logout
TOKEN=$(csrf $JAR /songs/$GERARD_UUID)
curl -s -b $JAR -o /dev/null -d "csrf=$TOKEN&visibility=private" $BASE/songs/$GERARD_UUID/visibility


# --- Éditeur visuel mot à mot + historique (dissociation étape 1) ---
php tests/test_editor.php > /tmp/test_editor.out 2>&1
check "éditeur : tests unitaires aller-retour" "0 échoués" "$(cat /tmp/test_editor.out)"
php tests/test_diagram.php > /tmp/test_diagram.out 2>&1
check "diagrammes : barrés déduits et identité JS/serveur" "0 échoués" "$(cat /tmp/test_diagram.out)"
EDIT_UUID=66666666-6666-4666-8666-666666666666
api_create_song "{\"uuid\":\"$EDIT_UUID\",\"title\":\"Morceau Editable\",\"author\":\"Laurent\",\"song_key\":\"G\",\"capo\":2,\"tempo\":96,\"lyrics\":\"## Intro\\n[Em7] [G] | [C]\\n[G]Le vent [C]souffle re[D]tourne\\nFin sans accord\",\"tablature\":\"e|--3--|\",\"owner_member_id\":3,\"visibility\":\"public\"}" > /dev/null
# Droits : propriétaire et admin oui, autre membre non (publique)
check "éditeur : bouton visible propriétaire" "/songs/$EDIT_UUID/edit" \
  "$(curl -s -b $JAR2 $BASE/songs/$EDIT_UUID)"
check_absent "éditeur : bouton absent autre membre" "/songs/$EDIT_UUID/edit" \
  "$(curl -s -b $JAR3 $BASE/songs/$EDIT_UUID)"
check "éditeur : page propriétaire" "Accords, mot à mot" \
  "$(curl -s -b $JAR2 $BASE/songs/$EDIT_UUID/edit)"
check "éditeur : page admin" "Accords, mot à mot" \
  "$(curl -s -b $JAR $BASE/songs/$EDIT_UUID/edit)"
check "éditeur : autre membre refusé" "Édition réservée au propriétaire" \
  "$(curl -s -b $JAR3 $BASE/songs/$EDIT_UUID/edit)"
check "éditeur : historique autre membre refusé" "Historique réservé au propriétaire" \
  "$(curl -s -b $JAR3 $BASE/songs/$EDIT_UUID/versions)"
check "éditeur : palette accords du morceau" 'data-palette="Em7"' \
  "$(curl -s -b $JAR2 $BASE/songs/$EDIT_UUID/edit)"
EDIT_PAGE=$(curl -s -b $JAR2 $BASE/songs/$EDIT_UUID/edit)
check "sélecteur accords : masqué sans sélection" 'id="edit-palette-bar" hidden' "$EDIT_PAGE"
check "sélecteur accords : croix haut droite" 'id="edit-palette-close"' "$EDIT_PAGE"
check "sélecteur accords : croix désélectionne" 'Désélectionner le mot et fermer' "$EDIT_PAGE"
check "sélecteur accords : affiché à la sélection" 'paletteBar.hidden=false' "$EDIT_PAGE"
check "sélecteur accords : Échap ferme" 'ev.key!=="Escape"' "$EDIT_PAGE"
check "éditeur : section non éditable affichée" '<div class="section">Intro</div>' \
  "$(curl -s -b $JAR2 $BASE/songs/$EDIT_UUID/edit)"
# Privée : propriétaire oui, autre membre introuvable
check "éditeur : privée du propriétaire" "Accords, mot à mot" \
  "$(curl -s -b $JAR2 $BASE/songs/$PRIV_UUID/edit)"
check "éditeur : privée d'autrui introuvable" "Partition introuvable" \
  "$(curl -s -b $JAR3 $BASE/songs/$PRIV_UUID/edit)"
# Enregistrement sans modification : contenu strictement identique, pas de version
EDIT_LYRICS() { EDIT_UUID=$EDIT_UUID php -r '$p=require "tests/base_test.php"; $st=$p->prepare("SELECT lyrics FROM partitions_songs WHERE uuid=?"); $st->execute([getenv("EDIT_UUID")]); echo $st->fetchColumn();'; }
EDIT_VERSIONS() { EDIT_UUID=$EDIT_UUID php -r '$p=require "tests/base_test.php"; $st=$p->prepare("SELECT COUNT(*) FROM partitions_song_versions WHERE song_uuid=?"); $st->execute([getenv("EDIT_UUID")]); echo $st->fetchColumn();'; }
TOKEN=$(csrf $JAR2 /songs/$EDIT_UUID/edit)
curl -s -b $JAR2 -o /dev/null -d "csrf=$TOKEN&title=Morceau Editable&author=Laurent&song_key=G&capo=2&tempo=96&duration=&video_url=&tablature=e|--3--|" \
  -d "chords[0]=Em7&chords[1]=G&chords[2]=C&chords[3]=G&chords[4]=&chords[5]=C&chords[6]=&chords[7]=D&chords[8]=&chords[9]=&chords[10]=" \
  $BASE/songs/$EDIT_UUID/edit
check "éditeur : aller-retour sans perte" "[G]Le vent [C]souffle re[D]tourne" "$(EDIT_LYRICS)"
check "éditeur : sans changement, aucune version" "0" "$(EDIT_VERSIONS)"
# Placement (vent->Am), retrait (souffle), ligne d'accords (G->A7), champs
TOKEN=$(csrf $JAR2 /songs/$EDIT_UUID/edit)
curl -s -b $JAR2 -o /dev/null -d "csrf=$TOKEN&title=Morceau Editable&author=Laurent&song_key=G&capo=2&tempo=100&duration=3:45&video_url=https://example.fr/video&tablature=e|--3--|" \
  -d "chords[0]=Em7&chords[1]=A7&chords[2]=C&chords[3]=G&chords[4]=Am&chords[5]=&chords[6]=&chords[7]=D&chords[8]=&chords[9]=&chords[10]=" \
  $BASE/songs/$EDIT_UUID/edit
check "éditeur : placement/retrait/ligne d'accords exacts" \
  "$(printf '## Intro\n[Em7] [A7] | [C]\n[G]Le [Am]vent souffle re[D]tourne\nFin sans accord')" \
  "$(EDIT_LYRICS)"
check "éditeur : version d'avant conservée" "1" "$(EDIT_VERSIONS)"
FICHE_EDIT=$(curl -s -b $JAR2 $BASE/songs/$EDIT_UUID)
check "éditeur : tempo enregistré" "100 bpm" "$FICHE_EDIT"
check "éditeur : durée enregistrée" "Durée 3:45" "$FICHE_EDIT"
# Accord invalide refusé, rien écrit ; CSRF refusé
TOKEN=$(csrf $JAR2 /songs/$EDIT_UUID/edit)
check "éditeur : accord invalide refusé" "n’est pas reconnu" \
  "$(curl -s -b $JAR2 -d "csrf=$TOKEN&title=Morceau Editable" -d "chords[3]=Zz9" $BASE/songs/$EDIT_UUID/edit)"
check "éditeur : invalide sans écriture" "[G]Le [Am]vent" "$(EDIT_LYRICS)"
check "éditeur : sans CSRF refusé" "Jeton CSRF invalide" \
  "$(curl -s -b $JAR2 -d "title=Hack" $BASE/songs/$EDIT_UUID/edit)"
# Historique : liste, consultation, restauration (contenu actuel conservé)
check "historique : liste propriétaire" "contenu d’avant" \
  "$(curl -s -b $JAR2 $BASE/songs/$EDIT_UUID/versions)"
VER_ID=$(EDIT_UUID=$EDIT_UUID php -r '$p=require "tests/base_test.php"; $st=$p->prepare("SELECT MIN(id) FROM partitions_song_versions WHERE song_uuid=?"); $st->execute([getenv("EDIT_UUID")]); echo $st->fetchColumn();')
check "historique : consultation version" "Restaurer cette version" \
  "$(curl -s -b $JAR2 $BASE/songs/$EDIT_UUID/versions/$VER_ID)"
TOKEN=$(csrf $JAR2 /songs/$EDIT_UUID/versions)
curl -s -b $JAR2 -o /dev/null -d "csrf=$TOKEN" $BASE/songs/$EDIT_UUID/versions/$VER_ID/restore
check "historique : restauration exacte" \
  "$(printf '## Intro\n[Em7] [G] | [C]\n[G]Le vent [C]souffle re[D]tourne\nFin sans accord')" \
  "$(EDIT_LYRICS)"
check "historique : contenu remplacé conservé" "2" "$(EDIT_VERSIONS)"
# Impersonation : le musicien propriétaire édite la sienne
TOKEN=$(csrf $JAR /admin/members/2)
curl -s -b $JAR -c $JAR -o /dev/null -d "csrf=$TOKEN" $BASE/admin/members/2/impersonate
check "éditeur : impersonation propriétaire" "Accords, mot à mot" \
  "$(curl -s -b $JAR $BASE/songs/$GERARD_UUID/edit)"
check "éditeur : impersonation non-propriétaire refusé" "Édition réservée au propriétaire" \
  "$(curl -s -b $JAR $BASE/songs/$EDIT_UUID/edit)"
TOKEN=$(csrf $JAR /songs)
curl -s -b $JAR -c $JAR -o /dev/null -d "csrf=$TOKEN" $BASE/logout

# --- Republication unitaire du nouvel espace de traitement (dissociation) ---
check "API fiche complète : sans jeton refusée" "jeton invalide" \
  "$(curl -s $BASE/api/sync/songs/$EDIT_UUID)"
SONG_API=$(curl -s -H 'X-Sync-Token: jeton-de-test-local' $BASE/api/sync/songs/$EDIT_UUID)
check "API fiche complète : paroles du site" '[G]Le vent [C]souffle re[D]tourne' "$SONG_API"
check "API fiche complète : propriétaire et visibilité" '"owner_member_id":3' "$SONG_API"
check "API fiche complète : révision présente" '"revision":"' "$SONG_API"
check "API fiche complète : introuvable" "partition introuvable" \
  "$(curl -s -H 'X-Sync-Token: jeton-de-test-local' $BASE/api/sync/songs/99999999-9999-4999-8999-999999999999)"
# Création unitaire (nouvelle fiche / garder les deux) : privée au déposant, fichier joint
NEW_UUID=77777777-7777-4777-8777-777777777777
PDF_B64=$(printf '%%PDF-1.4 depot test' | base64 -w0)
CREATE_BODY="{\"mode\":\"create\",\"uuid\":\"$NEW_UUID\",\"deposit_id\":42,\"title\":\"Depot Nouveau\",\"author\":\"Laurent\",\"song_key\":\"D\",\"tempo\":90,\"lyrics\":\"[D]Nouveau [A]morceau\",\"duration_seconds\":187,\"owner_member_id\":3,\"visibility\":\"private\",\"files\":[{\"filename\":\"depot.pdf\",\"content_base64\":\"$PDF_B64\"}]}"
check "republication create : créée" '"action":"created"' \
  "$(curl -s -H 'X-Sync-Token: jeton-de-test-local' -H 'Content-Type: application/json' -d "$CREATE_BODY" $BASE/api/sync/republish)"
check "republication create : privée au propriétaire" '"visibility":"private"' \
  "$(curl -s -H 'X-Sync-Token: jeton-de-test-local' $BASE/api/sync/songs/$NEW_UUID)"
check "republication create : durée et fichier" '"duration_seconds":187' \
  "$(curl -s -H 'X-Sync-Token: jeton-de-test-local' $BASE/api/sync/songs/$NEW_UUID)"
check "republication create : rejeu idempotent" '"action":"unchanged"' \
  "$(curl -s -H 'X-Sync-Token: jeton-de-test-local' -H 'Content-Type: application/json' -d "$CREATE_BODY" $BASE/api/sync/republish)"
check "republication create : UUID présent différent = conflit" "uuid déjà présent" \
  "$(curl -s -H 'X-Sync-Token: jeton-de-test-local' -H 'Content-Type: application/json' \
     -d "{\"mode\":\"create\",\"uuid\":\"$NEW_UUID\",\"title\":\"Autre\",\"lyrics\":\"[G]x\",\"owner_member_id\":3,\"visibility\":\"private\"}" \
     $BASE/api/sync/republish)"
check "republication : fichier invalide refusé sans création" "seuls les fichiers PDF et DOCX" \
  "$(curl -s -H 'X-Sync-Token: jeton-de-test-local' -H 'Content-Type: application/json' \
     -d "{\"mode\":\"create\",\"uuid\":\"88888888-8888-4888-8888-888888888888\",\"title\":\"Invalide\",\"lyrics\":\"[G]x\",\"files\":[{\"filename\":\"x.txt\",\"content_base64\":\"$PDF_B64\"}]}" \
     $BASE/api/sync/republish)"
# Remplacement ciblé : annotations et set posés avant, identité conservée
TOKEN=$(csrf $JAR /songs/$EDIT_UUID)
curl -s -b $JAR -o /dev/null -d "csrf=$TOKEN&duration=3:45&comments=Annotation a conserver&added_year=2026" $BASE/songs/$EDIT_UUID/annotations
TOKEN=$(csrf $JAR /sets/1)
curl -s -b $JAR -o /dev/null -d "csrf=$TOKEN&song_uuid=$EDIT_UUID&part_id=1" $BASE/sets/1/items
EDIT_REV=$(curl -s -H 'X-Sync-Token: jeton-de-test-local' $BASE/api/sync/songs/$EDIT_UUID | grep -o '"revision":"[a-f0-9]*"' | head -1 | cut -d'"' -f4)
EDIT_VER_BEFORE=$(EDIT_VERSIONS)
REPLACE_BODY="{\"mode\":\"replace\",\"target_uuid\":\"$EDIT_UUID\",\"expected_revision\":\"$EDIT_REV\",\"deposit_id\":43,\"title\":\"Morceau Editable\",\"author\":\"Laurent\",\"song_key\":\"G\",\"capo\":2,\"tempo\":104,\"lyrics\":\"[G]Version [D]deposee\",\"owner_member_id\":2,\"visibility\":\"private\"}"
check "republication replace : remplacée" '"action":"replaced"' \
  "$(curl -s -H 'X-Sync-Token: jeton-de-test-local' -H 'Content-Type: application/json' -d "$REPLACE_BODY" $BASE/api/sync/republish)"
SONG_API=$(curl -s -H 'X-Sync-Token: jeton-de-test-local' $BASE/api/sync/songs/$EDIT_UUID)
check "republication replace : nouveau contenu" '[G]Version [D]deposee' "$SONG_API"
check "republication replace : propriétaire d'origine conservé" '"owner_member_id":3' "$SONG_API"
check "republication replace : visibilité actuelle conservée" '"visibility":"public"' "$SONG_API"
check "republication replace : durée annotation conservée" '"duration_seconds":225' "$SONG_API"
check "republication replace : commentaire annotation conservé" "Annotation a conserver" \
  "$(EDIT_UUID=$EDIT_UUID php -r '$p=require "tests/base_test.php"; $st=$p->prepare("SELECT comments FROM partitions_song_group WHERE song_uuid=?"); $st->execute([getenv("EDIT_UUID")]); echo $st->fetchColumn();')"
check "republication replace : présence set conservée" "1" \
  "$(EDIT_UUID=$EDIT_UUID php -r '$p=require "tests/base_test.php"; $st=$p->prepare("SELECT COUNT(*) FROM partitions_set_items WHERE song_uuid=?"); $st->execute([getenv("EDIT_UUID")]); echo $st->fetchColumn();')"
check "republication replace : version d'avant historisée" "$((EDIT_VER_BEFORE + 1))" "$(EDIT_VERSIONS)"
check "republication replace : rejeu idempotent malgré révision périmée" '"action":"unchanged"' \
  "$(curl -s -H 'X-Sync-Token: jeton-de-test-local' -H 'Content-Type: application/json' -d "$REPLACE_BODY" $BASE/api/sync/republish)"
check "republication replace : révision périmée = 409 sans écrasement" "a changé sur le site depuis la relecture" \
  "$(curl -s -H 'X-Sync-Token: jeton-de-test-local' -H 'Content-Type: application/json' \
     -d "{\"mode\":\"replace\",\"target_uuid\":\"$EDIT_UUID\",\"expected_revision\":\"$EDIT_REV\",\"title\":\"Morceau Editable\",\"lyrics\":\"[G]Ecrasement refuse\"}" \
     $BASE/api/sync/republish)"
check "republication replace : contenu intact après 409" '[G]Version [D]deposee' \
  "$(curl -s -H 'X-Sync-Token: jeton-de-test-local' $BASE/api/sync/songs/$EDIT_UUID)"

# Normalisation du décodeur à la republication (v44) : suites collées
# du contenu entrant séparées avant écriture, rejeu idempotent, journal.
GLUE_UUID=bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb
GLUE_BODY="{\"mode\":\"create\",\"uuid\":\"$GLUE_UUID\",\"deposit_id\":44,\"title\":\"Depot Colle\",\"lyrics\":\"## Intro\n[Em7] | [C G] |\n[G]Hey [C] [G]go? [G Em]girl [C Zz]exotique\",\"owner_member_id\":3,\"visibility\":\"private\"}"
GLUE_RESP="$(curl -s -H 'X-Sync-Token: jeton-de-test-local' -H 'Content-Type: application/json' -d "$GLUE_BODY" $BASE/api/sync/republish)"
check "normalisation republication : créée" '"action":"created"' "$GLUE_RESP"
check "normalisation republication : suites rapportées" '"C G":{"parts":["C","G"],"occurrences":2}' "$GLUE_RESP"
SONG_API=$(curl -s -H 'X-Sync-Token: jeton-de-test-local' $BASE/api/sync/songs/$GLUE_UUID)
check "normalisation republication : crochets adjacents stockés" '[C][G]go? [G][Em]girl' "$SONG_API"
check "normalisation republication : ligne d'accords et exotique" '[Em7] | [C][G] |' "$SONG_API"
check "normalisation republication : exotique non séparable intact" '[C Zz]exotique' "$SONG_API"
check "normalisation republication : rejeu du payload collé idempotent" '"action":"unchanged"' \
  "$(curl -s -H 'X-Sync-Token: jeton-de-test-local' -H 'Content-Type: application/json' -d "$GLUE_BODY" $BASE/api/sync/republish)"
check "normalisation republication : journalisée" 'normalized_chord_sequences' \
  "$(php -r '$p=require "tests/base_test.php"; echo $p->query("SELECT detail FROM partitions_journal WHERE action='\''song.republish_create'\'' ORDER BY id DESC LIMIT 1")->fetchColumn();')"
GLUE_REV=$(curl -s -H 'X-Sync-Token: jeton-de-test-local' $BASE/api/sync/songs/$GLUE_UUID | php -r '$s=json_decode(stream_get_contents(STDIN),true); echo $s["song"]["revision"];')
check "normalisation republication : replace collé normalisé" '"action":"replaced"' \
  "$(curl -s -H 'X-Sync-Token: jeton-de-test-local' -H 'Content-Type: application/json' \
     -d "{\"mode\":\"replace\",\"target_uuid\":\"$GLUE_UUID\",\"expected_revision\":\"$GLUE_REV\",\"title\":\"Depot Colle\",\"lyrics\":\"[D] [A]mot\"}" \
     $BASE/api/sync/republish)"
check "normalisation republication : replace stocké séparé" '[D][A]mot' \
  "$(curl -s -H 'X-Sync-Token: jeton-de-test-local' $BASE/api/sync/songs/$GLUE_UUID)"


# --- Éditeur visuel d'accord : crayon, portées, priorité, historique ---
FICHE_OWNER=$(curl -s -b $JAR2 $BASE/songs/$EDIT_UUID)
check_absent "accord visuel : pas de crayon en lecture de la fiche" 'chord-pencil' "$FICHE_OWNER"
check_absent "accord visuel : pas de manche en lecture de la fiche" 'id="chord-board"' "$FICHE_OWNER"
EDIT_OWNER=$(curl -s -b $JAR2 $BASE/songs/$EDIT_UUID/edit)
check "accord visuel : crayon en édition propriétaire" 'class="chord-pencil" data-chord="G"' "$EDIT_OWNER"
check "accord visuel : manche interactif en édition" 'id="chord-board"' "$EDIT_OWNER"
check "accord visuel : portée partagée désactivée non-admin" 'value="shared" disabled' "$EDIT_OWNER"
check "accord visuel : enregistrement sans quitter l'édition" 'X-Requested-With' "$EDIT_OWNER"
check "accord visuel : modifications en cours conservées annoncées" 'modifications de la partition en cours sont conservées' "$EDIT_OWNER"
check_absent "cadre accords édition : pas de cadre Diagrammes" 'Diagrammes des accords' "$EDIT_OWNER"
check_absent "cadre accords édition : pas d'explication du crayon" 'Le crayon sur un diagramme ouvre' "$EDIT_OWNER"
check "cadre accords édition : cadre unique dépliable" 'details class="chords-box chords-box-editor"' "$EDIT_OWNER"
check "cadre accords édition : tuile ajouter" 'id="chord-add"' "$EDIT_OWNER"
check "cadre accords édition : libellé ajouter" 'Ajouter un accord' "$EDIT_OWNER"
check_before "cadre accords édition : crayon sous le code texte" '<span class="chord-fingering">320003</span>' 'class="chord-pencil" data-chord="G"' "$EDIT_OWNER"
# Diagrammes resynchronisés en arrière-plan (séparation, création,
# renommage) : même géométrie que le serveur, sinon points fusionnés.
check "diagramme JS : même viewBox que le serveur" 'viewBox="0 0 54 66"' "$EDIT_OWNER"
check "diagramme JS : même rayon de point que le serveur" 'r="3.4" fill="#8a3b00"' "$EDIT_OWNER"
check_absent "diagramme JS : pas de rayon disproportionné" 'r="6.5"' "$EDIT_OWNER"
check "palette définie : accord des paroles G" 'data-palette="G"' "$EDIT_OWNER"
check "palette définie : accord des paroles D" 'data-palette="D"' "$EDIT_OWNER"
check_absent "palette définie : pas de générique F" 'data-palette="F"' "$EDIT_OWNER"
check_absent "palette définie : pas de générique Am" 'data-palette="Am"' "$EDIT_OWNER"
check_absent "palette définie : pas de générique Cadd9" 'data-palette="Cadd9"' "$EDIT_OWNER"
check_absent "palette définie : pas de champ libre" 'id="edit-custom"' "$EDIT_OWNER"
check_absent "accord visuel : édition refusée autre membre" 'chord-pencil' \
  "$(curl -s -b $JAR3 $BASE/songs/$EDIT_UUID/edit)"
check_absent "accord visuel : pas de crayon en mode Jouer" 'chord-pencil' \
  "$(curl -s -b $JAR2 $BASE/songs/$EDIT_UUID/play)"
check "accord visuel : partagée possible admin en édition" 'value="shared">' \
  "$(curl -s -b $JAR $BASE/songs/$EDIT_UUID/edit)"
check_absent "accord visuel : pas de crayon en transposition" 'chord-pencil' \
  "$(curl -s -b $JAR2 "$BASE/songs/$EDIT_UUID?transpose=2")"
# Enregistrement en arrière-plan depuis l'édition : réponse JSON, pas de navigation
TOKEN=$(csrf $JAR2 /songs/$EDIT_UUID/edit)
check "accord visuel : enregistrement JSON sans navigation" '"ok":true' \
  "$(curl -s -b $JAR2 -H 'X-Requested-With: fetch' -H 'Accept: application/json' -d "csrf=$TOKEN&original_name=G&name=G&fingering=320003&base_fret=1&scope=song" $BASE/songs/$EDIT_UUID/chord-fingering)"
EDIT_VER_BEFORE=$(EDIT_VERSIONS)
TOKEN=$(csrf $JAR2 /songs/$EDIT_UUID)
curl -s -b $JAR2 -o /dev/null -d "csrf=$TOKEN&original_name=G&name=G&fingering=320033&base_fret=1&scope=song" \
  $BASE/songs/$EDIT_UUID/chord-fingering
FICHE_OWNER=$(curl -s -b $JAR2 $BASE/songs/$EDIT_UUID)
check "accord visuel : doigté morceau affiché" 'doigté 320033' "$FICHE_OWNER"
check "accord visuel : badge portée morceau" 'doigté du morceau' "$FICHE_OWNER"
check "accord visuel : historique version créée" "$((EDIT_VER_BEFORE + 1))" "$(EDIT_VERSIONS)"
CHORD_VER_ID=$(EDIT_UUID=$EDIT_UUID php -r '$p=require "tests/base_test.php"; $st=$p->prepare("SELECT MAX(id) FROM partitions_song_versions WHERE song_uuid=?"); $st->execute([getenv("EDIT_UUID")]); echo $st->fetchColumn();')
check "accord visuel : doigté effectif en Jouer" 'doigté 320033' \
  "$(curl -s -b $JAR2 $BASE/songs/$EDIT_UUID/play)"
curl -s -b $JAR2 $BASE/songs/$EDIT_UUID/pdf -o /tmp/edit.pdf
check "accord visuel : doigté effectif en PDF" 'G 320033' "$(strings /tmp/edit.pdf)"
# Partagée par l'admin : priorité morceau sur cette fiche, partagée ailleurs
TOKEN=$(csrf $JAR /songs/$EDIT_UUID)
curl -s -b $JAR -o /dev/null -d "csrf=$TOKEN&original_name=G&name=G&fingering=3x0003&base_fret=1&scope=shared" \
  $BASE/songs/$EDIT_UUID/chord-fingering
check "accord visuel : priorité morceau sur partagée" 'doigté 320033' \
  "$(curl -s -b $JAR2 $BASE/songs/$EDIT_UUID)"
FICHE_TULSA=$(curl -s -b $JAR $BASE/songs/$UUID)
check "accord visuel : partagée sur autre morceau" 'doigté 3x0003' "$FICHE_TULSA"
check "accord visuel : badge bibliothèque partagée" 'bibliothèque partagée' "$FICHE_TULSA"
# Non-admin : partagée refusée, rien écrit
TOKEN=$(csrf $JAR2 /songs/$EDIT_UUID)
curl -s -b $JAR2 -o /dev/null -d "csrf=$TOKEN&original_name=D&name=D&fingering=xx0233&base_fret=1&scope=shared" \
  $BASE/songs/$EDIT_UUID/chord-fingering
check "accord visuel : partagée refusée non-admin" 'réservée à l’administrateur' \
  "$(curl -s -b $JAR2 $BASE/songs/$EDIT_UUID)"
check "accord visuel : partagée non écrite" "0" \
  "$(php -r '$p=require "tests/base_test.php"; echo $p->query("SELECT COUNT(*) FROM partitions_shared_chord_fingerings WHERE chord_name='\''D'\''")->fetchColumn();')"
# Autre membre : enregistrement refusé ; sans CSRF refusé ; doigté invalide refusé
TOKEN=$(csrf $JAR3 /songs/$EDIT_UUID)
check "accord visuel : autre membre refusé" 'Édition réservée au propriétaire' \
  "$(curl -s -b $JAR3 -d "csrf=$TOKEN&original_name=G&name=G&fingering=320003&base_fret=1&scope=song" $BASE/songs/$EDIT_UUID/chord-fingering)"
check "accord visuel : sans CSRF refusé" 'Jeton CSRF invalide' \
  "$(curl -s -b $JAR2 -d "original_name=G&name=G&fingering=320003&base_fret=1&scope=song" $BASE/songs/$EDIT_UUID/chord-fingering)"
TOKEN=$(csrf $JAR2 /songs/$EDIT_UUID)
curl -s -b $JAR2 -o /dev/null -d "csrf=$TOKEN&original_name=G&name=G&fingering=xxxxxx&base_fret=1&scope=song" \
  $BASE/songs/$EDIT_UUID/chord-fingering
check "accord visuel : aucune corde jouée refusée" 'Doigté invalide' \
  "$(curl -s -b $JAR2 $BASE/songs/$EDIT_UUID)"
# Accord inconnu complété (Gadd11 sans doigté standard, propriétaire)
UNKNOWN_UUID=99999999-9999-4999-8999-999999999999
api_create_song "{\"uuid\":\"$UNKNOWN_UUID\",\"title\":\"Accord Inconnu\",\"author\":\"Laurent\",\"lyrics\":\"[Gadd11]mystere [G]connu\",\"owner_member_id\":3,\"visibility\":\"public\"}" > /dev/null
check "accord visuel : inconnu à compléter avant" 'doigté à compléter' \
  "$(curl -s -b $JAR2 $BASE/songs/$UNKNOWN_UUID)"
TOKEN=$(csrf $JAR2 /songs/$UNKNOWN_UUID)
curl -s -b $JAR2 -o /dev/null -d "csrf=$TOKEN&original_name=Gadd11&name=Gadd11&fingering=320010&base_fret=1&scope=song" \
  $BASE/songs/$UNKNOWN_UUID/chord-fingering
check "accord visuel : inconnu complété" 'doigté 320010' "$(curl -s -b $JAR2 $BASE/songs/$UNKNOWN_UUID)"
check_absent "accord visuel : plus de à compléter" 'doigté à compléter' \
  "$(curl -s -b $JAR2 $BASE/songs/$UNKNOWN_UUID)"
# Renommage : sans case refusé, avec case paroles renommées
TOKEN=$(csrf $JAR2 /songs/$EDIT_UUID)
curl -s -b $JAR2 -o /dev/null -d "csrf=$TOKEN&original_name=D&name=Dsus4&fingering=xx0233&base_fret=1&scope=song" \
  $BASE/songs/$EDIT_UUID/chord-fingering
check "accord visuel : renommage sans choix explicite refusé" 'sans renommer les paroles' \
  "$(curl -s -b $JAR2 $BASE/songs/$EDIT_UUID)"
TOKEN=$(csrf $JAR2 /songs/$EDIT_UUID)
curl -s -b $JAR2 -o /dev/null -d "csrf=$TOKEN&original_name=D&name=Dsus4&fingering=xx0233&base_fret=1&scope=song&rename_lyrics=1" \
  $BASE/songs/$EDIT_UUID/chord-fingering
check "accord visuel : renommage explicite appliqué" '[Dsus4]deposee' "$(EDIT_LYRICS)"
# Restauration de la version d'avant le doigté : doigtés du morceau restaurés
TOKEN=$(csrf $JAR2 /songs/$EDIT_UUID/versions)
curl -s -b $JAR2 -o /dev/null -d "csrf=$TOKEN" $BASE/songs/$EDIT_UUID/versions/$CHORD_VER_ID/restore
check "accord visuel : restauration remet le doigté d'avant" 'doigté 320003' \
  "$(curl -s -b $JAR2 $BASE/songs/$EDIT_UUID)"
check "accord visuel : restauration paroles d'avant" '[G]Version [D]deposee' "$(EDIT_LYRICS)"
# Création depuis la tuile + : accord défini du morceau, grille et palette
EDIT_VER_BEFORE=$(EDIT_VERSIONS)
TOKEN=$(csrf $JAR2 /songs/$EDIT_UUID/edit)
check "création accord : réponse JSON créée" '"created":true' \
  "$(curl -s -b $JAR2 -H 'X-Requested-With: fetch' -H 'Accept: application/json' -d "csrf=$TOKEN&original_name=&name=F%23m7&fingering=242222&base_fret=2&scope=song" $BASE/songs/$EDIT_UUID/chord-fingering)"
check "création accord : historique version créée" "$((EDIT_VER_BEFORE + 1))" "$(EDIT_VERSIONS)"
EDIT_OWNER=$(curl -s -b $JAR2 $BASE/songs/$EDIT_UUID/edit)
check "création accord : tuile dans la grille" 'data-chord-card="F#m7"' "$EDIT_OWNER"
check "création accord : ajouté à la palette" 'data-palette="F#m7"' "$EDIT_OWNER"
check "création accord : pas encore placé hors compteur" 'id="chords-count">2</span>' "$EDIT_OWNER"
check "création accord : section définis non placés" 'Définis, pas encore placés' "$EDIT_OWNER"
check "création accord : badge pas encore placé" 'pas encore placé' "$EDIT_OWNER"
check_absent "création accord : absent de la fiche en lecture" 'F#m7' \
  "$(curl -s -b $JAR2 $BASE/songs/$EDIT_UUID)"
# Placé sur un mot, le défini rejoint les accords du morceau et le compteur
TOKEN=$(csrf $JAR2 /songs/$EDIT_UUID/edit)
curl -s -b $JAR2 -o /dev/null -d "csrf=$TOKEN&title=Morceau Editable&author=Laurent&song_key=G&capo=2&tempo=104&duration=3:45&video_url=&tablature=e|--3--|" \
  -d "chords[0]=G&chords[1]=D%7CF%23m7" $BASE/songs/$EDIT_UUID/edit
EDIT_OWNER=$(curl -s -b $JAR2 $BASE/songs/$EDIT_UUID/edit)
check "défini placé : compté accord du morceau" 'id="chords-count">3</span>' "$EDIT_OWNER"
check "défini placé : présent en lecture" 'data-chord-card="F#m7"' \
  "$(curl -s -b $JAR2 $BASE/songs/$EDIT_UUID)"
TOKEN=$(csrf $JAR2 /songs/$EDIT_UUID/edit)
check "création accord : doublon refusé" 'est déjà défini' \
  "$(curl -s -b $JAR2 -H 'X-Requested-With: fetch' -H 'Accept: application/json' -d "csrf=$TOKEN&original_name=&name=F%23m7&fingering=242222&base_fret=2&scope=song" $BASE/songs/$EDIT_UUID/chord-fingering)"
TOKEN=$(csrf $JAR2 /songs/$EDIT_UUID/edit)
check "création accord : partagée refusée non-admin" 'réservée à l’administrateur' \
  "$(curl -s -b $JAR2 -H 'X-Requested-With: fetch' -H 'Accept: application/json' -d "csrf=$TOKEN&original_name=&name=C%23m7&fingering=x46454&base_fret=4&scope=shared" $BASE/songs/$EDIT_UUID/chord-fingering)"
TOKEN=$(csrf $JAR /songs/$EDIT_UUID/edit)
check "création accord : partagée créée par admin" '"created":true' \
  "$(curl -s -b $JAR -H 'X-Requested-With: fetch' -H 'Accept: application/json' -d "csrf=$TOKEN&original_name=&name=C%23m7&fingering=x46454&base_fret=4&scope=shared" $BASE/songs/$EDIT_UUID/chord-fingering)"
UNKNOWN_EDIT=$(curl -s -b $JAR $BASE/songs/$UNKNOWN_UUID/edit)
check "création accord : partagée proposée dans une autre édition" 'data-palette="C#m7"' "$UNKNOWN_EDIT"
check "défini non placé : partagée tuile éditable hors compteur" 'data-chord-card="C#m7"' "$UNKNOWN_EDIT"
check "défini non placé : compteur du morceau inchangé" 'id="chords-count">2</span>' "$UNKNOWN_EDIT"
# Impersonation : propriétaire édite la sienne, partagée toujours interdite
TOKEN=$(csrf $JAR /admin/members/2/edit)
curl -s -b $JAR -c $JAR -o /dev/null -d "csrf=$TOKEN" $BASE/admin/members/2/impersonate
check_absent "accord visuel : impersonation pas de crayon en lecture" 'chord-pencil' \
  "$(curl -s -b $JAR $BASE/songs/$GERARD_UUID)"
check "accord visuel : impersonation crayon en édition propriétaire" 'class="chord-pencil" data-chord="G"' \
  "$(curl -s -b $JAR $BASE/songs/$GERARD_UUID/edit)"
check "accord visuel : impersonation partagée désactivée" 'value="shared" disabled' \
  "$(curl -s -b $JAR $BASE/songs/$GERARD_UUID/edit)"
TOKEN=$(csrf $JAR /songs/$GERARD_UUID)
curl -s -b $JAR -o /dev/null -d "csrf=$TOKEN&original_name=G&name=G&fingering=320003&base_fret=1&scope=song" \
  $BASE/songs/$GERARD_UUID/chord-fingering
check "accord visuel : impersonation enregistrement morceau" 'doigté du morceau' \
  "$(curl -s -b $JAR $BASE/songs/$GERARD_UUID)"
TOKEN=$(csrf $JAR /songs)
curl -s -b $JAR -c $JAR -o /dev/null -d "csrf=$TOKEN" $BASE/logout

# --- Séparation d'accords collés depuis la tuile en édition (option 1) ---
SPLIT_UUID=aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa
seed_fixture_song "{\"uuid\":\"$SPLIT_UUID\",\"title\":\"Morceau Colle\",\"author\":\"Laurent\",\"song_key\":\"G\",\"lyrics\":\"## Couplet\n[G]Hey, where did we [C] [G]go? [C G]Days [G Em]girl [C][G]deja [C G D]trois [C Zz]invalide\",\"owner_member_id\":3,\"visibility\":\"public\"}" > /dev/null
SPLIT_LYRICS() { SPLIT_UUID=$SPLIT_UUID php -r '$p=require "tests/base_test.php"; $st=$p->prepare("SELECT lyrics FROM partitions_songs WHERE uuid=?"); $st->execute([getenv("SPLIT_UUID")]); echo $st->fetchColumn();'; }
SPLIT_VERSIONS() { SPLIT_UUID=$SPLIT_UUID php -r '$p=require "tests/base_test.php"; $st=$p->prepare("SELECT COUNT(*) FROM partitions_song_versions WHERE song_uuid=?"); $st->execute([getenv("SPLIT_UUID")]); echo $st->fetchColumn();'; }
SPLIT_FICHE=$(curl -s -b $JAR2 $BASE/songs/$SPLIT_UUID)
check_absent "séparation : pas de bouton en lecture de la fiche" 'chord-split' "$SPLIT_FICHE"
check "alignement : compteur lecture accords individuels" 'id="chords-count">5</span>' "$SPLIT_FICHE"
check_absent "alignement : pas de tuile composite en lecture" 'data-chord-card="G Em"' "$SPLIT_FICHE"
check "alignement : Em individuel en lecture" 'data-chord-card="Em"' "$SPLIT_FICHE"
check_absent "alignement : pas de À corriger en lecture" 'À corriger' "$SPLIT_FICHE"
check "alignement : compteur Jouer identique" 'id="chords-count">5</span>' \
  "$(curl -s -b $JAR2 $BASE/songs/$SPLIT_UUID/play)"
curl -s -b $JAR2 $BASE/songs/$SPLIT_UUID/pdf -o /tmp/split.pdf
check "alignement : PDF accords individuels" 'Em 022000' "$(strings /tmp/split.pdf)"
check_absent "alignement : PDF ligne accords sans composite" 'G Em à compléter' "$(strings /tmp/split.pdf)"
SPLIT_EDIT=$(curl -s -b $JAR2 $BASE/songs/$SPLIT_UUID/edit)
check "séparation : bouton tuile C G en édition" 'class="chord-split" data-split="C G"' "$SPLIT_EDIT"
check "séparation : bouton tuile G Em en édition" 'data-split="G Em"' "$SPLIT_EDIT"
check "séparation : bouton trois parties" 'data-split="C G D"' "$SPLIT_EDIT"
check_absent "séparation : pas de bouton partie invalide" 'data-split="C Zz"' "$SPLIT_EDIT"
check "séparation : occurrences annoncées" 'data-occurrences="2"' "$SPLIT_EDIT"
check "séparation : avant annoncé" 'data-before="[C] [G]"' "$SPLIT_EDIT"
check "séparation : confirmation avant/après" 'Avant : ' "$SPLIT_EDIT"
# Non-régression v40 : après séparation en arrière-plan, l'affichage de
# l'éditeur B (ancres, sélection, palette) est resynchronisé sans
# rechargement, comme après renommage/création d'accord.
check "séparation : resync affichage éditeur présente" 'syncEditorSelectionDisplay' "$SPLIT_EDIT"
check "séparation : parties séparées exposées à la sélection" 'editorSplitChordParts' "$SPLIT_EDIT"
check "suite : aide clics dans l'ordre" "Chaque clic ajoute un accord à la suite" "$SPLIT_EDIT"
check "suite : recliquer le dernier retire" "Recliquer le dernier accord le retire" "$SPLIT_EDIT"
check "suite : retrait unitaire proposé" 'id="edit-sequence"' "$SPLIT_EDIT"
check "suite : ordre palette visible" 'palette-order' "$SPLIT_EDIT"
check "alignement : compteur édition = lecture" 'id="chords-count">5</span>' "$SPLIT_EDIT"
check "alignement : section À corriger en édition" 'À corriger' "$SPLIT_EDIT"
check "alignement : occurrences dans À corriger" '2 occurrences' "$SPLIT_EDIT"
check_absent "alignement : pas de tuile composite en édition" 'data-chord-card="C G"' "$SPLIT_EDIT"
check_absent "alignement : pas de tuile G Em en édition" 'data-chord-card="G Em"' "$SPLIT_EDIT"
check "alignement : Em individuel en édition" 'data-chord-card="Em"' "$SPLIT_EDIT"
check_absent "séparation : palette sans composite" 'data-palette="C G"' "$SPLIT_EDIT"
check_absent "séparation : palette sans G Em" 'data-palette="G Em"' "$SPLIT_EDIT"
check "séparation : palette Em distincte avant" 'data-palette="Em"' "$SPLIT_EDIT"
check_absent "séparation : autre membre sans bouton" 'chord-split' \
  "$(curl -s -b $JAR3 $BASE/songs/$SPLIT_UUID/edit)"
TOKEN=$(csrf $JAR3 /songs/$SPLIT_UUID)
check "séparation : autre membre refusé" 'Édition réservée au propriétaire' \
  "$(curl -s -b $JAR3 -d "csrf=$TOKEN&name=C%20G" $BASE/songs/$SPLIT_UUID/chord-split)"
check "séparation : sans CSRF refusé" 'Jeton CSRF invalide' \
  "$(curl -s -b $JAR2 -d "name=C%20G" $BASE/songs/$SPLIT_UUID/chord-split)"
TOKEN=$(csrf $JAR2 /songs/$SPLIT_UUID/edit)
check "séparation : partie invalide refusée" 'ne peut pas être séparé' \
  "$(curl -s -b $JAR2 -H 'X-Requested-With: fetch' -H 'Accept: application/json' -d "csrf=$TOKEN&name=C%20Zz" $BASE/songs/$SPLIT_UUID/chord-split)"
check "séparation : invalide sans écriture" '[C] [G]go?' "$(SPLIT_LYRICS)"
TOKEN=$(csrf $JAR2 /songs/$SPLIT_UUID/edit)
SPLIT_RESP=$(curl -s -b $JAR2 -H 'X-Requested-With: fetch' -H 'Accept: application/json' -d "csrf=$TOKEN&name=C%20G" $BASE/songs/$SPLIT_UUID/chord-split)
check "séparation : réponse JSON ok" '"ok":true' "$SPLIT_RESP"
check "séparation : deux occurrences" '"occurrences":2' "$SPLIT_RESP"
check "séparation : parties renvoyées" '"parts":["C","G"]' "$SPLIT_RESP"
check "séparation : doigtés standards retrouvés" '"fingering":"x32010"' "$SPLIT_RESP"
check "séparation : paroles exactes, positions inchangées" \
  "$(printf '## Couplet\n[G]Hey, where did we [C][G]go? [C][G]Days [G Em]girl [C][G]deja [C G D]trois [C Zz]invalide')" \
  "$(SPLIT_LYRICS)"
check "séparation : historique version créée" "1" "$(SPLIT_VERSIONS)"
SPLIT_EDIT=$(curl -s -b $JAR2 $BASE/songs/$SPLIT_UUID/edit)
check_absent "séparation : tuile collée disparue" 'data-chord-card="C G"' "$SPLIT_EDIT"
check_absent "séparation : palette collée disparue" 'data-palette="C G"' "$SPLIT_EDIT"
check "séparation : tuile C distincte" 'data-chord-card="C"' "$SPLIT_EDIT"
check "séparation : palette C distincte" 'data-palette="C"' "$SPLIT_EDIT"
check "séparation : palette G distincte" 'data-palette="G"' "$SPLIT_EDIT"
check "séparation : doigté C affiché" 'x32010' "$SPLIT_EDIT"
check "séparation : autre collé toujours proposé" 'data-split="G Em"' "$SPLIT_EDIT"
check "alignement : compteur inchangé après séparation" 'id="chords-count">5</span>' "$SPLIT_EDIT"
# Enregistrement de la partition sans changement après séparation :
# l'ancre séparée ne doit pas être réécrite ni perdre le second accord.
TOKEN=$(csrf $JAR2 /songs/$SPLIT_UUID/edit)
curl -s -b $JAR2 -o /dev/null -d "csrf=$TOKEN&title=Morceau Colle&author=Laurent&song_key=G&capo=&tempo=&duration=&video_url=" \
  -d "chords[0]=G&chords[1]=&chords[2]=&chords[3]=&chords[4]=C%7CG&chords[5]=C%7CG&chords[6]=G%20Em&chords[7]=C%7CG&chords[8]=C%20G%20D&chords[9]=C%20Zz" \
  $BASE/songs/$SPLIT_UUID/edit
check "séparation : enregistrement sans changement préserve" '[C][G]go?' "$(SPLIT_LYRICS)"
check "séparation : sans changement, aucune version de plus" "1" "$(SPLIT_VERSIONS)"
# Plus de deux parties
TOKEN=$(csrf $JAR2 /songs/$SPLIT_UUID/edit)
check "séparation : trois parties séparées" '"occurrences":1' \
  "$(curl -s -b $JAR2 -H 'X-Requested-With: fetch' -H 'Accept: application/json' -d "csrf=$TOKEN&name=C%20G%20D" $BASE/songs/$SPLIT_UUID/chord-split)"
check "séparation : trois crochets collés" '[C][G][D]trois' "$(SPLIT_LYRICS)"
# Suite d'accords sur un mot (v41) : ajout dans l'ordre des clics,
# retrait d'un seul accord, ordre avec doublon non consécutif.
# Ancres : go=4 (C|G -> C|G|D), Days=5 (C|G -> C, retrait unitaire),
# girl=6 (G Em collé inchangé), deja=7 (C|G -> G|C|G), trois=8 inchangé.
TOKEN=$(csrf $JAR2 /songs/$SPLIT_UUID/edit)
curl -s -b $JAR2 -o /dev/null -d "csrf=$TOKEN&title=Morceau Colle&author=Laurent&song_key=G&capo=&tempo=&duration=&video_url=" \
  -d "chords[0]=G&chords[1]=&chords[2]=&chords[3]=&chords[4]=C%7CG%7CD&chords[5]=C&chords[6]=G%20Em&chords[7]=G%7CC%7CG&chords[8]=C%7CG%7CD&chords[9]=C%20Zz" \
  $BASE/songs/$SPLIT_UUID/edit
check "suite : trois accords ordre des clics persistés" '[C][G][D]go?' "$(SPLIT_LYRICS)"
check "suite : retrait unitaire persisté" '[C]Days' "$(SPLIT_LYRICS)"
check "suite : ordre et doublon non consécutif persistés" '[G][C][G]deja' "$(SPLIT_LYRICS)"
check "suite : historique version créée" "3" "$(SPLIT_VERSIONS)"
SPLIT_EDIT=$(curl -s -b $JAR2 $BASE/songs/$SPLIT_UUID/edit)
check "suite : valeur codée après rechargement" 'value="C|G|D"' "$SPLIT_EDIT"
check "suite : sélection accord actuel dans l'ordre" 'accord actuel : ' "$SPLIT_EDIT"
check "suite : chips retrait unitaire dans le script" 'data-remove-index' "$SPLIT_EDIT"
check "suite : tuiles distinctes après suite" 'data-chord-card="D"' "$SPLIT_EDIT"
# Restauration de la version d'avant la première séparation
SPLIT_VER_ID=$(SPLIT_UUID=$SPLIT_UUID php -r '$p=require "tests/base_test.php"; $st=$p->prepare("SELECT MIN(id) FROM partitions_song_versions WHERE song_uuid=?"); $st->execute([getenv("SPLIT_UUID")]); echo $st->fetchColumn();')
TOKEN=$(csrf $JAR2 /songs/$SPLIT_UUID/versions)
curl -s -b $JAR2 -o /dev/null -d "csrf=$TOKEN" $BASE/songs/$SPLIT_UUID/versions/$SPLIT_VER_ID/restore
check "séparation : restauration ramène le collé" '[C] [G]go?' "$(SPLIT_LYRICS)"
check "séparation : bouton de retour après restauration" 'data-split="C G"' \
  "$(curl -s -b $JAR2 $BASE/songs/$SPLIT_UUID/edit)"
# Impersonation : propriétaire sépare la sienne, pas celle d'autrui
seed_fixture_song "{\"uuid\":\"$GERARD_UUID\",\"title\":\"Secret Gerard\",\"lyrics\":\"[C] [G]mot\",\"visibility\":\"public\"}"
TOKEN=$(csrf $JAR /admin/members/2/edit)
curl -s -b $JAR -c $JAR -o /dev/null -d "csrf=$TOKEN" $BASE/admin/members/2/impersonate
check "séparation : impersonation bouton propriétaire" 'data-split="C G"' \
  "$(curl -s -b $JAR $BASE/songs/$GERARD_UUID/edit)"
TOKEN=$(csrf $JAR /songs/$SPLIT_UUID)
check "séparation : impersonation non-propriétaire refusé" 'Édition réservée au propriétaire' \
  "$(curl -s -b $JAR -d "csrf=$TOKEN&name=C%20G" $BASE/songs/$SPLIT_UUID/chord-split)"
TOKEN=$(csrf $JAR /songs/$GERARD_UUID/edit)
check "séparation : impersonation propriétaire sépare" '"ok":true' \
  "$(curl -s -b $JAR -H 'X-Requested-With: fetch' -H 'Accept: application/json' -d "csrf=$TOKEN&name=C%20G" $BASE/songs/$GERARD_UUID/chord-split)"
TOKEN=$(csrf $JAR /songs)
curl -s -b $JAR -c $JAR -o /dev/null -d "csrf=$TOKEN" $BASE/logout


# --- Création sans fichier + mise à jour par fichier (v53) ---
check "création : bouton liste partitions" 'Créer une partition sans fichier' "$(curl -s -b $JAR2 $BASE/songs)"
CREATEPAGE=$(curl -s -b $JAR2 $BASE/songs/new)
check "création : formulaire titre/auteur" 'Titre (obligatoire)' "$CREATEPAGE"
check "création : privée par défaut" 'value="private" checked' "$CREATEPAGE"
check "création : aide en hint" 'aria-label="Aide : Créer une partition sans fichier"' "$CREATEPAGE"
check "création : paroles optionnelles" 'Paroles (optionnel)' "$CREATEPAGE"
TOKEN=$(csrf $JAR2 /songs/new)
check "création : auteur obligatoire" 'Titre et auteur sont obligatoires' \
  "$(curl -s -b $JAR2 -d "csrf=$TOKEN&title=Sans Auteur&author=" $BASE/songs/new)"
TOKEN=$(csrf $JAR2 /songs/new)
curl -s -b $JAR2 -D /tmp/create.headers -o /dev/null \
  --data-urlencode "csrf=$TOKEN" --data-urlencode "title=Chanson Maison" \
  --data-urlencode "author=Laurent" -d "song_key=G&capo=2&tempo=100&duration=2:45&visibility=private" \
  --data-urlencode "lyrics=Premier mot ici
Deuxième ligne" $BASE/songs/new
NEW_UUID=$(grep -i '^Location:' /tmp/create.headers | sed 's#.*/songs/##;s#/edit.*##' | tr -d '\r')
check "création : redirection éditeur B" "/edit" "$(cat /tmp/create.headers)"
check "création : éditeur mots saisissables" 'Premier' "$(curl -s -b $JAR2 $BASE/songs/$NEW_UUID/edit)"
NEW_FICHE=$(curl -s -b $JAR2 $BASE/songs/$NEW_UUID)
check "création : fiche privée du créateur" 'Privée' "$NEW_FICHE"
check "création : durée enregistrée" 'Durée 2:45' "$NEW_FICHE"
check "création : bloc mise à jour fichier propriétaire" 'Mettre à jour depuis un fichier' "$NEW_FICHE"
check "création : bloc maj fermé par défaut" 'id="champs-maj-fichier" hidden' "$NEW_FICHE"
check "création : maj pas immédiate expliquée" 'aucun changement immédiat' "$NEW_FICHE"
check_absent "création : privée invisible autre membre liste" 'Chanson Maison' "$(curl -s -b $JAR3 $BASE/songs)"
check "création : privée autre membre 404" 'Partition introuvable' "$(curl -s -b $JAR3 $BASE/songs/$NEW_UUID)"
check "création : admin voit la privée" 'Chanson Maison' "$(curl -s -b $JAR $BASE/songs)"
check "création : propriétaire en base" '3-private' \
  "$(NEW_UUID=$NEW_UUID php -r '$p=require "tests/base_test.php"; $st=$p->prepare("SELECT owner_member_id, visibility FROM partitions_songs WHERE uuid=?"); $st->execute([getenv("NEW_UUID")]); echo implode("-", $st->fetch(PDO::FETCH_NUM));')"
# Doublon probable : avertissement non bloquant puis confirmation
TOKEN=$(csrf $JAR2 /songs/new)
DUPWARN=$(curl -s -b $JAR2 --data-urlencode "csrf=$TOKEN" --data-urlencode "title=Tulsa Time" \
  --data-urlencode "author=Quelquun" -d "visibility=private" $BASE/songs/new)
check "création doublon : avertissement" 'Une partition similaire existe déjà' "$DUPWARN"
check "création doublon : non bloquant" 'Créer quand même' "$DUPWARN"
TOKEN=$(csrf $JAR2 /songs/new)
curl -s -b $JAR2 -o /dev/null --data-urlencode "csrf=$TOKEN" --data-urlencode "title=Tulsa Time" \
  --data-urlencode "author=Quelquun" -d "visibility=private&confirm_similar=1" $BASE/songs/new
check "création doublon : créée après confirmation" '2' \
  "$(php -r '$p=require "tests/base_test.php"; echo $p->query("SELECT COUNT(*) FROM partitions_songs WHERE title='\''Tulsa Time'\'' AND deleted_at IS NULL")->fetchColumn();')"
# Impersonation : la fiche créée appartient au musicien navigué (Gérard, id 2)
TOKEN=$(csrf $JAR /admin/members/2/edit)
curl -s -b $JAR -c $JAR -o /dev/null -d "csrf=$TOKEN" $BASE/admin/members/2/impersonate
TOKEN=$(csrf $JAR /songs/new)
curl -s -b $JAR -o /dev/null --data-urlencode "csrf=$TOKEN" --data-urlencode "title=Fiche Gerard" \
  --data-urlencode "author=Gérard" -d "visibility=private" $BASE/songs/new
check "création impersonation : propriétaire musicien" '2' \
  "$(php -r '$p=require "tests/base_test.php"; echo $p->query("SELECT owner_member_id FROM partitions_songs WHERE title='\''Fiche Gerard'\''")->fetchColumn();')"
TOKEN=$(csrf $JAR /songs)
curl -s -b $JAR -c $JAR -o /dev/null -d "csrf=$TOKEN" $BASE/logout
# Mise à jour par fichier : dépôt déclaré, fiche inchangée, suivi Dépôts + API
TOKEN=$(csrf $JAR2 /songs/$NEW_UUID)
curl -s -b $JAR2 -o /dev/null -F "csrf=$TOKEN" -F "file=@/tmp/depot.pdf;type=application/pdf" \
  -F "comments=Nouvelle version" $BASE/songs/$NEW_UUID/update-deposit
check "maj fichier : suivi page Dépôts" 'Mise à jour de « Chanson Maison »' "$(curl -s -b $JAR2 $BASE/deposits)"
check "maj fichier : pas appliquée immédiatement" 'Premier' "$(curl -s -b $JAR2 $BASE/songs/$NEW_UUID)"
API_DEPOSITS=$(curl -s -H 'X-Sync-Token: jeton-de-test-local' $BASE/api/sync/deposits)
check "maj fichier : API rattachement fiche" "\"update_of_song_uuid\":\"$NEW_UUID\"" "$API_DEPOSITS"
check "maj fichier : API déclarée" '"declared_update":true' "$API_DEPOSITS"
check "maj fichier : API visibilité conservée privée" '"visibility":"private"' "$API_DEPOSITS"
# Faux fichier refusé, aucun dépôt créé
DEPOSITS_BEFORE=$(php -r '$p=require "tests/base_test.php"; echo $p->query("SELECT COUNT(*) FROM partitions_deposits")->fetchColumn();')
TOKEN=$(csrf $JAR2 /songs/$NEW_UUID)
curl -s -b $JAR2 -o /dev/null -F "csrf=$TOKEN" -F "file=@/tmp/faux.pdf;type=application/pdf" \
  $BASE/songs/$NEW_UUID/update-deposit
check "maj fichier : faux PDF refusé" 'Seuls les PDF et DOCX' "$(curl -s -b $JAR2 $BASE/songs/$NEW_UUID)"
check "maj fichier : aucun dépôt sur refus" "$DEPOSITS_BEFORE" \
  "$(php -r '$p=require "tests/base_test.php"; echo $p->query("SELECT COUNT(*) FROM partitions_deposits")->fetchColumn();')"
# Autre membre sur fiche publique : pas de bloc, POST refusé
check_absent "maj fichier : bloc absent autre membre public" 'Mettre à jour depuis un fichier' \
  "$(curl -s -b $JAR3 $BASE/songs/$UUID)"
TOKEN=$(csrf $JAR3 /songs/$UUID)
check "maj fichier : autre membre refusé" 'réservée au propriétaire' \
  "$(curl -s -b $JAR3 -F "csrf=$TOKEN" -F "file=@/tmp/depot.pdf;type=application/pdf" $BASE/songs/$UUID/update-deposit)"
# Admin sur la privée de Laurent : bloc présent, dépôt accepté
check "maj fichier : bloc présent admin" 'Mettre à jour depuis un fichier' "$(curl -s -b $JAR $BASE/songs/$NEW_UUID)"
TOKEN=$(csrf $JAR /songs/$NEW_UUID)
curl -s -b $JAR -o /dev/null -F "csrf=$TOKEN" -F "file=@/tmp/depot.pdf;type=application/pdf" \
  $BASE/songs/$NEW_UUID/update-deposit
check "maj fichier : dépôt admin rattaché" '2' \
  "$(NEW_UUID=$NEW_UUID php -r '$p=require "tests/base_test.php"; $st=$p->prepare("SELECT COUNT(*) FROM partitions_deposits WHERE update_of_song_uuid=? AND declared_update=1"); $st->execute([getenv("NEW_UUID")]); echo $st->fetchColumn();')"

# Ancien miroir désactivé et journal
check "ancien miroir : 410 documenté" "miroir global désactivé" \
  "$(curl -s -H 'X-Sync-Token: jeton-de-test-local' $BASE/api/sync/mirror)"
check_absent "ancien miroir : aucune donnée exposée" "Concert test" \
  "$(curl -s -H 'X-Sync-Token: jeton-de-test-local' $BASE/api/sync/mirror)"
# ---------- Audit du 23/12/2026 : non-régressions ----------
sql() { php -r '$p=require "tests/base_test.php"; $q=$p->query($argv[1]); echo $q->fetchColumn();' "$1"; }
code() { curl -s -g -o /dev/null -w '%{http_code}' "$@"; }

# Nom de membre hostile : jamais dans le JavaScript de confirmation
TOKEN=$(csrf $JAR /admin)
curl -s -b $JAR -o /dev/null --data-urlencode "csrf=$TOKEN" --data-urlencode "display_name=x'+alert(1)+'" $BASE/admin/members
XSS_ID=$(sql "SELECT MAX(id) FROM partitions_members")
XSS_PAGE=$(curl -s -b $JAR $BASE/admin/members/$XSS_ID/edit)
check "XSS nom : confirmation par data-confirm" 'onsubmit="return confirm(this.dataset.confirm)"' "$XSS_PAGE"
check_absent "XSS nom : absent du JavaScript" "confirm('Naviguer" "$XSS_PAGE"

# Années en double : enregistrées une fois, sans erreur
AUDIT_UUID=aaaaaaaa-0000-4000-8000-000000000001
# (semis direct : la republication séparerait déjà [C G] à l'import)
seed_fixture_song '{"uuid":"'$AUDIT_UUID'","title":"Audit","author":"Test","lyrics":"[C G] | [Am]\n[D]mot suivant"}' > /dev/null
TOKEN=$(csrf $JAR /songs/$AUDIT_UUID)
check "années en double : pas d'erreur" "302" "$(code -b $JAR -d "csrf=$TOKEN&years=2024, 2024 2025" $BASE/songs/$AUDIT_UUID/annotations)"
check "années en double : dédoublonnées" "2024,2025" "$(sql "SELECT GROUP_CONCAT(year) FROM partitions_song_years WHERE song_uuid='$AUDIT_UUID'")"

# Set : retrait avec surcharge, partie étrangère, set figé
curl -s -b $JAR -o /dev/null -d "csrf=$TOKEN&name=Audit&visibility=shared" $BASE/sets/new
ASET=$(sql "SELECT MAX(id) FROM partitions_sets")
APART=$(sql "SELECT id FROM partitions_set_parts WHERE set_id=$ASET")
curl -s -b $JAR -o /dev/null -d "csrf=$TOKEN&song_uuid=$AUDIT_UUID&part_id=$APART" $BASE/sets/$ASET/items
AITEM=$(sql "SELECT id FROM partitions_set_items WHERE set_id=$ASET")
php -r '$p=require "tests/base_test.php"; $p->exec("INSERT INTO partitions_set_item_configs SELECT ".(int)$argv[1].",1,MIN(id) FROM partitions_config_options");' "$AITEM"
check "retrait d'un morceau surchargé : surcharge présente" "1" "$(sql "SELECT COUNT(*) FROM partitions_set_item_configs WHERE set_item_id=$AITEM")"
check "retrait d'un morceau surchargé : pas d'erreur" "302" "$(code -b $JAR -d "csrf=$TOKEN" $BASE/sets/$ASET/items/$AITEM/remove)"
check "retrait d'un morceau surchargé : tout est parti" "0" "$(sql "SELECT (SELECT COUNT(*) FROM partitions_set_items WHERE id=$AITEM)+(SELECT COUNT(*) FROM partitions_set_item_configs WHERE set_item_id=$AITEM)")"
OTHER_PART=$(sql "SELECT id FROM partitions_set_parts WHERE set_id<>$ASET LIMIT 1")
curl -s -b $JAR -o /dev/null -d "csrf=$TOKEN&song_uuid=$AUDIT_UUID&part_id=$OTHER_PART" $BASE/sets/$ASET/items
check "ajout : partie d'un autre set refusée" "0" "$(sql "SELECT COUNT(*) FROM partitions_set_items WHERE set_id=$ASET")"
curl -s -b $JAR -o /dev/null -d "csrf=$TOKEN" $BASE/sets/$ASET/toggle-status
check "set figé : ajout de morceau refusé" "403" "$(code -b $JAR -d "csrf=$TOKEN&song_uuid=$AUDIT_UUID&part_id=$APART" $BASE/sets/$ASET/items)"
check "set figé : ajout de partie refusé" "403" "$(code -b $JAR -d "csrf=$TOKEN&label=Non" $BASE/sets/$ASET/parts)"
check "set figé : informations non modifiables" "403" "$(code -b $JAR -d "csrf=$TOKEN&name=Non" $BASE/sets/$ASET/update)"
check "set figé : partie non modifiable" "403" "$(code -b $JAR -d "csrf=$TOKEN&label=Non" $BASE/sets/$ASET/parts/$APART)"
FIGE=$(curl -s -b $JAR $BASE/sets/$ASET/edit)
check "set figé : retour en brouillon proposé" "Repasser en brouillon" "$FIGE"
check_absent "set figé : aucun formulaire d'ajout" "Ajouter un morceau" "$FIGE"

# Sets, lot 1 : groupes de la liste, lecture sans formulaire, informations
LECTURE=$(curl -s -b $JAR $BASE/sets/1)
check "set lecture : lien vers l'édition" 'href="/sets/1/edit"' "$LECTURE"
check "set lecture : lien Jouer" 'Jouer le set</a>' "$LECTURE"
check "set lecture : date en français" "1er août 2026" "$LECTURE"
check_absent "set lecture : aucun formulaire de set" 'action="/sets/1' "$LECTURE"
check "set édition : sans connexion refusée" "302" "$(code $BASE/sets/1/edit)"
check "set privé : page d'édition refusée à l'admin" "Set introuvable" "$(curl -s -b $JAR $BASE/sets/$PRIVATE_SET/edit)"
nouveau_set() { curl -s -b $JAR -o /dev/null -d "csrf=$TOKEN&visibility=shared&$1" $BASE/sets/new; sql "SELECT MAX(id) FROM partitions_sets"; }
S_LOIN=$(nouveau_set "name=Futur loin&event_date=2099-12-31")
S_PRES=$(nouveau_set "name=Futur proche&event_date=2099-01-01")
S_VIEUX=$(nouveau_set "name=Vieux concert&event_date=2001-02-03")
S_SANS=$(nouveau_set "name=Sans aucune date")
GROUPES=$(curl -s -b $JAR $BASE/sets)
check_before "liste des sets : à venir, le plus proche d'abord" "Futur proche" "Futur loin" "$GROUPES"
check_before "liste des sets : à venir avant sans date" "Futur loin" '>Sans date</h2>' "$GROUPES"
check_before "liste des sets : sans date avant passés" "Sans aucune date" '>Passés</h2>' "$GROUPES"
check_before "liste des sets : passés en dernier" '>Passés</h2>' "Vieux concert" "$GROUPES"
check "liste des sets : Jouer en accès direct" 'aria-label="Jouer Concert test"' "$GROUPES"
check_absent "liste des sets : pas de Jouer sur un set vide" 'aria-label="Jouer Futur proche"' "$GROUPES"
check "set lecture : set vide expliqué" "aucun morceau" "$(curl -s -b $JAR $BASE/sets/$S_SANS)"

NB_SETS=$(sql "SELECT COUNT(*) FROM partitions_sets")
curl -s -b $JAR -o /dev/null -d "csrf=$TOKEN&name=Faux&event_date=2026-02-31" $BASE/sets/new
curl -s -b $JAR -o /dev/null -d "csrf=$TOKEN&name=%20" $BASE/sets/new
check "nouveau set : date impossible ou nom vide refusés" "=$NB_SETS=" "=$(sql "SELECT COUNT(*) FROM partitions_sets")="
curl -s -b $JAR -o /dev/null -d "csrf=$TOKEN" --data-urlencode "name=Fête d'été <b>" -d "event_date=2099-07-14&place=Cahors" $BASE/sets/$S_SANS/update
MODIF=$(curl -s -b $JAR $BASE/sets/$S_SANS)
check "informations du set : modifiées et échappées" "Fête d&#039;été &lt;b&gt;</h1>" "$MODIF"
check "informations du set : date et lieu" "14 juillet 2099 · Cahors" "$MODIF"
curl -s -b $JAR -o /dev/null -d "csrf=$TOKEN&name=&event_date=2099-07-14" $BASE/sets/$S_SANS/update
check "informations du set : nom vide refusé" "Donnez un nom au set" "$(curl -s -b $JAR $BASE/sets/$S_SANS/edit)"
curl -s -b $JAR -o /dev/null -d "csrf=$TOKEN&name=X&event_date=n-importe" $BASE/sets/$S_SANS/update
check "informations du set : date invalide refusée" "2099-07-14" "$(sql "SELECT event_date FROM partitions_sets WHERE id=$S_SANS")"
check "informations du set : jeton exigé" "419" "$(code -b $JAR -d "name=Pirate" $BASE/sets/$S_SANS/update)"
TOKEN2=$(csrf $JAR2 /sets)
curl -s -b $JAR2 -o /dev/null -d "csrf=$TOKEN2&name=Vol&visibility=private" $BASE/sets/$S_SANS/update
check "visibilité : réservée au propriétaire" "shared" "$(sql "SELECT visibility FROM partitions_sets WHERE id=$S_SANS")"
curl -s -b $JAR -o /dev/null -d "csrf=$TOKEN&name=A moi&visibility=private" $BASE/sets/$S_SANS/update
check "visibilité : propriétaire peut rendre privé" "private" "$(sql "SELECT visibility FROM partitions_sets WHERE id=$S_SANS")"
sql_exec() { php -r '$p=require "tests/base_test.php"; if($p->getAttribute(PDO::ATTR_DRIVER_NAME)==="sqlite") $p->exec("PRAGMA foreign_keys=ON"); $p->exec($argv[1]);' "$1"; }
S_SANS_PART=$(sql "SELECT id FROM partitions_set_parts WHERE set_id=$S_SANS")
curl -s -b $JAR -o /dev/null -d "csrf=$TOKEN&song_uuid=$AUDIT_UUID&part_id=$S_SANS_PART" $BASE/sets/$S_SANS/items
sql_exec "UPDATE partitions_songs SET visibility='private' WHERE uuid='$AUDIT_UUID'"
curl -s -b $JAR -o /dev/null -d "csrf=$TOKEN&name=A moi&visibility=shared" $BASE/sets/$S_SANS/update
check "visibilité : partage refusé avec une partition privée" "private" "$(sql "SELECT visibility FROM partitions_sets WHERE id=$S_SANS")"
sql_exec "UPDATE partitions_songs SET visibility='public' WHERE uuid='$AUDIT_UUID'"

# Sets, lot 1 : parties renommées, déplacées, supprimées avec leurs morceaux
P1=$(sql "SELECT id FROM partitions_set_parts WHERE set_id=$S_PRES")
partie() { curl -s -b $JAR -o /dev/null -d "csrf=$TOKEN&$2" $BASE/sets/$S_PRES/parts$1; }
partie "" "label=Rappel"; P2=$(sql "SELECT MAX(id) FROM partitions_set_parts")
partie "" "label=Bis"; P3=$(sql "SELECT MAX(id) FROM partitions_set_parts")
ordre_parties() { sql "SELECT id FROM partitions_set_parts WHERE set_id=$S_PRES AND sort_order=0"; echo "-$(sql "SELECT id FROM partitions_set_parts WHERE set_id=$S_PRES AND sort_order=1")-$(sql "SELECT id FROM partitions_set_parts WHERE set_id=$S_PRES AND sort_order=2")"; }
partie "/$P1" "label=Ouverture"
check "partie : renommée" "Ouverture</h2>" "$(curl -s -b $JAR $BASE/sets/$S_PRES/edit)"
partie "/$P3/move" "dir=up"
check "partie : déplacée" "$P1-$P3-$P2" "$(ordre_parties | tr -d '\n')"
partie "/$P1/move" "dir=up"
check "partie : déjà première, ordre inchangé" "$P1-$P3-$P2" "$(ordre_parties | tr -d '\n')"
check "partie d'un autre set refusée" "404" "$(code -b $JAR -d "csrf=$TOKEN&label=X" $BASE/sets/$S_PRES/parts/$S_SANS_PART)"
curl -s -b $JAR -o /dev/null -d "csrf=$TOKEN&song_uuid=$AUDIT_UUID&part_id=$P3" $BASE/sets/$S_PRES/items
curl -s -b $JAR -o /dev/null -d "csrf=$TOKEN&song_uuid=$UUID&part_id=$P2" $BASE/sets/$S_PRES/items
BITEM=$(sql "SELECT id FROM partitions_set_items WHERE part_id=$P3")
sql_exec "INSERT INTO partitions_set_item_configs SELECT $BITEM,1,MIN(id) FROM partitions_config_options"
check "set : morceau sans durée signalé" "1 sans durée" "$(curl -s -b $JAR $BASE/sets/$S_PRES)"
curl -s -b $JAR -o /dev/null -d "csrf=$TOKEN&name=Copie choisie&visibility=shared&copy_from=$S_PRES" $BASE/sets/new
S_COPIE=$(sql "SELECT MAX(id) FROM partitions_sets")
check "nouveau set : copie d'un set, nom choisi" "Copie choisie~3~2" "$(sql "SELECT name FROM partitions_sets WHERE id=$S_COPIE")~$(sql "SELECT COUNT(*) FROM partitions_set_parts WHERE set_id=$S_COPIE")~$(sql "SELECT COUNT(*) FROM partitions_set_items WHERE set_id=$S_COPIE")"
NB_SETS=$(sql "SELECT COUNT(*) FROM partitions_sets")
check "nouveau set : copie d'un set privé d'autrui refusée" "Set introuvable" "$(curl -s -b $JAR -d "csrf=$TOKEN&name=Vol&copy_from=$PRIVATE_SET" $BASE/sets/new)"
check "nouveau set : rien de créé après ce refus" "=$NB_SETS=" "=$(sql "SELECT COUNT(*) FROM partitions_sets")="
sql_exec "UPDATE partitions_songs SET visibility='private', owner_member_id=1 WHERE uuid='$AUDIT_UUID'"
curl -s -b $JAR2 -o /dev/null -d "csrf=$TOKEN2" $BASE/sets/$S_PRES/parts/$P3/delete
check "partie : morceau privé caché, suppression refusée" "1" "$(sql "SELECT COUNT(*) FROM partitions_set_parts WHERE id=$P3")"
check "partie : refus expliqué" "partition privée d’un autre musicien" "$(curl -s -b $JAR2 $BASE/sets/$S_PRES/edit)"
sql_exec "UPDATE partitions_songs SET visibility='public' WHERE uuid='$AUDIT_UUID'"
partie "/$P3/delete" ""
check "partie : supprimée avec morceaux et surcharges" "0~0~0" "$(sql "SELECT COUNT(*) FROM partitions_set_parts WHERE id=$P3")~$(sql "SELECT COUNT(*) FROM partitions_set_items WHERE part_id=$P3")~$(sql "SELECT COUNT(*) FROM partitions_set_item_configs WHERE set_item_id=$BITEM")"
check "partie : les autres morceaux restent" "1" "$(sql "SELECT COUNT(*) FROM partitions_set_items WHERE set_id=$S_PRES")"
partie "/$P2/delete" ""; partie "/$P1/delete" ""
check "partie : la dernière est gardée" "$P1" "$(sql "SELECT id FROM partitions_set_parts WHERE set_id=$S_PRES")"

# Sets, lot 2 : ordre complet envoyé par le glisser-déposer
S_ORD=$(nouveau_set "name=Ordre"); O1=$(sql "SELECT id FROM partitions_set_parts WHERE set_id=$S_ORD")
curl -s -b $JAR -o /dev/null -d "csrf=$TOKEN&label=Set 2" $BASE/sets/$S_ORD/parts; O2=$(sql "SELECT MAX(id) FROM partitions_set_parts")
ajout() { curl -s -b $JAR -o /dev/null -w '%{redirect_url}' -d "csrf=$TOKEN&song_uuid=$1&part_id=$2" $BASE/sets/$S_ORD/items; }
VERS=$(ajout $UUID $O1); IA=$(sql "SELECT MAX(id) FROM partitions_set_items")
ajout $AUDIT_UUID $O1 > /dev/null; IB=$(sql "SELECT MAX(id) FROM partitions_set_items")
ajout $EDIT_UUID $O2 > /dev/null; IC=$(sql "SELECT MAX(id) FROM partitions_set_items")
check "ajout : retour au formulaire d'ajout" "/sets/$S_ORD/edit?ajoute=$IA#ajouter" "$VERS"
SUITE=$(curl -s -b $JAR "$BASE/sets/$S_ORD/edit?ajoute=$IC")
check "ajout : morceau confirmé" "» ajouté à Set 2." "$SUITE"
check "ajout : même partie proposée ensuite" "<option value=\"$O2\" selected>" "$SUITE"
check_absent "ajout : morceau d'un autre set non annoncé" "set-added" "$(curl -s -b $JAR "$BASE/sets/$S_ORD/edit?ajoute=1")"
check "set édition : glisser-déposer chargé" '/assets/set-order.js?v=83' "$SUITE"
check "set édition : flèches de secours sans JavaScript" 'class="inline set-move"' "$SUITE"
revision() { sql "SELECT revision FROM partitions_sets WHERE id=$S_ORD"; }
ordre_set() { php -r '$p=require "tests/base_test.php"; foreach($p->query("SELECT part_id,id FROM partitions_set_items WHERE set_id=".(int)$argv[1]." ORDER BY part_id,position,id") as $r) echo $r["part_id"],":",$r["id"]," ";' $S_ORD; }
ordre() { # ordre bocal jeton révision "morceaux partie 1" "morceaux partie 2" -> « réponse code »
  curl -s -b $1 -w ' %{http_code}' -H 'Content-Type: application/json' \
    -d "{\"csrf\":\"$2\",\"revision\":$3,\"parts\":[{\"id\":$O1,\"items\":[$4]},{\"id\":$O2,\"items\":[$5]}]}" $BASE/sets/$S_ORD/order; }
REV=$(revision)
check "set édition : révision transmise à la page" "data-revision=\"$REV\"" "$SUITE"
check "ordre : accepté, révision suivante" "\"revision\":$((REV+1))" "$(ordre $JAR $TOKEN $REV "$IB" "$IC,$IA")"
check "ordre : enregistré, partie changée" "=$O1:$IB $O2:$IC $O2:$IA =" "=$(ordre_set)="
ORDRE=$(ordre_set)
check "ordre : page périmée refusée" "409" "$(ordre $JAR $TOKEN $REV "$IA" "$IB,$IC")"
REV=$(revision)
check "ordre : morceau manquant refusé" "422" "$(ordre $JAR $TOKEN $REV "$IA" "$IB")"
check "ordre : morceau en double refusé" "422" "$(ordre $JAR $TOKEN $REV "$IA,$IA" "$IB,$IC")"
check "ordre : morceau d'un autre set refusé" "422" "$(ordre $JAR $TOKEN $REV "$IA,$IB" "1")"
check "ordre : valeurs illisibles refusées" "422" "$(ordre $JAR $TOKEN $REV "\"$IA\",$IB" "$IC")"
check "ordre : partie d'un autre set refusée" "422" "$(O2=$S_SANS_PART; ordre $JAR $TOKEN $REV "$IA" "$IB,$IC")"
check "ordre : jeton exigé" "419" "$(ordre $JAR faux $REV "$IA" "$IB,$IC")"
check "ordre : connexion exigée" "302" "$(code -d '{}' $BASE/sets/$S_ORD/order)"
check "ordre : set privé d'autrui refusé" "404" "$(code -b $JAR -d "{\"csrf\":\"$TOKEN\"}" $BASE/sets/$PRIVATE_SET/order)"
check "ordre : refus sans effet" "=$ORDRE$REV=" "=$(ordre_set)$(revision)="
curl -s -b $JAR -o /dev/null -d "csrf=$TOKEN&dir=down" $BASE/sets/$S_ORD/items/$IC/move
check "ordre : les flèches périment les pages ouvertes" "=$((REV+1))=" "=$(revision)="
# Partition privée d'un autre : invisible, elle garde sa partie et son rang
ordre $JAR $TOKEN $(revision) "$IA,$IB,$IC" "" > /dev/null
sql_exec "UPDATE partitions_songs SET visibility='private', owner_member_id=1 WHERE uuid='$AUDIT_UUID'"
check "ordre : morceau caché, liste visible acceptée" "200" "$(ordre $JAR2 $TOKEN2 $(revision) "$IC,$IA" "")"
check "ordre : morceau caché resté à son rang" "=$O1:$IC $O1:$IB $O1:$IA =" "=$(ordre_set)="
ordre $JAR2 $TOKEN2 $(revision) "" "$IA,$IC" > /dev/null
check "ordre : morceau caché resté dans sa partie" "=$O1:$IB $O2:$IA $O2:$IC =" "=$(ordre_set)="
check "ordre : morceau caché non déplaçable" "422" "$(ordre $JAR2 $TOKEN2 $(revision) "" "$IA,$IC,$IB")"
sql_exec "UPDATE partitions_songs SET visibility='public' WHERE uuid='$AUDIT_UUID'"
curl -s -b $JAR -o /dev/null -d "csrf=$TOKEN" $BASE/sets/$S_ORD/toggle-status
check "ordre : set figé refusé" "403" "$(ordre $JAR $TOKEN $(revision) "$IA" "$IB,$IC")"

# Sets, lot 3 : pauses, surlignage, impression, livret
curl -s -b $JAR -o /dev/null -d "csrf=$TOKEN" $BASE/sets/$S_ORD/toggle-status
pause() { curl -s -b $JAR -o /dev/null -d "csrf=$TOKEN&$2" $BASE/sets/$S_ORD/parts$1; }
etat_pause() { echo "$(sql "SELECT label FROM partitions_set_parts WHERE id=$PA")~$(sql "SELECT kind FROM partitions_set_parts WHERE id=$PA")~$(sql "SELECT duration_seconds FROM partitions_set_parts WHERE id=$PA")~"; }
pause "" "kind=pause&label=Pause fraîcheur&minutes=15"; PA=$(sql "SELECT MAX(id) FROM partitions_set_parts")
check "pause : ajoutée avec sa durée" "=Pause fraîcheur~pause~900~" "=$(etat_pause)"
pause "/$PA/move" "dir=up"
PAGE=$(curl -s -b $JAR $BASE/sets/$S_ORD)
check_before "pause : entre les deux parties en lecture" 'Pause fraîcheur' '<h2>Set 2</h2>' "$PAGE"
check "pause : durée affichée" "15:00" "$PAGE"
PAGE=$(curl -s -b $JAR $BASE/sets/$S_ORD/edit)
check_absent "pause : aucune liste où déposer un morceau" "data-part=\"$PA\"" "$PAGE"
check_absent "pause : non proposée à l'ajout d'un morceau" "<option value=\"$PA\"" "$PAGE"
NB=$(sql "SELECT COUNT(*) FROM partitions_set_items"); ajout $UUID $PA > /dev/null
check "pause : ajout d'un morceau refusé" "=$NB=" "=$(sql "SELECT COUNT(*) FROM partitions_set_items")="
check "pause : dépôt d'un morceau refusé" "422" "$(O2=$PA; ordre $JAR $TOKEN $(revision) "$IA,$IB" "$IC")"
pause "/$PA" "label=Entracte&minutes=x"
check "pause : modifiée, durée illisible ignorée" "=Entracte~pause~~" "=$(etat_pause)"
curl -s -b $JAR -o /dev/null -d "csrf=$TOKEN&highlight=1&note=Final" $BASE/sets/$S_ORD/items/$IA
check "surlignage : enregistré" "1" "$(sql "SELECT highlight FROM partitions_set_items WHERE id=$IA")"
check "surlignage : visible en lecture" "<mark>" "$(curl -s -b $JAR $BASE/sets/$S_ORD)"
curl -s -b $JAR -o /dev/null -d "csrf=$TOKEN" $BASE/sets/$S_ORD/duplicate; S_DUP=$(sql "SELECT MAX(id) FROM partitions_sets")
check "duplication : pause et surlignage copiés" "1~1" "$(sql "SELECT COUNT(*) FROM partitions_set_parts WHERE set_id=$S_DUP AND kind='pause'")~$(sql "SELECT SUM(highlight) FROM partitions_set_items WHERE set_id=$S_DUP")"
IMPR=$(curl -s -b $JAR $BASE/sets/$S_ORD/print)
for f in affiche conducteur scene; do check "impression : présentation $f" "data-format=\"$f\"" "$IMPR"; done
check "impression : pause" 'data-opt="pause">Entracte' "$IMPR"
check "impression : morceau surligné" '<span class="hi">' "$IMPR"
check "impression : livret proposé" "href=\"/sets/$S_ORD/pdf\"" "$IMPR"
check "impression : lien depuis la lecture" "href=\"/sets/$S_ORD/print\"" "$(curl -s -b $JAR $BASE/sets/$S_ORD)"
check "impression : connexion exigée" "302" "$(code $BASE/sets/$S_ORD/print)"
check "impression : set privé d'autrui refusé" "404" "$(code -b $JAR $BASE/sets/$PRIVATE_SET/print)"
check "impression : set vide, retour au set" "302" "$(code -b $JAR $BASE/sets/$S_LOIN/print)"
sql_exec "UPDATE partitions_songs SET visibility='private', owner_member_id=1, title='Titre caché' WHERE uuid='$AUDIT_UUID'"
check_absent "impression : partition privée d'un autre absente" "Titre caché" "$(curl -s -b $JAR2 $BASE/sets/$S_ORD/print)"
sql_exec "UPDATE partitions_songs SET visibility='public', title='Audit', deleted_at='2026-01-01 00:00:00' WHERE uuid='$AUDIT_UUID'"
check "livret : un morceau supprimé ne bloque pas le set" "200" "$(code -b $JAR $BASE/sets/$S_ORD/pdf)"
check "livret : PDF produit malgré le morceau supprimé" "%PDF" "$(curl -s -b $JAR $BASE/sets/$S_ORD/pdf | head -c 4)"
sql_exec "UPDATE partitions_songs SET deleted_at=NULL WHERE uuid='$AUDIT_UUID'"
# Répertoire latéral : ajout et retrait sans recharger, en JSON
ajout_json() { curl -s -b $JAR -w ' %{http_code}' -H 'X-Requested-With: fetch' -d "csrf=$TOKEN&song_uuid=$1&part_id=$2&revision=$3" $BASE/sets/$S_ORD/items; }
NB=$(sql "SELECT COUNT(*) FROM partitions_set_items WHERE set_id=$S_ORD"); REV=$(revision)
check "ajout JSON : page périmée refusée" "409" "$(ajout_json $UUID $O2 $((REV-1)))"
check "ajout JSON : dans une pause refusé" "422" "$(ajout_json $UUID $PA $REV)"
check "ajout JSON : refus sans effet" "=$NB~$REV=" "=$(sql "SELECT COUNT(*) FROM partitions_set_items WHERE set_id=$S_ORD")~$(revision)="
REPONSE=$(ajout_json $UUID $O2 $REV); IN=$(sql "SELECT MAX(id) FROM partitions_set_items")
check "ajout JSON : ligne et révision renvoyées" "\"id\":$IN,\"html\":\"<li class=" "$REPONSE"
check "ajout JSON : révision suivante" "\"revision\":$((REV+1))," "$REPONSE"
retrait_json() { curl -s -b $JAR -w ' %{http_code}' -H 'X-Requested-With: fetch' -d "csrf=$TOKEN&revision=$1" $BASE/sets/$S_ORD/items/$IN/remove; }
check "retrait JSON : page périmée refusée" "409" "$(retrait_json $REV)"
check "retrait JSON : accepté" "\"revision\":$((REV+2))," "$(retrait_json $((REV+1)))"
check "retrait JSON : morceau retiré" "=$NB=" "=$(sql "SELECT COUNT(*) FROM partitions_set_items WHERE set_id=$S_ORD")="
# Mode Jouer : suivant annoncé avec la pause, morceau supprimé sauté
jouer() { curl -s -b "${3:-$JAR}" "$BASE/songs/$1/play?set=$S_ORD&item=$2"; }
ordre $JAR $TOKEN $(revision) "$IA,$IB" "$IC" > /dev/null
check "mode Jouer : titre suivant" "Morceau suivant du set : Audit\"" "$(jouer $UUID $IA)"
check "mode Jouer : pause et partie annoncées" "Morceau suivant du set : Entracte, Set 2, " "$(jouer $AUDIT_UUID $IB)"
check "mode Jouer : dernier morceau" "Dernier morceau du set" "$(jouer $EDIT_UUID $IC)"
sql_exec "UPDATE partitions_songs SET visibility='private', owner_member_id=1, title='Titre caché' WHERE uuid='$AUDIT_UUID'"
check_absent "mode Jouer : partition privée d'un autre absente" "Titre caché" "$(jouer $UUID $IA $JAR2)"
sql_exec "UPDATE partitions_songs SET visibility='public', title='Audit', deleted_at='2026-01-01 00:00:00' WHERE uuid='$AUDIT_UUID'"
PLAY=$(jouer $UUID $IA)
check_absent "mode Jouer : morceau supprimé sans lien" "$AUDIT_UUID" "$PLAY"
check "mode Jouer : morceau supprimé sauté" "Morceau suivant du set : Entracte, Set 2, " "$PLAY"
check "mode Jouer : compte des morceaux jouables" "1/2</button>" "$PLAY"
check "set lecture : morceau supprimé signalé" "supprimé du répertoire" "$(curl -s -b $JAR $BASE/sets/$S_ORD)"
check_absent "set lecture : morceau supprimé non préparé hors-ligne" "$AUDIT_UUID" "$(curl -s -b $JAR $BASE/sets/$S_ORD)"
sql_exec "UPDATE partitions_songs SET deleted_at=NULL WHERE uuid='$AUDIT_UUID'"
pause "/$O1/delete" ""; pause "/$O2/delete" ""
check "pause : ne compte pas comme dernière partie" "1" "$(sql "SELECT COUNT(*) FROM partitions_set_parts WHERE set_id=$S_ORD AND kind='set'")"
pause "/$PA/delete" ""
check "pause : supprimée" "0" "$(sql "SELECT COUNT(*) FROM partitions_set_parts WHERE id=$PA")"

# Éditeur : séparation sur une ligne d'accords, puis page devenue périmée
base_hash() { curl -s -b $JAR $BASE/songs/$1/edit | grep -o 'name="base_hash" value="[a-f0-9]*"' | cut -d'"' -f4; }
HASH1=$(base_hash $AUDIT_UUID)
ASPLIT=$(curl -s -b $JAR -H 'X-Requested-With: fetch' -d "csrf=$TOKEN&name=C%20G&base_hash=$HASH1" $BASE/songs/$AUDIT_UUID/chord-split)
check "séparation : ancres dédoublées annoncées" '"expanded_anchors":[0]' "$ASPLIT"
HASH2=$(base_hash $AUDIT_UUID)
check "séparation : nouvelle empreinte renvoyée" "\"base_hash\":\"$HASH2\"" "$ASPLIT"
check "éditeur : page périmée refusée" "409" "$(code -b $JAR -d "csrf=$TOKEN&title=Audit&base_hash=$HASH1&chords[0]=E" $BASE/songs/$AUDIT_UUID/edit)"
check "éditeur : page périmée, séparation refusée" "ont changé" "$(curl -s -b $JAR -H 'X-Requested-With: fetch' -d "csrf=$TOKEN&name=C%20G&base_hash=$HASH1" $BASE/songs/$AUDIT_UUID/chord-split)$(curl -s -b $JAR -H 'X-Requested-With: fetch' -d "csrf=$TOKEN&original_name=D&name=E&rename_lyrics=1&fingering=022100&base_fret=1&base_hash=$HASH1" $BASE/songs/$AUDIT_UUID/chord-fingering)"
check "éditeur : page périmée, paroles intactes" "[C][G] | [Am]" "$(sql "SELECT lyrics FROM partitions_songs WHERE uuid='$AUDIT_UUID'")"

# Éditeur : plus de 1000 mots, aucun accord perdu en silence
LONG_UUID=aaaaaaaa-0000-4000-8000-000000000002
api_create_song "$(php -r 'echo json_encode(["uuid"=>$argv[1],"title"=>"Long","author"=>"Test","lyrics"=>rtrim(str_repeat("un deux trois quatre cinq six sept huit neuf dix\n",120))]);' $LONG_UUID)" > /dev/null
php -r 'echo "csrf=$argv[1]&title=Long&author=Test&"; for($i=0;$i<1200;$i++) echo "chords[$i]=".($i===1150?"G":"")."&";' "$TOKEN" > /tmp/long-champs.txt
check "texte long : envoi tronqué refusé" "422" "$(code -b $JAR --data @/tmp/long-champs.txt $BASE/songs/$LONG_UUID/edit)"
php -r '$c=array_fill(0,1200,""); $c[1150]="G"; echo "csrf=$argv[1]&title=Long&author=Test&chords_json=".urlencode(json_encode((object)$c));' "$TOKEN" > /tmp/long-json.txt
check "texte long : envoi JSON accepté" "302" "$(code -b $JAR --data @/tmp/long-json.txt $BASE/songs/$LONG_UUID/edit)"
check "texte long : accord au 1151e mot enregistré" "1" "$(sql "SELECT lyrics LIKE '%[G]un%' FROM partitions_songs WHERE uuid='$LONG_UUID'")"
check "éditeur : accords JSON illisibles refusés" "422" "$(code -b $JAR -d "csrf=$TOKEN&title=Long&chords_json=x" $BASE/songs/$LONG_UUID/edit)"

# Mode texte : saisie des paroles entières, passage d'un mode à l'autre
TEXTE_UUID=aaaaaaaa-0000-4000-8000-000000000003
api_create_song "{\"uuid\":\"$TEXTE_UUID\",\"title\":\"Mode texte\",\"author\":\"Test\",\"lyrics\":\"## Intro\\n[G] | [C]\\n[G]Le vent [C]souffle\",\"tablature\":\"e|--3--|\\nB|--0--|\"}" > /dev/null
texte_paroles() { sql "SELECT lyrics FROM partitions_songs WHERE uuid='$TEXTE_UUID'"; }
texte_versions() { sql "SELECT COUNT(*) FROM partitions_song_versions WHERE song_uuid='$TEXTE_UUID'"; }
TEXTE_HASH=$(base_hash $TEXTE_UUID)
texte_envoi() { # texte_envoi "paroles" [champs en plus…] : réponse et code
  local paroles=$1; shift
  curl -s -b $JAR -w 'code=%{http_code}' -d "csrf=$TOKEN&title=Mode texte&author=Test" --data-urlencode "base_hash=$TEXTE_HASH" \
    --data-urlencode "$(printf 'tablature=e|--3--|\r\nB|--0--|')" --data-urlencode "lyrics=$paroles" -d mode=text "$@" $BASE/songs/$TEXTE_UUID/edit
}
PAGE=$(curl -s -b $JAR $BASE/songs/$TEXTE_UUID/edit)
check "mode texte : mot à mot par défaut" 'id="edit-sheet"' "$PAGE"
check "mode texte : proposé" 'name="switch" value="text"' "$PAGE"
check_absent "mode texte : zone de texte absente par défaut" 'id="edit-text"' "$PAGE"
PAGE=$(curl -s -b $JAR -d "csrf=$TOKEN&title=Titre en cours&author=Test&base_hash=$TEXTE_HASH&switch=text&chords[3]=Am" $BASE/songs/$TEXTE_UUID/edit)
check "mode texte : accord en cours transmis" "[G]Le [Am]vent [C]souffle</textarea>" "$PAGE"
check "mode texte : titre en cours transmis" 'value="Titre en cours"' "$PAGE"
check "mode texte : changer de mode n'enregistre rien" "[G]Le vent [C]souffle" "$(texte_paroles)"
check "mode texte : sans changement" "code=302" "$(texte_envoi "$(printf '## Intro\r\n[G] | [C]\r\n[G]Le vent [C]souffle')")"
check "mode texte : sans changement, aucune version" "0" "$(texte_versions)"
PAGE=$(texte_envoi "$(printf '## Intro\r\n[Refrain]\r\n<b>vent')")
check "mode texte : accord inconnu refusé" "Ligne 2 : accord non reconnu « Refrain »" "$PAGE"
check "mode texte : saisie refusée conservée et échappée" "&lt;b&gt;vent</textarea>" "$PAGE"
check "mode texte : refus en 422" "code=422" "$PAGE"
PAGE=$(texte_envoi "$(printf '## Refrain\r\n[D]Nouveau vers')" -d switch=words)
check "mode texte : vers le mot à mot, rendu de la saisie" '<span class="wd">Nouveau</span>' "$PAGE"
check "mode texte : vers le mot à mot, saisie gardée" 'name="draft_lyrics" value="## Refrain' "$PAGE"
check "mode texte : vers le mot à mot, rien d'enregistré" "[G]Le vent" "$(texte_paroles)"
check "mode texte : séparer refusé avant l'enregistrement" "pas encore enregistrées" \
  "$(curl -s -b $JAR -H 'X-Requested-With: fetch' -d "csrf=$TOKEN&name=C%20G&base_hash=brouillon" $BASE/songs/$TEXTE_UUID/chord-split)"
check "mode texte : renommer refusé avant l'enregistrement" "pas encore enregistrées" \
  "$(curl -s -b $JAR -H 'X-Requested-With: fetch' -d "csrf=$TOKEN&original_name=G&name=E&rename_lyrics=1&fingering=022100&base_fret=1&base_hash=brouillon" $BASE/songs/$TEXTE_UUID/chord-fingering)"
check "mode texte : enregistré depuis le mot à mot" "302" "$(code -b $JAR -d "csrf=$TOKEN&title=Mode texte&author=Test&base_hash=$TEXTE_HASH&chords[1]=Em" \
  --data-urlencode "$(printf 'draft_lyrics=## Refrain\r\n[D]Nouveau vers')" $BASE/songs/$TEXTE_UUID/edit)"
check "mode texte : paroles et accords enregistrés" "$(printf '## Refrain\n[D]Nouveau [Em]vers')" "$(texte_paroles)"
check "mode texte : version d'avant conservée" "1" "$(texte_versions)"
check "mode texte : liste des accords à jour" "D Em" "$(sql "SELECT chords FROM partitions_songs WHERE uuid='$TEXTE_UUID'")"
PAGE=$(texte_envoi "[A]Saisie d’un onglet périmé")
check "mode texte : onglet périmé refusé" "code=409" "$PAGE"
check "mode texte : onglet périmé, saisie rendue" "[A]Saisie d’un onglet périmé</textarea>" "$PAGE"
check "mode texte : onglet périmé, second envoi encore refusé" "value=\"$TEXTE_HASH\"" "$PAGE"
check "mode texte : onglet périmé, paroles intactes" "[D]Nouveau [Em]vers" "$(texte_paroles)"
TEXTE_HASH=$(base_hash $TEXTE_UUID)
check "mode texte : enregistrement direct" "code=302" "$(texte_envoi "$(printf '## Refrain\r\n[D]Vers corrigé')")"
check "mode texte : fins de ligne simples" "$(printf '## Refrain\n[D]Vers corrigé')" "$(texte_paroles)"

# Transactions : la dernière écriture (journal) échoue, rien ne doit rester
# Une requête par valeur : la concaténation || de SQLite est un OU logique sur MySQL
etat_fiche() {
  echo "$(sql "SELECT title FROM partitions_songs WHERE uuid='$AUDIT_UUID'")~$(sql "SELECT lyrics FROM partitions_songs WHERE uuid='$AUDIT_UUID'")~$(sql "SELECT COUNT(*) FROM partitions_song_versions WHERE song_uuid='$AUDIT_UUID'")~$(sql "SELECT COUNT(*) FROM partitions_song_chord_fingerings WHERE song_uuid='$AUDIT_UUID'")"
}
etat_sets() {
  echo "$(sql "SELECT COUNT(*) FROM partitions_sets")~$(sql "SELECT COUNT(*) FROM partitions_set_parts")~$(sql "SELECT COUNT(*) FROM partitions_set_items")"
}
seed_fixture_song '{"uuid":"'$AUDIT_UUID'","title":"Audit","author":"Test","lyrics":"[C G] | [Am]\n[D]mot suivant"}' > /dev/null
AVERSION=$(sql "SELECT MAX(id) FROM partitions_song_versions WHERE song_uuid='$AUDIT_UUID'")
FICHE_AVANT=$(etat_fiche); SETS_AVANT=$(etat_sets)
PANNE_ACTIONS="'song.edit','song.restore','set.duplicate','chord.song_fingering','chord.split'"
if [ -n "$CHORDCOMMIT_TEST_DSN" ]; then
  sql_exec "CREATE TRIGGER panne_journal BEFORE INSERT ON partitions_journal FOR EACH ROW BEGIN IF NEW.action IN ($PANNE_ACTIONS) THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'panne simulée'; END IF; END"
else
  sql_exec "CREATE TRIGGER panne_journal BEFORE INSERT ON partitions_journal WHEN NEW.action IN ($PANNE_ACTIONS) BEGIN SELECT RAISE(ABORT, 'panne simulée'); END"
fi
panne() { # panne "nom" état_avant fonction_état arguments curl...
  local nom="$1" avant="$2" etat="$3" lignes; shift 3
  lignes=$(wc -l < /tmp/server.log)
  # Selon display_errors, PHP écrit l'erreur dans la réponse ou dans son journal.
  check "$nom interrompue : erreur provoquée" "panne simulée" "$(curl -s -g -b $JAR "$@"; tail -n +$((lignes+1)) /tmp/server.log)"
  check "$nom interrompue : rien d'enregistré" "=$avant=" "=$($etat)="
}
panne "édition" "$FICHE_AVANT" etat_fiche -d "csrf=$TOKEN&title=Moitie&author=Test&duration=3:30" $BASE/songs/$AUDIT_UUID/edit
panne "restauration" "$FICHE_AVANT" etat_fiche -d "csrf=$TOKEN" $BASE/songs/$AUDIT_UUID/versions/$AVERSION/restore
panne "duplication" "$SETS_AVANT" etat_sets -d "csrf=$TOKEN" $BASE/sets/1/duplicate
panne "modification de doigté" "$FICHE_AVANT" etat_fiche -d "csrf=$TOKEN&original_name=D&name=E&rename_lyrics=1&fingering=022100&base_fret=1" $BASE/songs/$AUDIT_UUID/chord-fingering
panne "séparation" "$FICHE_AVANT" etat_fiche -d "csrf=$TOKEN&name=C%20G" $BASE/songs/$AUDIT_UUID/chord-split
sql_exec "DROP TRIGGER panne_journal"
check "édition après panne : fonctionne" "302" "$(code -b $JAR -d "csrf=$TOKEN&title=Audit 2&author=Test" $BASE/songs/$AUDIT_UUID/edit)"

# Mot de passe oublié : limites par e-mail et par IP, purge des jetons
sql_exec "DELETE FROM partitions_reset_requests"
sql_exec "INSERT INTO partitions_password_resets (user_id, token_hash, expires_at, created_at) VALUES (1,'perime','2020-01-01 01:00:00','2020-01-01 00:00:00'),(1,'valable','2099-01-01 01:00:00','2020-01-01 00:00:00')"
JAR10=/tmp/cookies-oubli.txt; rm -f $JAR10
TOKEN_OUBLI=$(csrf $JAR10 /forgot)
oubli() { code -b $JAR10 -d "csrf=$TOKEN_OUBLI&email=$1" $BASE/forgot; }
mails_oubli() { grep -c 'reset?token=' storage/mail.log; }
MAILS_AVANT=$(mails_oubli)
check "oubli : trois demandes acceptées" "302 302 302" "$(oubli laurent@example.fr) $(oubli laurent@example.fr) $(oubli LAURENT@example.fr)"
check "oubli : quatrième demande refusée" "429" "$(oubli laurent@example.fr)"
check "oubli : trois e-mails seulement" "=$((MAILS_AVANT+3))=" "=$(mails_oubli)="
check "oubli : adresse inconnue, même limite" "302 302 302 429" "$(oubli inconnu@example.fr) $(oubli inconnu@example.fr) $(oubli inconnu@example.fr) $(oubli inconnu@example.fr)"
check "oubli : autre adresse non bloquée" "302" "$(oubli autre@example.fr)"
check "oubli : jeton expiré purgé" "0" "$(sql "SELECT COUNT(*) FROM partitions_password_resets WHERE token_hash='perime'")"
check "oubli : jeton encore valable conservé" "1" "$(sql "SELECT COUNT(*) FROM partitions_password_resets WHERE token_hash='valable'")"
sql_exec "UPDATE partitions_reset_requests SET requested_at='2020-01-01 00:00:00'"
check "oubli : de nouveau possible après une heure" "302" "$(oubli laurent@example.fr)"
check "oubli : anciennes demandes effacées" "=1=" "=$(sql "SELECT COUNT(*) FROM partitions_reset_requests")="
for i in $(seq 1 19); do oubli "ip$i@example.fr" > /dev/null; done
check "oubli : limite par adresse IP" "429" "$(oubli ip20@example.fr)"

# --- Relecture d'un dépôt sur le site, réservée à l'administrateur ---
deposer() { # deposer fichier type titre [visibilité] -> numéro du dépôt
  local t; t=$(csrf $JAR2 /deposits/new)
  curl -s -b $JAR2 -o /dev/null -F "csrf=$t" -F "file=@$1;type=$2" -F "title=$3" -F "author=Auteur Inventé" \
    -F "visibility=${4:-private}" $BASE/deposits/new
  sql "SELECT MAX(id) FROM partitions_deposits"
}
champ() { grep -o "name=\"$2\" value=\"[^\"]*\"" <<<"$1" | head -1 | sed 's/.*value="//;s/"$//'; }
relire() { # relire dépôt action page [champ=valeur…] : envoie le formulaire de la page
  local n=$1 action=$2 page=$3 extra=(); shift 3
  for x in "$@"; do extra+=(--data-urlencode "$x"); done
  curl -s -w '\ncode=%{http_code} vers=%{redirect_url}' -b $JAR -c $JAR --data-urlencode "csrf=$(champ "$page" csrf)" \
    -d "action=$action&revision=$(champ "$page" revision)&target_uuid=$(champ "$page" target_uuid)&target_revision=$(champ "$page" target_revision)" \
    "${extra[@]}" $BASE/deposits/$n/relecture
}
fiche_champs() { local c out=(); for c in "$@"; do out+=("$(sql "SELECT $c FROM partitions_songs WHERE uuid='$FICHE_DEP'")"); done; echo "${out[*]}"; }
PDF_TYPE=application/pdf
DOCX_TYPE=application/vnd.openxmlformats-officedocument.wordprocessingml.document
DEP=$(deposer tests/fixtures/partition-navigateur.pdf $PDF_TYPE "Rivière analysée")
check "relecture : brouillon créé dès le dépôt" "Hardco[D]re ou tranquille" "$(sql "SELECT lyrics FROM partitions_deposit_drafts WHERE deposit_id=$DEP")"
check "relecture : adresse dans l'e-mail à l'administrateur" "http://127.0.0.1:8791/deposits/$DEP/relecture" "$(cat storage/mail.log)"
check "relecture : lien pour l'administrateur" "/deposits/$DEP/relecture" "$(curl -s -b $JAR $BASE/deposits)"
check_absent "relecture : pas de lien pour le déposant" "/relecture" "$(curl -s -b $JAR2 $BASE/deposits)"
check "relecture : refusée au déposant" "Réservé à l’administrateur" "$(curl -s -b $JAR2 $BASE/deposits/$DEP/relecture)"
check "relecture : original refusé au déposant" "Réservé à l’administrateur" "$(curl -s -b $JAR2 $BASE/deposits/$DEP/original)"
ORIGINAL=$(curl -s -D - -b $JAR $BASE/deposits/$DEP/original | head -c 1500 | tr -d '\0')
check "relecture : original affiché dans la page" "X-Frame-Options: SAMEORIGIN" "$ORIGINAL"
check "relecture : original en ligne" "Content-Disposition: inline" "$ORIGINAL"
PAGE=$(curl -s -b $JAR -c $JAR $BASE/deposits/$DEP/relecture)
check "relecture : accord au milieu d'un mot" "Hardco[D]re ou tranquille" "$PAGE"
check "relecture : section affichée" '<div class="section">Couplet 1</div>' "$PAGE"
check "relecture : ligne d'accords avec (2X) en majuscule" '<span class="bar">(2X)</span>' "$PAGE"
check "relecture : bouton Publier sans fiche similaire" 'value="create" class="primary"' "$PAGE"
check_absent "relecture : rien à remplacer" 'value="replace"' "$PAGE"
check "relecture : ouvrir la page ne bloque pas l'annulation" "En attente de relecture" "$(curl -s -b $JAR2 $BASE/deposits | grep -A3 'Rivière analysée')"
CORRIGE=(title="Rivière corrigée" author="Auteur Inventé" song_key=G capo=2 tempo=92 duration=3:05 "lyrics=## Strophe
[C G]Eau vi[Em]ve" "tablature=e|--0--|")
check "relecture : jeton CSRF exigé" "CSRF" "$(curl -s -b $JAR -d 'action=create' $BASE/deposits/$DEP/relecture)"
R=$(relire $DEP save "$PAGE" "${CORRIGE[@]}" tempo=999)
check "relecture : saisie invalide refusée" "code=422" "$R"
check "relecture : saisie invalide conservée" "Rivière corrigée" "$R"
check "relecture : brouillon enregistré" "code=302" "$(relire $DEP save "$PAGE" "${CORRIGE[@]}")"
R=$(relire $DEP create "$PAGE" "${CORRIGE[@]}" title=Perime)
check "relecture : onglet périmé refusé" "code=409" "$R"
check "relecture : onglet périmé, saisie rendue" 'value="Perime"' "$R"
check "relecture : onglet périmé, dépôt toujours à relire" "a_relire" "$(sql "SELECT status FROM partitions_deposits WHERE id=$DEP")"
check "relecture : état vu par le déposant" "En relecture depuis le" "$(curl -s -b $JAR2 $BASE/deposits | grep -A3 'Rivière analysée')"
TOKEN=$(csrf $JAR2 /deposits)
curl -s -b $JAR2 -o /dev/null -d "csrf=$TOKEN" $BASE/deposits/$DEP/cancel
check "relecture : annulation bloquée une fois commencée" "a_relire" "$(sql "SELECT status FROM partitions_deposits WHERE id=$DEP")"
PAGE=$(curl -s -b $JAR -c $JAR $BASE/deposits/$DEP/relecture)
check "relecture : suite collée séparée" "[C][G]Eau vi[Em]ve" "$PAGE"
check "relecture : titre de section libre, sans dièses" '<div class="section">Strophe</div>' "$PAGE"
relire $DEP analyse "$PAGE" > /dev/null
PAGE=$(curl -s -b $JAR -c $JAR $BASE/deposits/$DEP/relecture)
check "relecture : analyse relancée" "Hardco[D]re ou tranquille" "$PAGE"
R=$(relire $DEP create "$PAGE" "${CORRIGE[@]}")
FICHE_DEP=$(grep -o '[0-9a-f-]\{36\}$' <<<"$R")
check "publication : redirige vers la fiche" "code=302 vers=$BASE/songs/$FICHE_DEP" "$R"
check "publication : adresse fixe tirée du dépôt (UUID v5)" "=$(python3 -c "import uuid; print(uuid.uuid5(uuid.NAMESPACE_URL, 'traitement-des-depots-partitions:deposit:$DEP'))")=" "=$FICHE_DEP="
check "publication : contenu, propriétaire et visibilité" "=Rivière corrigée G 2 92 3 private=" \
  "=$(fiche_champs title song_key capo tempo owner_member_id visibility)="
check "publication : liste d'accords" "=C G Em=" "=$(sql "SELECT chords FROM partitions_songs WHERE uuid='$FICHE_DEP'")="
check "publication : durée" "=185=" "=$(sql "SELECT duration_seconds FROM partitions_song_group WHERE song_uuid='$FICHE_DEP'")="
FICHE_PAGE=$(curl -s -b $JAR2 $BASE/songs/$FICHE_DEP)
check "publication : visible du déposant, fichier joint" "partition-navigateur.pdf" "$FICHE_PAGE"
check "publication : invisible des autres membres" "introuvable" "$(curl -s -b $JAR3 $BASE/songs/$FICHE_DEP)"
check "publication : dépôt intégré et brouillon effacé" "=integre $FICHE_DEP 0=" "=$(sql "SELECT status FROM partitions_deposits WHERE id=$DEP") $(sql "SELECT song_uuid FROM partitions_deposits WHERE id=$DEP") $(sql "SELECT COUNT(*) FROM partitions_deposit_drafts WHERE deposit_id=$DEP")="
check "publication : déposant prévenu" "« Rivière analysée » a été relue et publiée" "$(tail -5 storage/mail.log)"
check "publication : second envoi sans effet" "code=302 vers=$BASE/deposits?finalises=1" "$(relire $DEP create "$PAGE" "${CORRIGE[@]}")"

# Mise à jour de cette fiche par un DOCX : comparaison, conflit, remplacement
TOKEN=$(csrf $JAR2 /songs/$FICHE_DEP)
curl -s -b $JAR2 -o /dev/null -F "csrf=$TOKEN" -F "file=@tests/fixtures/partition-traitement-texte.docx;type=$DOCX_TYPE" $BASE/songs/$FICHE_DEP/update-deposit
MAJ=$(sql "SELECT MAX(id) FROM partitions_deposits")
PAGE=$(curl -s -b $JAR -c $JAR $BASE/deposits/$MAJ/relecture)
check "relecture DOCX : brouillon" "dou[G]cement les tra[D]ces" "$PAGE"
check "relecture DOCX : téléchargement proposé" "Télécharger l’original (DOCX)" "$PAGE"
check "remplacement : bouton principal" 'value="replace" class="primary"' "$PAGE"
check "remplacement : fiche actuelle affichée" "Eau</span>" "$PAGE"
check "remplacement : ce qui changerait" "celle de la fiche serait effacée" "$PAGE"
NOUVEAU=(title="Rivière corrigée" author="Auteur Inventé" song_key=D "lyrics=[D]Nouvelle version")
sql_exec "UPDATE partitions_songs SET tempo=100 WHERE uuid='$FICHE_DEP'"
R=$(relire $MAJ replace "$PAGE" "${NOUVEAU[@]}")
check "remplacement : fiche modifiée entre-temps, refusé" "code=409" "$R"
check "remplacement : corrections gardées après le refus" "[D]Nouvelle version" "$R"
check "remplacement : fiche intacte après le refus" "[C][G]Eau vi[Em]ve" "$(sql "SELECT lyrics FROM partitions_songs WHERE uuid='$FICHE_DEP'")"
check "remplacement : dépôt encore à relire" "a_relire" "$(sql "SELECT status FROM partitions_deposits WHERE id=$MAJ")"
FAUX=$(sed "s/$(champ "$R" target_uuid)/$UUID/" <<<"$R")
check "remplacement : autre fiche que celle comparée refusée" "code=409" "$(relire $MAJ replace "$FAUX" "${NOUVEAU[@]}")"
sql_exec "UPDATE partitions_songs SET video_url='https://example.fr/v' WHERE uuid='$FICHE_DEP'"
PAGE=$(curl -s -b $JAR -c $JAR $BASE/deposits/$MAJ/relecture)
check "remplacement : accepté" "vers=$BASE/songs/$FICHE_DEP" "$(relire $MAJ replace "$PAGE" "${NOUVEAU[@]}")"
check "remplacement : contenu, vidéo et propriétaire conservés" "=[D]Nouvelle version https://example.fr/v 3 private=" \
  "=$(fiche_champs lyrics video_url owner_member_id visibility)="
check "remplacement : version d'avant dans l'historique" "[C][G]Eau vi[Em]ve" "$(sql "SELECT lyrics FROM partitions_song_versions WHERE song_uuid='$FICHE_DEP' ORDER BY id DESC LIMIT 1")"
check "remplacement : les deux fichiers sont joints" "=2=" "=$(sql "SELECT COUNT(*) FROM partitions_song_files WHERE song_uuid='$FICHE_DEP'")="

# Doublon probable : garder les deux ; refus motivé ; fichier sans texte
TOKEN=$(csrf $JAR2 /deposits/new)
curl -s -b $JAR2 -c $JAR2 -o /dev/null -F "csrf=$TOKEN" -F "file=@tests/fixtures/partition-navigateur.pdf;type=$PDF_TYPE" -F "title=riviere corrigee" -F "author=Autre" -F "visibility=public" $BASE/deposits/new
curl -s -b $JAR2 -c $JAR2 -o /dev/null -d "csrf=$TOKEN&choice=independent" $BASE/deposits/confirm
DOUBLE=$(sql "SELECT MAX(id) FROM partitions_deposits")
PAGE=$(curl -s -b $JAR -c $JAR $BASE/deposits/$DOUBLE/relecture)
check "doublon : signalé" "Doublon probable" "$PAGE"
R=$(relire $DOUBLE create "$PAGE" title="riviere corrigee" author=Autre "lyrics=[A]Autre")
FICHE_DOUBLE=$(grep -o '[0-9a-f-]\{36\}$' <<<"$R")
check "doublon : garder les deux, visibilité demandée" "public" "$(sql "SELECT visibility FROM partitions_songs WHERE uuid='$FICHE_DOUBLE'")"
check "doublon : première fiche inchangée" "[D]Nouvelle version" "$(sql "SELECT lyrics FROM partitions_songs WHERE uuid='$FICHE_DEP'")"
PRIVE=$(deposer /tmp/depot.pdf $PDF_TYPE "Page sans texte")
PAGE=$(curl -s -b $JAR -c $JAR $BASE/deposits/$PRIVE/relecture)
check "relecture : PDF sans texte expliqué" "ne contient pas de texte" "$PAGE"
check "refus : motif obligatoire" "Le motif du refus est obligatoire" "$(relire $PRIVE refuse "$PAGE" "reason= ")"
check "refus : accepté" "code=302" "$(relire $PRIVE refuse "$PAGE" "reason=Fichier <vide>")"
check "refus : motif affiché au déposant" "Fichier &lt;vide&gt;" "$(curl -s -b $JAR2 "$BASE/deposits?finalises=1")"
check "refus : motif envoyé par e-mail" "Motif : Fichier <vide>" "$(tail -5 storage/mail.log)"
SANS=$(deposer tests/fixtures/partition-navigateur.pdf $PDF_TYPE "Fichier perdu")
PAGE=$(curl -s -b $JAR -c $JAR $BASE/deposits/$SANS/relecture)
rm "storage/$(sql "SELECT storage_path FROM partitions_deposits WHERE id=$SANS")"
check "publication : fichier déposé perdu, rien n'est publié" "code=409" "$(relire $SANS create "$PAGE" title=Perdu author=X lyrics=x)"
check "publication : fichier perdu, dépôt encore à relire" "a_relire" "$(sql "SELECT status FROM partitions_deposits WHERE id=$SANS")"
check "relecture : dépôt annulé, renvoi à la liste" "302" "$(code -b $JAR $BASE/deposits/2/relecture)"
check "relecture : dépôt inconnu" "404" "$(code -b $JAR $BASE/deposits/99999/relecture)"

check "texte collé : refusé à un membre" "Réservé à l’administrateur" "$(curl -s -b $JAR2 $BASE/deposits/texte)"
TOKEN=$(csrf $JAR /deposits/texte)
COLLE=$(curl -s -b $JAR --data-urlencode "csrf=$TOKEN" --data-urlencode $'text=Couplet\nG      D\nun texte <collé>' $BASE/deposits/texte)
check "texte collé : brouillon" "[G]un text[D]e &lt;collé&gt;" "$COLLE"
check "texte collé : saisie conservée" $'G      D\nun texte &lt;collé&gt;' "$COLLE"
check "texte collé : création proposée" 'action="/songs/new"' "$COLLE"
check "texte collé : jeton CSRF exigé" "CSRF" "$(curl -s -b $JAR -d 'text=G' $BASE/deposits/texte)"

# En-têtes de sécurité : pages, erreurs et API
for cible in /login /reset?token=x /api/sync/deposits; do
  ENTETES=$(curl -s -D - -o /dev/null $BASE$cible)
  check "en-têtes $cible : CSP" "frame-ancestors 'none'" "$ENTETES"
  check "en-têtes $cible : nosniff" "X-Content-Type-Options: nosniff" "$ENTETES"
  check "en-têtes $cible : cadres refusés" "X-Frame-Options: DENY" "$ENTETES"
  check "en-têtes $cible : référent" "Referrer-Policy: same-origin" "$ENTETES"
  check "en-têtes $cible : permissions" "Permissions-Policy: camera=()" "$ENTETES"
  check_absent "en-têtes $cible : version de PHP masquée" "X-Powered-By" "$ENTETES"
done
check_absent "en-têtes : pas de HSTS sans HTTPS" "Strict-Transport-Security" "$ENTETES"
check "en-têtes : HSTS en HTTPS" "max-age=2592000" "$(php -r 'require "src/bootstrap.php"; echo security_headers(["cookie_secure"=>true])["Strict-Transport-Security"] ?? "";')"

# Déploiement : arrêt si la clé SSH du serveur n'est pas celle attendue
check "déploiement : identité du serveur vérifiée" "Identité du serveur : tout est vert" "$(bash tests/host_key.sh 2>&1)"

# Page ouverte en http:// : cookies Secure refusés, donc retour en HTTPS
check "https : page et erreur CSRF rouvertes en HTTPS" "HTTPS : tout est vert" "$(node tests/test_https.js 2>&1)"
check_absent "https : aucun renvoi si le site est en HTTP" 'location.protocol==="http:"' "$(curl -s $BASE/login)"

# Notes enharmoniques transposées, accords de l'éditeur reconnus au PDF
check "doigtés : cache de requête et écritures" "tout est vert" "$(php tests/test_chord_cache.php 2>&1)"
check "transposition Cb Fb E# B# et accords PDF" "tout est vert" "$(php tests/test_chords_audit.php 2>&1)"

JOURNAL=$(curl -s -b $JAR $BASE/journal)
check "journal : dépôt tracé" "deposit.create" "$JOURNAL"
check "journal : annulation dépôt tracée" "deposit.cancel" "$JOURNAL"
check "journal : récupération dépôt tracée" "deposit.retrieved" "$JOURNAL"
check "journal : mise à jour déclarée tracée" "deposit.declared_update" "$JOURNAL"
check "journal : publication d'un dépôt tracée" "song.deposit_create" "$JOURNAL"
check "journal : remplacement par un dépôt tracé" "song.deposit_replace" "$JOURNAL"
check "journal : retrait dépôt tracé" "deposit.dismiss" "$JOURNAL"
check "journal : annotation tracée" "annotation.update" "$JOURNAL"
check "journal : set tracé" "set.create" "$JOURNAL"
check "journal : édition membre tracée" "member.update" "$JOURNAL"
check "journal : invitation révoquée tracée" "invitation.revoke" "$JOURNAL"
check "journal : avatar posé tracé" "avatar.set" "$JOURNAL"
check "journal : avatar supprimé tracé" "avatar.remove" "$JOURNAL"
check "journal : lettres/couleur avatar tracées" "avatar.style" "$JOURNAL"
check "journal : rester connecté tracé" "login.remember" "$JOURNAL"
check "journal : connexion automatique tracée" "login.auto" "$JOURNAL"
check "journal : révocation jeton tracée" "remember.revoke" "$JOURNAL"
check "journal : clé enregistrée tracée" "passkey.register" "$JOURNAL"
check "journal : connexion par clé tracée" "passkey.login" "$JOURNAL"
check "journal : révocation clé tracée" "passkey.revoke" "$JOURNAL"
check "journal : impersonation début tracée" "admin.impersonate_start" "$JOURNAL"
check "journal : impersonation fin tracée" "admin.impersonate_stop" "$JOURNAL"
check "journal : bascule visibilité tracée" "song.visibility" "$JOURNAL"
check "journal : édition tracée" "song.edit" "$JOURNAL"
check "journal : restauration tracée" "song.restore" "$JOURNAL"
check "journal : doigté morceau tracé" "chord.song_fingering" "$JOURNAL"
check "journal : doigté partagé tracé" "chord.shared_fingering" "$JOURNAL"
check "journal : séparation tracée" "chord.split" "$JOURNAL"
check "journal : création sans fichier tracée" "song.create" "$JOURNAL"
check "journal : action en tant que mentionnée" "en tant que, par admin" "$JOURNAL"

# Aucune route reconnue : page 404 commune, après tous les fichiers de routes
check "adresse inconnue : 404" "404" "$(curl -s -o /tmp/inconnue.out -w '%{http_code}' -b $JAR $BASE/adresse-inconnue)"
check "adresse inconnue : page du site" "Page introuvable" "$(cat /tmp/inconnue.out)"
check "API : route inconnue" "route API inconnue" "$(curl -s -H 'X-Sync-Token: jeton-de-test-local' $BASE/api/inconnue)"

# --- Dépôt par photo : plusieurs pages réunies en un PDF ---
check "photo : contrôles et PDF assemblé" "Dépôt par photo : tout est vert" "$(php tests/test_deposit_photos.php)"
check "photo : bouton sur la page des dépôts" 'href="/deposits/photo"' "$(curl -s -b $JAR2 $BASE/deposits)"
check "photo : connexion exigée" "/login" "$(curl -s -D - -o /dev/null $BASE/deposits/photo)"
PAGE_PHOTO=$(curl -s -D - -b $JAR2 $BASE/deposits/photo)
check "photo : vignettes permises par la CSP" "img-src 'self' data: blob:" "$PAGE_PHOTO"
check "photo : CSP stricte sur les autres pages" "img-src 'self' data:;" "$(curl -s -D - -o /dev/null -b $JAR2 $BASE/deposits)"
check "photo : appareil photo du téléphone" 'capture="environment"' "$PAGE_PHOTO"
TOKEN=$(csrf $JAR2 /deposits/photo)
photo() { curl -s -b $JAR2 -H "X-CSRF-Token: $TOKEN" "$@" $BASE/deposits/photo; }
PA='photos[]=@tests/fixtures/photo-a.jpg;type=image/jpeg'
PB='photos[]=@tests/fixtures/photo-b.jpg;type=image/jpeg'
check "photo : jeton CSRF exigé" "Jeton CSRF invalide" "$(curl -s -b $JAR2 -F "$PA" -F title=x -F author=y $BASE/deposits/photo)"
check "photo : titre obligatoire" "obligatoires" "$(photo -F "$PA" -F author=y)"
check "photo : au moins une page" "Aucune photo" "$(photo -F title=x -F author=y)"
check "photo : faux JPEG refusé" "Page 2 : " "$(photo -F "$PA" -F 'photos[]=@README.md;type=image/jpeg;filename=p.jpg' -F title=x -F author=y)"
check "photo : dépôt enregistré" '"location":"/deposits"' "$(photo -F "$PB" -F "$PA" -F "title=Quai des Brumes Inventées" -F "author=Les Photographes" | sed 's#\\/#/#g')"
ID_PHOTO=$(curl -s -b $JAR2 $BASE/deposits | grep -o '/deposits/[0-9]*/download">[^<]*Quai\|/deposits/[0-9]*/download' | grep -o '[0-9]\+' | sort -n | tail -1)
curl -s -b $JAR2 -o /tmp/photo.pdf $BASE/deposits/$ID_PHOTO/download
check "photo : PDF de deux pages" "/Type /Pages /Count 2" "$(head -c 300 /tmp/photo.pdf | tr -d '\0')"
check_absent "photo : dépôt invisible des autres membres" "/Type /Pages" "$(curl -s -b $JAR3 $BASE/deposits/$ID_PHOTO/download | tr -d '\0')"
check "photo : partition similaire, choix demandé" '"location":"/deposits/confirm"' "$(photo -F "$PA" -F "title=quai des brumes inventées" -F "author=Les Photographes" | sed 's#\\/#/#g')"
CHOIX=$(curl -s -b $JAR2 $BASE/deposits/confirm)
check "photo : écran de choix" "Une partition similaire existe déjà" "$CHOIX"
check "photo : écran de choix propre au déposant" "/deposits" "$(curl -s -D - -o /dev/null -b $JAR3 $BASE/deposits/confirm | grep -i '^location')"
TOKEN=$(echo "$CHOIX" | grep -o 'name="csrf" value="[a-f0-9]*"' | head -1 | sed 's/.*value="//;s/"//')
curl -s -b $JAR2 -o /dev/null -d "csrf=$TOKEN&choice=cancel" $BASE/deposits/confirm
check "photo : choix annulé, plus rien en attente" "/deposits" "$(curl -s -D - -o /dev/null -b $JAR2 $BASE/deposits/confirm | grep -i '^location')"

# --- Lecture des photos : du navigateur au brouillon ---
check "lecture : mots, accords et photos du PDF" "Lecture des photos : tout est vert" "$(php tests/test_photo_reading.php)"
RELIRE=$BASE/deposits/$ID_PHOTO
PAGE_LECTURE=$(curl -s -b $JAR $RELIRE/relecture)
check "lecture : proposée pour un dépôt par photo" 'id="photo-read" data-url="/deposits/'$ID_PHOTO'" data-pages="2"' "$PAGE_LECTURE"
check "lecture : photos rendues dans l'ordre" "$(sha256sum < tests/fixtures/photo-b.jpg)" "$(curl -s -b $JAR $RELIRE/photos/1 | sha256sum)"
check "lecture : photo absente" "404" "$(curl -s -o /dev/null -w '%{http_code}' -b $JAR $RELIRE/photos/3)"
check "lecture : photos réservées à l'administrateur" "403" "$(curl -s -o /dev/null -w '%{http_code}' -b $JAR2 $RELIRE/photos/1)"
TOKEN=$(csrf $JAR /deposits/$ID_PHOTO/relecture)
REV=$(echo "$PAGE_LECTURE" | grep -o 'name="revision" value="[0-9]*"' | grep -o '[0-9]*')
MOTS='{"width":1800,"height":2500,"lines":[{"y":300,"h":45,"words":[{"t":"Cc","c":80,"x0":150,"x1":190}]},{"y":360,"h":45,"words":[{"t":"Bonjour","c":95,"x0":150,"x1":300},{"t":"<b>port","c":95,"x0":320,"x1":450}]}]}'
lecture() { curl -s -b "$1" -H "X-CSRF-Token: $2" -H 'Content-Type: application/json' -d "$3" $RELIRE/lecture; }
check "lecture : jeton CSRF exigé" "Jeton CSRF invalide" "$(lecture $JAR faux "{\"revision\":$REV,\"pages\":[$MOTS,$MOTS]}")"
check_absent "lecture : refusée au déposant" "location" "$(lecture $JAR2 "$(csrf $JAR2 /deposits/new)" "{\"revision\":$REV,\"pages\":[$MOTS,$MOTS]}")"
check "lecture : page manquante refusée" "incomplète" "$(lecture $JAR $TOKEN "{\"revision\":$REV,\"pages\":[$MOTS]}")"
check "lecture : brouillon changé entre-temps" "a changé pendant la lecture" "$(lecture $JAR $TOKEN "{\"revision\":99,\"pages\":[$MOTS,$MOTS]}")"
check "lecture : brouillon rempli" "/relecture" "$(lecture $JAR $TOKEN "{\"revision\":$REV,\"pages\":[$MOTS,$MOTS]}")"
PAGE_LECTURE=$(curl -s -b $JAR $RELIRE/relecture)
check "lecture : accord posé, texte échappé" '[C]Bonjour &lt;b&gt;port' "$PAGE_LECTURE"
check_absent "lecture : pas relancée une fois faite" 'id="photo-read"' "$PAGE_LECTURE"
check "lecture : correction signalée" "compris C" "$PAGE_LECTURE"
curl -s -b $JAR -o /dev/null -d "csrf=$TOKEN&action=analyse" $RELIRE/relecture
check "lecture : relancée à la demande" 'id="photo-read"' "$(curl -s -b $JAR $RELIRE/relecture)"

. tests/corbeille_edition_capo.sh
. tests/annotations.sh
. tests/ukulele.sh
. tests/langues.sh

# ---------- Liste : partitions sans texte ----------
seed_fixture_song '{"uuid":"eeeeeeee-0000-4000-8000-000000000001","title":"Texte Absent","author":"Test","lyrics":null}'
seed_fixture_song '{"uuid":"eeeeeeee-0000-4000-8000-000000000002","title":"Texte Blanc","author":"Test","lyrics":" \r\n\t\n "}'
seed_fixture_song '{"uuid":"eeeeeeee-0000-4000-8000-000000000003","title":"Texte Accords Seuls","author":"Test","lyrics":"[Am] | [C]"}'
SANS=$(page $JAR2 "/songs?texte=sans")
check "sans texte : champ absent" "Texte Absent" "$SANS"
check "sans texte : lignes vides et tabulations" "Texte Blanc" "$SANS"
check_absent "sans texte : une grille d'accords est un texte" "Texte Accords Seuls" "$SANS"
check_absent "sans texte : partition écrite masquée" "Guitare Témoin" "$SANS"
check "sans texte : choix gardé dans le formulaire" '<option value="sans" selected>' "$SANS"
check "sans texte : choix gardé par le tri du téléphone" 'sort=title_desc&amp;texte=sans' "$SANS"
check "sans texte : liste entière sans le filtre" "Guitare Témoin" "$(page $JAR2 /songs)"
SANS=$(page $JAR2 "/songs?texte=sans&q=Blanc&instrument=guitar")
check "sans texte : avec recherche et instrument" "Texte Blanc" "$SANS"
check_absent "sans texte : la recherche réduit la liste" "Texte Absent" "$SANS"
check "sans texte : aucun résultat" "Aucune partition sans texte ne correspond." "$(page $JAR2 "/songs?texte=sans&q=zzzz")"
AVEC=$(page $JAR2 "/songs?texte=avec")
check "avec texte : partition écrite" "Guitare Témoin" "$AVEC"
check "avec texte : une grille d'accords est un texte" "Texte Accords Seuls" "$AVEC"
check_absent "avec texte : champ absent masqué" "Texte Absent" "$AVEC"
check_absent "avec texte : lignes vides et tabulations masquées" "Texte Blanc" "$AVEC"
check "avec texte : choix gardé dans le formulaire" '<option value="avec" selected>' "$AVEC"
check "avec texte : choix gardé par le tri du téléphone" 'sort=title_desc&amp;texte=avec' "$AVEC"
check "filtres : aucun résultat" "Aucune partition ne correspond." "$(page $JAR2 "/songs?texte=avec&q=zzzz")"
check "sans texte : valeur illisible ignorée" "Guitare Témoin" "$(page $JAR2 "/songs?texte[]=sans")"
sql_exec "UPDATE partitions_songs SET visibility='private', owner_member_id=(SELECT member_id FROM partitions_users WHERE role='admin' ORDER BY id LIMIT 1) WHERE uuid='eeeeeeee-0000-4000-8000-000000000001'"
check_absent "sans texte : partition privée d'un autre invisible" "Texte Absent" "$(page $JAR2 "/songs?texte=sans")"

# Service worker hors-ligne servi
SW=$(curl -s $BASE/sw.js)
check "service worker présent" "var VERSION = '83'" "$SW"
check "service worker : même version que les pages" "sw.js?v=$(echo "$SW" | grep -o "var VERSION = '[0-9]*'" | grep -o '[0-9]*')" "$(curl -s $BASE/login)"
check "hors-ligne : scénarios du service worker" "Service worker : tout est vert" "$(node tests/test_service_worker.js 2>&1)"
# En-tête de compte : posé pour un membre connecté, jamais sans session
check "hors-ligne : page du set rattachée au compte" "X-Hors-Ligne-Compte: u1" "$(curl -s -D - -o /dev/null -b $JAR $BASE/sets/1)"
check_absent "hors-ligne : pas de compte sans connexion" "X-Hors-Ligne-Compte" "$(curl -s -D - -o /dev/null $BASE/sets/1)"
check "hors-ligne : bouton de préparation" 'Préparer le set hors-ligne</button>' "$(curl -s -b $JAR $BASE/sets/1)"
# Allure d'application sur téléphone : barre, onglets, badge, copies hors-ligne
APPLI=$(curl -s -b $JAR $BASE/songs)
check "appli : style et script chargés" "/assets/app.css?v=" "$APPLI"
check "appli : bouton + des partitions" 'aria-label="Ajouter une partition"' "$APPLI"
check "appli : onglet courant annoncé" 'aria-current="page"' "$APPLI"
check "appli : onglet Gestion pour l'admin" 'href="/admin"' "$APPLI"
check_absent "appli : pas d'onglet Gestion pour un membre" 'href="/admin"' "$(curl -s -b $JAR2 $BASE/songs)"
check_absent "appli : pas d'onglets sans connexion" 'href="/deposits"' "$(curl -s $BASE/login)"
check "appli : style et script gardés hors-ligne" "app.css" "$SW"
check "appli : script gardé hors-ligne" "app.js" "$SW"
check "appli : dépôts terminés" "200" "$(code -b $JAR "$BASE/deposits?finalises=seuls")"
# Vrai navigateur : seulement si Playwright est installé (absent de la CI)
if node -e "require('playwright')" 2>/dev/null; then
  OFFLINE=$(node tests/test_offline_browser.js 2>&1)
  echo "$OFFLINE"
  check "hors-ligne : vrai navigateur" "Hors-ligne navigateur : tout est vert" "$OFFLINE"
  ORDRE_NAV=$(node tests/test_set_order_browser.js 2>&1)
  echo "$ORDRE_NAV"
  check "ordre du set : vrai navigateur" "Ordre du set navigateur : tout est vert" "$ORDRE_NAV"
  IMPR_NAV=$(node tests/test_set_print_browser.js 2>&1)
  echo "$IMPR_NAV"
  check "impression du set : vrai navigateur" "Impression du set navigateur : tout est vert" "$IMPR_NAV"
  JOUER_NAV=$(node tests/test_set_play_browser.js 2>&1)
  echo "$JOUER_NAV"
  check "mode Jouer du set : vrai navigateur" "Mode Jouer du set navigateur : tout est vert" "$JOUER_NAV"
  TAILLE_NAV=$(node tests/test_play_text_size_browser.js 2>&1)
  echo "$TAILLE_NAV"
  check "taille du texte : vrai navigateur" "Taille du texte navigateur : tout est vert" "$TAILLE_NAV"
  DUREE_NAV=$(node tests/test_play_scroll_mode_browser.js 2>&1)
  echo "$DUREE_NAV"
  check "défilement selon la durée : vrai navigateur" "Défilement selon la durée navigateur : tout est vert" "$DUREE_NAV"
  MILIEU_NAV=$(node tests/test_play_center_browser.js 2>&1)
  echo "$MILIEU_NAV"
  check "mode Jouer : début et fin au milieu (navigateur)" "Début et fin au milieu navigateur : tout est vert" "$MILIEU_NAV"
  FLUIDE_NAV=$(node tests/test_play_smooth_browser.js 2>&1)
  echo "$FLUIDE_NAV"
  check "mode Jouer : défilement sans tremblement (navigateur)" "Défilement fluide navigateur : tout est vert" "$FLUIDE_NAV"
  VEILLE_NAV=$(node tests/test_play_wake_lock_browser.js 2>&1)
  echo "$VEILLE_NAV"
  check "mode Jouer : écran allumé (navigateur)" "Écran allumé navigateur : tout est vert" "$VEILLE_NAV"
  METRO_NAV=$(node tests/test_play_metronome_browser.js 2>&1)
  echo "$METRO_NAV"
  check "métronome : vrai navigateur" "Métronome navigateur : tout est vert" "$METRO_NAV"
  REP_NAV=$(node tests/test_set_songs_browser.js 2>&1)
  echo "$REP_NAV"
  check "répertoire du set : vrai navigateur" "Répertoire du set navigateur : tout est vert" "$REP_NAV"
  PHOTO_NAV=$(node tests/test_deposit_photo_browser.js 2>&1)
  echo "$PHOTO_NAV"
  check "dépôt par photo : vrai navigateur" "Dépôt par photo navigateur : tout est vert" "$PHOTO_NAV"
  LIRE_NAV=$(node tests/test_photo_reading_browser.js 2>&1)
  echo "$LIRE_NAV"
  check "lecture des photos : vrai navigateur" "Lecture des photos navigateur : tout est vert" "$LIRE_NAV"
  TEXTE_NAV=$(node tests/test_edit_text_browser.js 2>&1)
  echo "$TEXTE_NAV"
  check "mode texte : vrai navigateur" "Mode texte navigateur : tout est vert" "$TEXTE_NAV"
  CAPO_NAV=$(node tests/test_play_capo_browser.js 2>&1)
  echo "$CAPO_NAV"
  check "capo personnel : vrai navigateur" "Capo navigateur : tout est vert" "$CAPO_NAV"
  ANNOT_NAV=$(node tests/test_play_annotate_browser.js 2>&1)
  echo "$ANNOT_NAV"
  check "mode Répétition : vrai navigateur" "Mode Répétition navigateur : tout est vert" "$ANNOT_NAV"
  INSTR_NAV=$(node tests/test_play_instrument_browser.js 2>&1)
  echo "$INSTR_NAV"
  check "ukulélé et choix de l'instrument : vrai navigateur" "Instrument navigateur : tout est vert" "$INSTR_NAV"
  APPLI_NAV=$(node tests/test_app_mobile_browser.js 2>&1)
  echo "$APPLI_NAV"
  check "allure d'application : vrai navigateur" "Allure d’application navigateur : tout est vert" "$APPLI_NAV"
  LANGUE_NAV=$(node tests/test_langue_browser.js 2>&1)
  echo "$LANGUE_NAV"
  check "site en anglais : vrai navigateur" "Langues navigateur : tout est vert" "$LANGUE_NAV"
  CONTRASTE_NAV=$(node tests/test_variant_contrast_browser.js 2>&1)
  echo "$CONTRASTE_NAV"
  check "texte des variantes lisible : vrai navigateur" "Contraste des variantes navigateur : tout est vert" "$CONTRASTE_NAV"
  INDEX_NAV=$(node tests/test_alpha_index_browser.js 2>&1)
  echo "$INDEX_NAV"
  check "index alphabétique : vrai navigateur" "Index alphabétique navigateur : tout est vert" "$INDEX_NAV"
else
  echo "IGNORÉ hors-ligne, ordre, impression, mode Jouer, taille du texte, défilement selon la durée, défilement fluide, écran allumé, métronome, capo, mode Répétition, instrument, répertoire du set, dépôt et lecture par photo, mode texte, allure d'application, contraste des variantes, index alphabétique, site en anglais : vrai navigateur (Playwright absent)"
fi

echo
echo "Résultat : $PASS réussis, $FAIL échoués"
[ $FAIL -eq 0 ]
