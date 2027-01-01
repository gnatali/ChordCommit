# Mode Répétition : annotations privées et partagées, options du mode Jouer.
# Inclus par tests/run_tests.sh après corbeille_edition_capo.sh, dont il utilise
# les fonctions : $JAR (administrateur), $JAR2 (Laurent, membre 3), $JAR3 (autre membre).
AN=cccccccc-0000-4000-8000-000000000004
seed_fixture_song "{\"uuid\":\"$AN\",\"title\":\"Morceau Annoté\",\"author\":\"Test\",\"song_key\":\"G\",\"lyrics\":\"## Couplet\\n[G]Une premi[D]ère ligne[C]\\n[C]Une ligne répétée\\n\\n[G] | [D]\\n[C]Une ligne répétée\",\"owner_member_id\":3}"
an_page() { page "$1" /songs/$AN/play; }
reperes() { grep -o 'data-line="[0-9a-f]*"' <<<"$(an_page $JAR2)" | cut -d'"' -f2 | sed -n "$1p"; }
annoter_mot() { # annoter_mot JARRE LIGNE POSITION TEXTE [ID] [PARTAGÉE] : réponse, puis code
  curl -s -b "$1" -w '~%{http_code}' --data-urlencode "csrf=$(csrf "$1" /sets/new)" -d "line=$2&pos=$3&id=${5:-}&shared=${6:-0}" --data-urlencode "text=$4" $BASE/songs/$AN/play/annotations
}
an_id() { sql "SELECT MAX(id) FROM partitions_annotations WHERE song_uuid='$AN' AND body LIKE '$1%'"; }
an_texte() { sql "SELECT body FROM partitions_annotations WHERE id=$1"; }
paroles() { sql_exec "UPDATE partitions_songs SET lyrics='$1' WHERE uuid='$AN'"; }

# Migration 026, rejouée sur une base qui contient des notes personnelles.
L_UNE=$(reperes 2)
sql_exec "INSERT INTO partitions_member_notes (member_id,song_uuid,line_key,line_text,note,updated_at) VALUES (3,'$AN','$L_UNE','Une première ligne','Ancienne note','2026-12-25 10:00:00'),(3,'$AN','general','','Ancienne générale','2026-12-25 10:00:00')"
sql_exec "DROP TABLE partitions_annotations"; sql_exec "ALTER TABLE partitions_members DROP COLUMN play_display"
sql_exec "DELETE FROM partitions_schema_migrations WHERE version='026_annotations'"
check "annotations : migration rejouée" "026_annotations : appliquée" "$(php bin/migrate.php)"
P=$(an_page $JAR2)
check "annotations : ancienne note sur le premier mot de sa ligne" 'data-at="0"><span class="an" ' "$(grep -o "data-line=\"$L_UNE\".*Ancienne note" <<<"$P")"
check "annotations : ancienne note générale en haut" "Ancienne générale" "$(grep -o 'class="an-top">.*' <<<"$P" | sed 's/<div data-line.*//')"
check_absent "annotations : anciennes notes restées privées" "Ancienne" "$(an_page $JAR3)"
check "annotations : anciennes notes gardées dans leur table" "=2=" "=$(sql "SELECT COUNT(*) FROM partitions_member_notes WHERE song_uuid='$AN'")="
sql_exec "DELETE FROM partitions_annotations WHERE song_uuid='$AN'"

# Droits
L_DEUX=$(reperes 5)
check "annotations : lignes repérées, sauf la vide" "5" "$(an_page $JAR2 | grep -o 'data-line="[0-9a-f]*"' | sort -u | grep -c .)"
check "annotations : enregistrée" "~200" "$(annoter_mot $JAR2 $L_DEUX 3 "Attention <b>break</b>")"
P=$(an_page $JAR2)
check "annotations : texte échappé" "Attention &lt;b&gt;break&lt;/b&gt;" "$P"
check "annotations : dans son mot, au-dessus de l'accord" '&lt;/b&gt;</span></span><span class="ch"></span>ligne</span>' "$(grep -o "data-line=\"$L_DEUX\".*" <<<"$P")"
check_absent "annotations : privée, invisible pour un autre membre" "Attention" "$(an_page $JAR3)"
check_absent "annotations : privée, invisible pour l'administrateur" "Attention" "$(an_page $JAR)"
check_absent "annotations : absente de la fiche" "Attention" "$(page $JAR2 /songs/$AN)"
ID=$(an_id Attention)
check "annotations : privée, modification par un autre refusée" "~409" "$(annoter_mot $JAR3 $L_DEUX 3 "Piratée" $ID)"
check "annotations : privée, suppression par l'administrateur refusée" "~403" "$(annoter_mot $JAR $L_DEUX 3 "" $ID)"
check "annotations : partagée" "~200" "$(annoter_mot $JAR2 $L_DEUX 3 "Attention" $ID 1)"
P=$(an_page $JAR3)
check "annotations : partagée, vue avec son auteur" '<span class="an-who">Laurent' "$P"
check_absent "annotations : partagée, pas à lui" 'data-mine' "$P"
check "annotations : partagée, modification par un autre refusée" "~409" "$(annoter_mot $JAR3 $L_DEUX 3 "Piratée" $ID 1)"
check "annotations : partagée, suppression par un autre refusée" "~403" "$(annoter_mot $JAR3 $L_DEUX 3 "" $ID)"
check "annotations : intacte" "=Attention=" "=$(an_texte $ID)="
annoter_mot $JAR2 $L_DEUX 3 "Attention" $ID 0 > /dev/null
check_absent "annotations : partage retiré" "Attention" "$(an_page $JAR3)"
annoter_mot $JAR3 $L_DEUX 3 "À un autre" "" 1 > /dev/null
check "annotations : deux sur le même mot" "=2=" "=$(an_page $JAR2 | grep -o "data-line=\"$L_DEUX\".*" | grep -o 'class="an[ "]' | grep -c .)="
check "annotations : partagée, l'administrateur peut la supprimer" "~200" "$(annoter_mot $JAR $L_DEUX 3 "" "$(an_id 'À un autre')")"
check_absent "annotations : supprimée" "À un autre" "$(an_page $JAR3)"
sql_exec "UPDATE partitions_songs SET visibility='private' WHERE uuid='$AN'"
check "annotations : partition privée d'un autre refusée" "~404" "$(annoter_mot $JAR3 general 0 "Intrus")"
sql_exec "UPDATE partitions_songs SET visibility='public' WHERE uuid='$AN'"

# Position : elle tient au mot, pas aux accords
check "annotations : au milieu d'un mot coupé par un accord" "~200" "$(annoter_mot $JAR2 $L_UNE 8 "Doucement")"
check "annotations : au-dessus de la syllabe" 'Doucement</span></span><span class="ch">D</span>ère</span>' "$(an_page $JAR2)"
annoter_mot $JAR2 $L_UNE 16 "Fin de ligne" > /dev/null
check "annotations : sur l'accord de fin de ligne" 'Fin de ligne</span></span><span class="ch">C</span>&nbsp;' "$(an_page $JAR2)"
L_ACCORDS=$(reperes 4); annoter_mot $JAR2 $L_ACCORDS 1 "Deux fois" > /dev/null
check "annotations : sur un accord sans paroles" 'Deux fois</span></span>D</span>' "$(an_page $JAR2)"
annoter_mot $JAR2 $L_ACCORDS 99 "Trop loin" > /dev/null
check "annotations : position au-delà de la ligne ramenée au bout" "=1=" "=$(sql "SELECT char_pos FROM partitions_annotations WHERE id=$(an_id 'Trop loin')")="
annoter_mot $JAR2 $L_ACCORDS 0 "" "$(an_id 'Trop loin')" > /dev/null
check "annotations : en haut" "~200" "$(annoter_mot $JAR2 general 0 "Guitare en open de sol")"
check "annotations : en haut de la partition" 'data-duration=""><div id="sheet-text"><div class="an-top"><span class="an"' "$(an_page $JAR2)"
poster $JAR2 /songs/$AN/capo -d "capo=3&item=0" > /dev/null
check "annotations : gardées avec un autre capo" 'Doucement</span></span><span class="ch">B</span>ère</span>' "$(an_page $JAR2)"
check "annotations : gardées avec un autre capo, ligne d'accords" 'Deux fois</span></span>B</span>' "$(an_page $JAR2)"
ASET=$(nouveau_set $JAR2 "Set annoté" shared ""); ALIGNE=$(ajouter_au_set $JAR2 $ASET $AN)
check "annotations : suivent le morceau dans les sets" "Doucement" "$(page $JAR2 "/songs/$AN/play?set=$ASET&item=$ALIGNE")"
paroles "[C]Une ligne répétée
Nouvelle ligne
[Am]Une première li[D]gne
[G] | [D]
[C]Une ligne répétée"
P=$(an_page $JAR2)
check "annotations : ligne déplacée, accords changés, mot recollé" 'Doucement</span></span><span class="ch"></span>première</span>' "$(grep -o "data-line=\"$L_UNE\".*" <<<"$P")"
check "annotations : accord de fin retiré, dernier mot" 'Fin de ligne</span></span><span class="ch">' "$(grep -o "data-line=\"$L_UNE\".*" <<<"$P")"
check_absent "annotations : rien à replacer" "À replacer" "$P"
paroles "[G]Une ligne réécrite"
P=$(an_page $JAR2)
check "annotations : ligne réécrite, à replacer" "À replacer, était sur « Une première ligne »" "$P"
check "annotations : aucune perdue" "=5=" "=$(grep -o 'class="an[ "]' <<<"$P" | grep -c .)="
ID=$(an_id Doucement)
check "annotations : à replacer, texte modifiable sur place" "À replacer" "$(annoter_mot $JAR2 $L_UNE 8 "Doucement ici" $ID)"
L_NEUVE=$(reperes 1)
check "annotations : replacée" "~200" "$(annoter_mot $JAR2 $L_NEUVE 3 "Doucement ici" $ID)"
check "annotations : replacée sur son nouveau mot" 'Doucement ici</span></span><span class="ch"></span>ligne' "$(an_page $JAR2)"
check "annotations : ligne disparue refusée" "~409" "$(annoter_mot $JAR2 $L_DEUX 0 "Perdue")"
check "annotations : trop longue refusée" "~422" "$(annoter_mot $JAR2 general 0 "$(printf 'x%.0s' {1..501})")"
check "annotations : 500 caractères accentués acceptés" "~200" "$(annoter_mot $JAR3 general 0 "$(printf 'é%.0s' {1..500})")"
check "annotations : vide refusée" "~422" "$(annoter_mot $JAR2 general 0 "")"
check "annotations : effacée" "~200" "$(annoter_mot $JAR2 general 0 "" "$(an_id Guitare)")"
check_absent "annotations : effacée, plus affichée" "Guitare en open" "$(an_page $JAR2)"

# Administrateur « en tant que »
annoter_mot $JAR2 general 0 "Pour tous" "" 1 > /dev/null
poster $JAR /admin/members/3/impersonate -c $JAR > /dev/null
P=$(an_page $JAR)
check "annotations : administrateur « en tant que »" "en tant que" "$P"
check_absent "annotations : privées cachées « en tant que »" "Doucement ici" "$P"
check "annotations : partagées visibles « en tant que »" "Pour tous" "$P"
check_absent "annotations : pas de mode Répétition « en tant que »" 'id="rehearse-btn"' "$P"
check_absent "annotations : pas de mode Répétition sur la fiche « en tant que »" '#repeter' "$(page $JAR /songs/$AN)"
check "annotations : écriture refusée « en tant que »" "~403" "$(annoter_mot $JAR general 0 "Intrus")"
poster $JAR /logout -c $JAR > /dev/null
check "annotations : mode Répétition depuis la fiche" "/songs/$AN/play#repeter" "$(page $JAR2 /songs/$AN)"
check "annotations : sans CSRF refusé" "419" "$(code -b $JAR2 -d "line=general&text=x" $BASE/songs/$AN/play/annotations)"
check "annotations : connexion exigée" "302" "$(code -d "line=general&text=x" $BASE/songs/$AN/play/annotations)"

# Options du mode Jouer
check "affichage : tout, par défaut" '<body class="play an-labels">' "$(an_page $JAR2)"
check "affichage : accords masqués" "200" "$(poster $JAR2 /profile/play-display -d "display=no-chords")"
check "affichage : gardé au profil" '<body class="play no-chords an-labels">' "$(an_page $JAR2)"
check "affichage : propre à chaque membre" '<body class="play an-labels">' "$(an_page $JAR3)"
check "affichage : inconnu refusé" "422" "$(poster $JAR2 /profile/play-display -d "display=rien")"
poster $JAR2 /profile/play-display -d "display=all" > /dev/null
MOI=$(sql "SELECT display_name FROM partitions_members WHERE id=3")
profil_style() { sql "SELECT play_annotation_style FROM partitions_members WHERE id=3"; }
poster $JAR2 /profile --data-urlencode "display_name=$MOI" -d "play_annotation_style=inline" > /dev/null
check "annotations : texte dans la ligne, choisi au profil" '<body class="play">' "$(an_page $JAR2)"
check "annotations : choix coché dans le profil" 'value="inline" checked' "$(page $JAR2 /profile)"
poster $JAR2 /profile --data-urlencode "display_name=$MOI" -d "play_annotation_style=autre" > /dev/null
check "annotations : présentation inconnue ignorée" "inline" "$(profil_style)"
poster $JAR2 /profile --data-urlencode "display_name=$MOI" -d "play_annotation_style=labels" > /dev/null
check "annotations : présentation enregistrée depuis le menu" "200" "$(poster $JAR2 /profile/play-annotation-style -d "style=inline")"
check "annotations : choix du menu gardé au profil" "inline" "$(profil_style)"
check "annotations : présentation inconnue refusée" "422" "$(poster $JAR2 /profile/play-annotation-style -d "style=autre")"
poster $JAR2 /profile/play-annotation-style -d "style=labels" > /dev/null
check "annotations : étiquettes de nouveau" 'an-labels' "$(an_page $JAR2)"

poster $JAR2 /sets/$ASET/items/$ALIGNE/remove > /dev/null
poster $JAR2 /songs/$AN/trash > /dev/null; poster $JAR /songs/$AN/purge > /dev/null
check "annotations : effacées avec la partition" "=0=" "=$(sql "SELECT (SELECT COUNT(*) FROM partitions_annotations WHERE song_uuid='$AN')+(SELECT COUNT(*) FROM partitions_member_notes WHERE song_uuid='$AN')+(SELECT COUNT(*) FROM partitions_member_capos WHERE song_uuid='$AN')")="
