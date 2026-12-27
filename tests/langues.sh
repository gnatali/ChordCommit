# Langue du site et des e-mails, par membre (migration 028).
# Inclus par tests/run_tests.sh après ukulele.sh, dont il utilise les fonctions :
# $JAR (administrateur), $JAR2 (Laurent, membre 3), $JAR3 (autre membre).
langue_de() { sql "SELECT language FROM partitions_members WHERE id=$1"; }
LAU=$(sql "SELECT display_name FROM partitions_members WHERE id=3")
LAU_MAIL=$(sql "SELECT email FROM partitions_users WHERE member_id=3")
ADM=$(sql "SELECT member_id FROM partitions_users WHERE email='admin@example.fr'")
ADM_NOM=$(sql "SELECT display_name FROM partitions_members WHERE id=$ADM")

sql_exec "ALTER TABLE partitions_members DROP COLUMN language"
check "langues : site utilisable avant la migration" '<html lang="fr">' "$(page $JAR2 /profile)"
check "langues : profil enregistré avant la migration" "302" "$(poster $JAR2 /profile --data-urlencode "display_name=$LAU" -d "language=fr")"
sql_exec "DELETE FROM partitions_schema_migrations WHERE version='028_member_language'"
check "langues : migration rejouée" "028_member_language : appliquée" "$(php bin/migrate.php)"
check "langues : membres existants en français" "fr" "$(langue_de 3)"

poster $JAR2 /profile --data-urlencode "display_name=$LAU" -d "language=en" > /dev/null
check "langues : anglais gardé au profil" "en" "$(langue_de 3)"
P=$(page $JAR2 /profile)
check "langues : page en anglais" '<html lang="en">' "$P"
check "langues : textes en anglais" "My profile" "$P"
check "langues : choix affiché" 'value="en" lang="en" selected' "$P"
check "langues : texte des scripts chargé" "/assets/lang.js?v=" "$P"
check "langues : mode Jouer en anglais" '<html lang="en">' "$(page $JAR2 /songs/$(sql "SELECT MIN(uuid) FROM partitions_songs WHERE visibility='public' AND deleted_at IS NULL")/play)"
check "langues : l'administrateur reste en français" '<html lang="fr">' "$(page $JAR /profile)"
poster $JAR2 /profile --data-urlencode "display_name=$LAU" -d "language=../en" > /dev/null
check "langues : langue inconnue ignorée" "en" "$(langue_de 3)"
poster $JAR2 /profile --data-urlencode "display_name=$LAU" > /dev/null
check "langues : champ absent, langue gardée" "en" "$(langue_de 3)"
check "langues : lang= sans effet une fois connecté" '<html lang="en">' "$(page $JAR2 '/profile?lang=fr')"
poster $JAR /admin/members/3/impersonate -c $JAR > /dev/null
check "langues : « en tant que » dans la langue du membre" '<html lang="en">' "$(page $JAR /profile)"
poster $JAR /logout -c $JAR > /dev/null
check "langues : retour de l'administrateur au français" '<html lang="fr">' "$(page $JAR /profile)"

# Visiteurs
VIS=/tmp/cookies-visiteur.txt; rm -f $VIS
check "langues : visiteur sans préférence, français" '<html lang="fr">' "$(curl -s $BASE/login)"
P=$(curl -s -H 'Accept-Language: en-GB,en;q=0.9,fr;q=0.5' $BASE/login)
check "langues : visiteur, langue du navigateur" '<html lang="en">' "$P"
check "langues : lien vers l'autre langue" 'href="/login?lang=fr"' "$P"
check "langues : visiteur, lien de choix" '<html lang="en">' "$(curl -s -c $VIS "$BASE/login?lang=en")"
check "langues : visiteur, choix gardé" '<html lang="en">' "$(curl -s -b $VIS -H 'Accept-Language: fr' $BASE/forgot)"
check "langues : lang= inconnue sans effet" '<html lang="fr">' "$(curl -s "$BASE/login?lang=de")"
check "langues : adresse échappée dans les liens" 'x=%22%3E%3Cb' "$(curl -s "$BASE/login?x=%22%3E%3Cb")"
curl -s -b $VIS -c $VIS -o /dev/null -d "csrf=$(csrf $VIS /login)&email=admin@example.fr&password=faux" $BASE/login
check "langues : erreur de connexion en anglais" '<html lang="en">' "$(curl -s -b $VIS -c $VIS $BASE/login)"

# E-mails : langue du destinataire, pas de l'expéditeur
marque() { wc -l < storage/mail.log; }
depuis() { tail -n "+$(($1 + 1))" storage/mail.log; }
sql_exec "DELETE FROM partitions_reset_requests" # limite de demandes atteinte plus haut
F=/tmp/cookies-oubli-fr.txt; rm -f $F
N=$(marque)
curl -s -o /dev/null -b $F -c $F -d "csrf=$(csrf $F /forgot)&email=$LAU_MAIL" $BASE/forgot
check "langues : mot de passe oublié, e-mail en anglais" "password" "$(depuis $N)"
check_absent "langues : mot de passe oublié, sans français" "mot de passe" "$(depuis $N)"

poster $JAR /admin/members -d "display_name=Emily" -d "language=en" > /dev/null
EMI=$(sql "SELECT id FROM partitions_members WHERE display_name='Emily'")
check "langues : membre créé en anglais" "en" "$(langue_de $EMI)"
N=$(marque)
poster $JAR /admin/members/$EMI/invite -d "email=emily@example.fr" > /dev/null
check "langues : invitation en anglais" "invit" "$(depuis $N)"
check_absent "langues : invitation sans français" "Bonjour" "$(depuis $N)"
JETON=$(depuis $N | grep -o 'invite?token=[a-f0-9]*' | tail -1 | cut -d= -f2)
check "langues : page d'invitation dans la langue du membre" '<html lang="en">' "$(curl -s -H 'Accept-Language: fr' "$BASE/invite?token=$JETON")"
E=/tmp/cookies-emily.txt; rm -f $E
curl -s -o /dev/null -b $E -c $E "$BASE/invite?token=$JETON&lang=fr"
curl -s -o /dev/null -b $E -c $E -d "csrf=$(csrf $E "/invite?token=$JETON")&token=$JETON&password=motdepasse-emily" $BASE/invite
check "langues : langue choisie sur la page d'invitation gardée" "fr" "$(langue_de $EMI)"
poster $JAR /admin/members/$EMI/edit -d "display_name=Emily" -d "active=1" -d "language=en" > /dev/null
check "langues : changée par l'administrateur" "en" "$(langue_de $EMI)"
poster $JAR /admin/members/$EMI/edit -d "display_name=Emily" -d "active=1" > /dev/null
check "langues : fiche du membre sans langue, gardée" "en" "$(langue_de $EMI)"

# Dépôt d'un membre anglophone : administrateur prévenu en français, membre en anglais
N=$(marque)
curl -s -b $JAR2 -o /dev/null -F "csrf=$(csrf $JAR2 /deposits/new)" -F "file=@tests/fixtures/partition-traitement-texte.docx;type=$DOCX_TYPE" -F "title=English Deposit" -F "author=Test" $BASE/deposits/new
check "langues : administrateur prévenu en français" "Nouveau dépôt" "$(depuis $N)"
LDEP=$(sql "SELECT MAX(id) FROM partitions_deposits")
N=$(marque)
P=$(curl -s -b $JAR -c $JAR $BASE/deposits/$LDEP/relecture)
relire $LDEP create "$P" title="English Deposit" author="Test" "lyrics=[C]Hello" > /dev/null
check "langues : déposant prévenu en anglais" "English Deposit" "$(depuis $N)"
check_absent "langues : déposant, sans français" "a été relue" "$(depuis $N)"
check "langues : API en français" "jeton invalide" "$(curl -s -H 'Accept-Language: en' $BASE/api/sync/deposits)"

# Laurent revient au français
poster $JAR2 /profile --data-urlencode "display_name=$LAU" -d "language=fr" > /dev/null
check "langues : retour au français" "Mon profil" "$(page $JAR2 /profile)"
