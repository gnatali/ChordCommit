<?php
declare(strict_types=1);

// Socle commun : configuration, base de données, session, CSRF, journal, e-mails.

define('APP_ROOT', dirname(__DIR__));
require_once __DIR__ . '/i18n.php';

function config(): array
{
    static $cfg = null;
    if ($cfg === null) {
        $file = APP_ROOT . '/config.php';
        if (!is_file($file)) {
            http_response_code(500);
            exit('Configuration absente : copier config.example.php en config.php.');
        }
        $cfg = require $file;
    }
    return $cfg;
}

function db(): PDO
{
    static $pdo = null;
    if ($pdo === null) {
        $cfg = config();
        $pdo = new PDO($cfg['db_dsn'], $cfg['db_user'] ?? null, $cfg['db_password'] ?? null, [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ]);
        if (str_starts_with($cfg['db_dsn'], 'sqlite:')) {
            $pdo->exec('PRAGMA foreign_keys = ON');
        }
    }
    return $pdo;
}

function is_sqlite(): bool
{
    return str_starts_with(config()['db_dsn'], 'sqlite:');
}

/**
 * Exécute les écritures de $work d'un seul tenant : tout est validé, ou
 * rien ne l'est si l'une échoue. Ne jamais appeler redirect() ou exit
 * dans $work : la transaction serait annulée à la fin du script.
 */
function in_transaction(callable $work): mixed
{
    db()->beginTransaction();
    try {
        $result = $work();
        db()->commit();
        return $result;
    } catch (Throwable $e) {
        if (db()->inTransaction()) {
            db()->rollBack();
        }
        throw $e;
    }
}

function now(): string
{
    return date('Y-m-d H:i:s');
}

function e(?string $s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
}

/**
 * Aide contextuelle (?) : le texte d'aide vit dans une bulle, plus dans
 * le flux de la page (décision Guillaume 22/12/2026, POC validé).
 * Un toucher ouvre, second toucher / toucher extérieur / Échap ferme,
 * bulle toujours dans le viewport (voir hints_js()).
 */
function hint_html(string $label, string $text): string
{
    return '<span class="hint"><button type="button" class="hint-btn"'
        . ' aria-expanded="false" aria-label="' . t('Aide :') . ' ' . e($label) . '">?</button>'
        . '<span class="hint-pop" role="tooltip">' . e($text) . '</span></span>';
}

/** Script global des hints (?) et des blocs dépliables (délégation :
 *  fonctionne aussi pour le HTML régénéré en arrière-plan). */
function hints_js(): string
{
    return <<<'JS'
<script>(function(){
"use strict";
function hints(){return Array.prototype.slice.call(document.querySelectorAll(".hint"));}
function closeHints(except){
  hints().forEach(function(h){
    if(h!==except){
      h.classList.remove("open","hover-open");
      var b=h.querySelector(".hint-btn");
      if(b)b.setAttribute("aria-expanded","false");
    }
  });
}
function placePop(hint){
  var btn=hint.querySelector(".hint-btn"),pop=hint.querySelector(".hint-pop");
  if(!btn||!pop)return;
  var margin=12,gap=10;
  var width=Math.min(320,window.innerWidth-margin*2);
  pop.style.width=width+"px";
  var r=btn.getBoundingClientRect();
  var left=Math.max(margin,Math.min(r.left+r.width/2-width/2,
                                    window.innerWidth-margin-width));
  var height=pop.offsetHeight;
  var top=r.bottom+gap;
  var above=top+height>window.innerHeight-margin&&r.top-gap-height>=margin;
  if(above)top=r.top-gap-height;
  pop.classList.toggle("above",above);
  pop.style.left=left+"px";
  pop.style.top=top+"px";
  var arrow=Math.max(16,Math.min(r.left+r.width/2-left,width-16));
  pop.style.setProperty("--arrow-left",arrow+"px");
}
function refreshOpen(){
  hints().forEach(function(h){
    if(h.classList.contains("open")||h.classList.contains("hover-open"))placePop(h);
  });
}
window.addEventListener("resize",refreshOpen);
window.addEventListener("scroll",refreshOpen,true);
// Un toucher/clic ouvre, second ou extérieur ferme. Le focus n'ouvre pas :
// sur mobile focus+clic se succèdent au même toucher (double toucher du POC).
// preventDefault : un (?) dans un <label> ne doit ni cocher ni focaliser.
document.addEventListener("click",function(e){
  var btn=e.target.closest?e.target.closest(".hint-btn"):null;
  if(btn){
    e.preventDefault();e.stopPropagation();
    var hint=btn.closest(".hint");
    var willOpen=!hint.classList.contains("open");
    closeHints(hint);
    hint.classList.remove("hover-open");
    hint.classList.toggle("open",willOpen);
    btn.setAttribute("aria-expanded",willOpen?"true":"false");
    if(willOpen)placePop(hint);
    return;
  }
  if(!(e.target.closest&&e.target.closest(".hint-pop")))closeHints();
});
// Aperçu au survol, souris réelle uniquement (pointerType vérifié :
// un toucher émet aussi des événements souris émulés).
document.addEventListener("pointerover",function(e){
  if(e.pointerType!=="mouse")return;
  if(!window.matchMedia("(hover: hover) and (pointer: fine)").matches)return;
  var hint=e.target.closest?e.target.closest(".hint"):null;
  if(hint&&!hint.classList.contains("open")
     &&!hint.classList.contains("hover-open")){
    closeHints(hint);
    hint.classList.add("hover-open");
    placePop(hint);
  }
});
document.addEventListener("pointerout",function(e){
  if(e.pointerType!=="mouse")return;
  var hint=e.target.closest?e.target.closest(".hint"):null;
  if(hint&&!(e.relatedTarget&&hint.contains(e.relatedTarget))){
    hint.classList.remove("hover-open");
  }
});
document.addEventListener("keydown",function(e){
  if(e.key==="Escape")closeHints();
});
// Blocs dépliables : fermés par défaut à chaque ouverture de page
// (aucune mémorisation), bouton Déplier/Replier avec chevron.
document.addEventListener("click",function(e){
  var toggle=e.target.closest?e.target.closest(".block-toggle"):null;
  if(!toggle)return;
  var block=toggle.closest(".collapsible-block");
  var fields=block?block.querySelector(".collapsible-fields"):null;
  if(!block||!fields)return;
  var open=block.classList.toggle("open");
  fields.hidden=!open;
  toggle.setAttribute("aria-expanded",open?"true":"false");
  var word=toggle.querySelector(".toggle-word");
  if(word)word.textContent=open?T("Replier"):T("Déplier");
  closeHints();
});
})();
</script>
JS;
}


function redirect(string $path): never
{
    header('Location: ' . $path);
    exit;
}

/**
 * En-têtes de sécurité communs à toutes les réponses PHP. Envoyés ici et
 * non dans public/.htaccess, que le déploiement ne remplace jamais.
 * Les scripts et styles des pages étant en ligne, la CSP doit garder
 * 'unsafe-inline' ; elle bloque les ressources, envois et cadres externes.
 */
function security_headers(array $cfg): array
{
    $headers = [
        'Content-Security-Policy' => "default-src 'self'; script-src 'self' 'unsafe-inline'; "
            . "style-src 'self' 'unsafe-inline'; img-src 'self' data:; object-src 'none'; "
            . "base-uri 'self'; form-action 'self'; frame-ancestors 'none'",
        'X-Content-Type-Options' => 'nosniff',
        'X-Frame-Options' => 'DENY',
        // Les liens /reset et /invite portent un jeton : jamais transmis ailleurs.
        'Referrer-Policy' => 'same-origin',
        'Permissions-Policy' => 'camera=(), microphone=(), geolocation=()',
    ];
    if ($cfg['cookie_secure'] ?? true) {
        // Site déclaré en HTTPS : 30 jours, sans engager les sous-domaines.
        $headers['Strict-Transport-Security'] = 'max-age=2592000';
    }
    return $headers;
}

function send_security_headers(): void
{
    header_remove('X-Powered-By');
    foreach (security_headers(config()) as $name => $value) {
        header($name . ': ' . $value);
    }
}

/**
 * Script qui rouvre la page en HTTPS si elle a été chargée en HTTP : le
 * navigateur y refuse les cookies « Secure », donc aucune session ne tient et
 * tout formulaire finit en « Jeton CSRF invalide ».
 * Fait dans la page et non par une redirection serveur : derrière le
 * répartiteur OVH, PHP ne sait pas de façon fiable si la visite est en HTTPS,
 * et une erreur ferait boucler tout le site. Le navigateur, lui, le sait.
 */
function https_upgrade_js(array $cfg): string
{
    if (!($cfg['cookie_secure'] ?? true)) {
        return ''; // site volontairement en HTTP (tests, développement)
    }
    return '<script>if(location.protocol==="http:"){location.replace("https://"+location.host'
        . '+location.pathname+location.search+location.hash);}</script>';
}

function start_session(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'secure'   => (bool)(config()['cookie_secure'] ?? true),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

/** Empreinte du mot de passe gardée en session (jamais le haché lui-même). */
function password_fingerprint(string $passwordHash): string
{
    return hash('sha256', $passwordHash);
}

/**
 * Ouvre la session d'un compte, quelle que soit la voie de connexion.
 * $passwordHash est celui lu au moment de l'authentification : dès que le
 * mot de passe change, current_user() refuse toutes les sessions d'avant.
 */
function open_user_session(int $userId, string $passwordHash): void
{
    start_session();
    session_regenerate_id(true);
    unset($_SESSION['impersonated_member_id'], $_SESSION['impersonator_name'],
          $_SESSION['impersonated_name']);
    $_SESSION['user_id'] = $userId;
    $_SESSION['password_fingerprint'] = password_fingerprint($passwordHash);
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
    // Langue du compte : la réponse en cours et, plus tard, la page de connexion.
    $st = db()->prepare('SELECT member_id FROM partitions_users WHERE id = ?');
    $st->execute([$userId]);
    save_language_cookie(language(member_language((int)$st->fetchColumn())));
}

function csrf_token(): string
{
    start_session();
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf'];
}

function csrf_field(): string
{
    return '<input type="hidden" name="csrf" value="' . e(csrf_token()) . '">';
}

function csrf_check(): void
{
    start_session();
    if (!hash_equals($_SESSION['csrf'] ?? '', $_POST['csrf'] ?? '')) {
        http_response_code(419);
        exit(https_upgrade_js(config()) . t('Jeton CSRF invalide, rechargez la page.'));
    }
}

function flash(string $msg): void
{
    start_session();
    $_SESSION['flash'] = $msg;
}

function take_flash(): ?string
{
    start_session();
    $msg = $_SESSION['flash'] ?? null;
    unset($_SESSION['flash']);
    return $msg;
}

// ---------- « Rester connecté » : jeton persistant ----------
// Cookie sélecteur:validateur (90 jours, HttpOnly/Secure/SameSite=Lax).
// En base : sélecteur + empreinte SHA-256 du validateur, jamais le jeton
// en clair. Rotation du validateur à chaque usage, comparaison à temps
// constant, révocation à la déconnexion et au changement de mot de passe.
const REMEMBER_COOKIE = 'partitions_remember';
const REMEMBER_LIFETIME = 90 * 24 * 3600;
// Délai pendant lequel le validateur d'avant rotation reste accepté :
// réponse perdue (réseau faible) ou onglets rouverts en même temps.
const REMEMBER_GRACE = 60;

function remember_cookie_params(int $expires): array
{
    return [
        'expires'  => $expires,
        'path'     => '/',
        'secure'   => (bool)(config()['cookie_secure'] ?? true),
        'httponly' => true,
        'samesite' => 'Lax',
    ];
}

function set_remember_cookie(string $value, int $expires): void
{
    setcookie(REMEMBER_COOKIE, $value, remember_cookie_params($expires));
    $_COOKIE[REMEMBER_COOKIE] = $value;
}

function clear_remember_cookie(): void
{
    setcookie(REMEMBER_COOKIE, '', remember_cookie_params(time() - 3600));
    unset($_COOKIE[REMEMBER_COOKIE]);
}

/** Allonge le cookie de session PHP à 90 jours (cas « rester connecté »). */
function extend_session_cookie(): void
{
    start_session();
    setcookie(session_name(), session_id(), remember_cookie_params(time() + REMEMBER_LIFETIME));
}

/** Émet un jeton persistant pour ce compte et pose le cookie. */
function issue_remember_token(int $userId): void
{
    $selector = bin2hex(random_bytes(12));
    $validator = bin2hex(random_bytes(32));
    $expires = time() + REMEMBER_LIFETIME;
    db()->prepare(
        'INSERT INTO partitions_remember_tokens
            (user_id, selector, validator_hash, expires_at, last_used_at, user_agent, created_at)
         VALUES (?, ?, ?, ?, ?, ?, ?)'
    )->execute([$userId, $selector, hash('sha256', $validator),
                date('Y-m-d H:i:s', $expires), now(),
                mb_substr($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 255), now()]);
    set_remember_cookie($selector . ':' . $validator, $expires);
    extend_session_cookie();
    journal($userId, 'login.remember', 'user', $userId,
            ['expires_at' => date('Y-m-d H:i:s', $expires)]);
}

/** Sélecteur du cookie courant, ou null si absent/mal formé. */
function remember_cookie_parts(): ?array
{
    $raw = $_COOKIE[REMEMBER_COOKIE] ?? '';
    if (!preg_match('/^([a-f0-9]{24}):([a-f0-9]{64})$/', $raw, $m)) {
        return null;
    }
    return [$m[1], $m[2]];
}

/** Révoque le jeton du cookie courant (déconnexion) et efface le cookie. */
function revoke_remember_token_current(string $reason = 'logout'): void
{
    $parts = remember_cookie_parts();
    if ($parts !== null) {
        $st = db()->prepare('SELECT user_id FROM partitions_remember_tokens WHERE selector = ?');
        $st->execute([$parts[0]]);
        $row = $st->fetch();
        db()->prepare('DELETE FROM partitions_remember_tokens WHERE selector = ?')
            ->execute([$parts[0]]);
        if ($row) {
            journal((int)$row['user_id'], 'remember.revoke', 'user', $row['user_id'],
                    ['reason' => $reason]);
        }
    }
    clear_remember_cookie();
}

/** Révoque tous les jetons d'un compte (mot de passe changé, désactivation). */
function revoke_all_remember_tokens(int $userId, string $reason): void
{
    $st = db()->prepare('DELETE FROM partitions_remember_tokens WHERE user_id = ?');
    $st->execute([$userId]);
    if ($st->rowCount() > 0) {
        journal($userId, 'remember.revoke', 'user', $userId,
                ['reason' => $reason, 'count' => $st->rowCount()]);
    }
    // Si le cookie courant vise ce compte, l'effacer aussi.
    $parts = remember_cookie_parts();
    if ($parts !== null) {
        $check = db()->prepare('SELECT COUNT(*) c FROM partitions_remember_tokens WHERE selector = ?');
        $check->execute([$parts[0]]);
        if ((int)$check->fetch()['c'] === 0) {
            clear_remember_cookie();
        }
    }
}

/**
 * Connexion automatique par cookie persistant quand la session est absente
 * ou expirée. Valide, fait tourner le validateur, ouvre la session.
 * Jeton falsifié/expiré ou compte désactivé : refus + révocation.
 */
function try_remember_login(): ?array
{
    $parts = remember_cookie_parts();
    if ($parts === null) {
        if (!empty($_COOKIE[REMEMBER_COOKIE])) {
            clear_remember_cookie(); // cookie mal formé
        }
        return null;
    }
    [$selector, $validator] = $parts;
    $st = db()->prepare(
        'SELECT t.*, u.disabled_at, u.password_hash FROM partitions_remember_tokens t
           JOIN partitions_users u ON u.id = t.user_id
          WHERE t.selector = ?'
    );
    $st->execute([$selector]);
    $token = $st->fetch();
    if (!$token) {
        clear_remember_cookie();
        return null;
    }
    $userId = (int)$token['user_id'];
    $presentedHash = hash('sha256', $validator);
    $isCurrent = hash_equals($token['validator_hash'], $presentedHash);
    $inGrace = !$isCurrent
        && hash_equals((string)($token['previous_validator_hash'] ?? ''), $presentedHash)
        && (string)($token['rotated_at'] ?? '') >= date('Y-m-d H:i:s', time() - REMEMBER_GRACE);
    if (!$isCurrent && !$inGrace) {
        // Sélecteur connu, validateur faux : vol possible, tout révoquer.
        revoke_all_remember_tokens($userId, 'validator_mismatch');
        clear_remember_cookie();
        return null;
    }
    if ($token['expires_at'] < now()) {
        db()->prepare('DELETE FROM partitions_remember_tokens WHERE id = ?')->execute([$token['id']]);
        journal($userId, 'remember.revoke', 'user', $userId, ['reason' => 'expired']);
        clear_remember_cookie();
        return null;
    }
    if (!empty($token['disabled_at'])) {
        revoke_all_remember_tokens($userId, 'account_disabled');
        clear_remember_cookie();
        return null;
    }
    // Rotation : nouveau validateur, expiration repoussée de 90 jours.
    // Conditionnée au validateur lu : de deux requêtes simultanées, une
    // seule fait tourner le jeton, l'autre passe par le délai de grâce.
    $rotated = false;
    if ($isCurrent) {
        $newValidator = bin2hex(random_bytes(32));
        $expires = time() + REMEMBER_LIFETIME;
        $st = db()->prepare(
            'UPDATE partitions_remember_tokens
                SET validator_hash = ?, previous_validator_hash = ?, rotated_at = ?,
                    expires_at = ?, last_used_at = ?, user_agent = ?
              WHERE id = ? AND validator_hash = ?'
        );
        $st->execute([hash('sha256', $newValidator), $presentedHash, now(),
                      date('Y-m-d H:i:s', $expires), now(),
                      mb_substr($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 255),
                      $token['id'], $presentedHash]);
        $rotated = $st->rowCount() === 1;
    }
    open_user_session($userId, $token['password_hash']);
    if ($rotated) {
        set_remember_cookie($selector . ':' . $newValidator, $expires);
        extend_session_cookie();
    } else {
        // Délai de grâce : jeton indépendant, pour que le cookie de l'autre
        // réponse reste valable quel que soit leur ordre d'arrivée.
        issue_remember_token($userId);
    }
    db()->prepare('UPDATE partitions_users SET last_login_at = ? WHERE id = ?')
        ->execute([now(), $userId]);
    journal($userId, 'login.auto', 'user', $userId, []);
    return current_user();
}

// ---------- Mot de passe oublié : limitation et purge ----------
// Fenêtre égale à la durée de vie d'un lien : qui atteint la limite par
// e-mail a déjà reçu des liens encore valables.
const RESET_LIFETIME = 3600;
const RESET_MAX_PER_EMAIL = 3;
const RESET_MAX_PER_IP = 20;

/** Supprime les jetons de réinitialisation expirés, utilisés ou non. */
function purge_password_resets(): void
{
    db()->prepare('DELETE FROM partitions_password_resets WHERE expires_at < ?')
        ->execute([now()]);
}

/** Crée un jeton de réinitialisation et retourne sa valeur en clair. */
function issue_password_reset(int $userId): string
{
    purge_password_resets();
    $token = bin2hex(random_bytes(32));
    db()->prepare('INSERT INTO partitions_password_resets (user_id, token_hash, expires_at, created_at)
                   VALUES (?,?,?,?)')
        ->execute([$userId, hash('sha256', $token),
                   date('Y-m-d H:i:s', time() + RESET_LIFETIME), now()]);
    return $token;
}

/**
 * Compte une demande /forgot ; false si la limite est atteinte. Toute
 * adresse est comptée, connue ou non : le refus ne révèle aucun compte.
 * La demande est inscrite avant d'être comptée, pour que des envois
 * simultanés ne passent pas ensemble ; un refus ne prolonge pas l'attente.
 */
function allow_reset_request(string $email, string $ip): bool
{
    $since = date('Y-m-d H:i:s', time() - RESET_LIFETIME);
    db()->prepare('DELETE FROM partitions_reset_requests WHERE requested_at < ?')
        ->execute([$since]);
    db()->prepare('INSERT INTO partitions_reset_requests (email, ip, requested_at) VALUES (?,?,?)')
        ->execute([$email, $ip, now()]);
    $id = (int)db()->lastInsertId();
    foreach (['email' => [$email, RESET_MAX_PER_EMAIL], 'ip' => [$ip, RESET_MAX_PER_IP]]
             as $column => [$value, $max]) {
        $st = db()->prepare("SELECT COUNT(*) FROM partitions_reset_requests
                              WHERE $column = ? AND id <= ?");
        $st->execute([$value, $id]);
        if ((int)$st->fetchColumn() > $max) {
            db()->prepare('DELETE FROM partitions_reset_requests WHERE id = ?')->execute([$id]);
            return false;
        }
    }
    return true;
}

/** État d'impersonation en session (admin naviguant en tant que musicien), ou null. */
function impersonation_state(): ?array
{
    start_session();
    if (empty($_SESSION['impersonated_member_id']) || empty($_SESSION['user_id'])) {
        return null;
    }
    return [
        'admin_user_id' => (int)$_SESSION['user_id'],
        'member_id' => (int)$_SESSION['impersonated_member_id'],
        'admin_name' => (string)($_SESSION['impersonator_name'] ?? ''),
        'member_name' => (string)($_SESSION['impersonated_name'] ?? ''),
    ];
}

function is_impersonating(): bool
{
    return impersonation_state() !== null;
}

/** Utilisateur connecté (ligne users + nom du membre), ou null. */
function current_user(): ?array
{
    start_session();
    if (empty($_SESSION['user_id'])) {
        unset($_SESSION['impersonated_member_id'], $_SESSION['impersonator_name'],
              $_SESSION['impersonated_name']);
        return try_remember_login();
    }
    $st = db()->prepare(
        'SELECT u.*, m.display_name, m.instruments, m.avatar_path, m.avatar_updated_at, m.avatar_initials, m.avatar_color
           FROM partitions_users u JOIN partitions_members m ON m.id = u.member_id
          WHERE u.id = ? AND u.disabled_at IS NULL'
    );
    $st->execute([$_SESSION['user_id']]);
    $user = $st->fetch() ?: null;
    if ($user === null
        || !hash_equals(password_fingerprint($user['password_hash']),
                        (string)($_SESSION['password_fingerprint'] ?? ''))) {
        // Compte désactivé ou supprimé, ou mot de passe changé depuis la
        // connexion : la voie cookie tranchera (révocation).
        unset($_SESSION['user_id'], $_SESSION['password_fingerprint'], $_SESSION['impersonated_member_id'],
              $_SESSION['impersonator_name'], $_SESSION['impersonated_name']);
        return try_remember_login();
    }
    $imp = impersonation_state();
    if ($imp === null) {
        return $user;
    }
    // Impersonation : la session garde l'admin d'origine dans user_id, mais
    // tout le site voit le musicien, avec les seuls droits d'un membre.
    // Si l'admin d'origine n'est plus admin, ou le musicien a disparu /
    // est inactif / a un compte désactivé, on retombe sur l'admin.
    if ($user['role'] !== 'admin') {
        unset($_SESSION['impersonated_member_id'], $_SESSION['impersonator_name'],
              $_SESSION['impersonated_name']);
        return $user;
    }
    $st = db()->prepare(
        'SELECT m.*, u.id AS linked_user_id, u.email AS linked_email,
                u.disabled_at AS linked_disabled_at
           FROM partitions_members m
           LEFT JOIN partitions_users u ON u.member_id = m.id
          WHERE m.id = ? AND m.deleted_at IS NULL'
    );
    $st->execute([$imp['member_id']]);
    $member = $st->fetch() ?: null;
    if ($member === null || empty($member['active'])
        || !empty($member['linked_disabled_at'])) {
        unset($_SESSION['impersonated_member_id'], $_SESSION['impersonator_name'],
              $_SESSION['impersonated_name']);
        return $user;
    }
    return [
        'id' => $member['linked_user_id'] !== null ? (int)$member['linked_user_id'] : null,
        'member_id' => (int)$member['id'],
        'email' => $member['linked_email'] ?? '',
        'role' => 'member',
        'disabled_at' => null,
        'last_login_at' => null,
        'display_name' => $member['display_name'],
        'instruments' => $member['instruments'],
        'avatar_path' => $member['avatar_path'] ?? null,
        'avatar_updated_at' => $member['avatar_updated_at'] ?? null,
        'avatar_initials' => $member['avatar_initials'] ?? null,
        'avatar_color' => $member['avatar_color'] ?? null,
        'impersonating' => true,
        'impersonator_user_id' => (int)$user['id'],
        'impersonator_name' => $user['display_name'],
        'has_account' => $member['linked_user_id'] !== null,
    ];
}

function require_login(): array
{
    $user = current_user();
    if ($user === null) {
        redirect('/login');
    }
    header('X-Hors-Ligne-Compte: ' . offline_account_key($user));
    return $user;
}

/**
 * Compte à qui la réponse est destinée, lu par public/sw.js pour ranger les
 * pages hors-ligne par compte. Un administrateur « en tant que » un membre a
 * son propre rangement : u1-m3.
 */
function offline_account_key(array $user): string
{
    return !empty($user['impersonating'])
        ? 'u' . (int)$user['impersonator_user_id'] . '-m' . (int)$user['member_id']
        : 'u' . (int)$user['id'];
}

function require_admin(): array
{
    $user = require_login();
    if ($user['role'] !== 'admin') {
        http_response_code(403);
        exit(t('Réservé à l’administrateur.'));
    }
    return $user;
}

function journal(?int $userId, string $action, string $entityType, string|int|null $entityId, array $detail = []): void
{
    // Pendant une impersonation, l'action est au nom du musicien (son compte
    // lié, ou aucun compte) avec mention de l'admin d'origine.
    $imp = impersonation_state();
    if ($imp !== null) {
        $detail += [
            'impersonated_by_user_id' => $imp['admin_user_id'],
            'impersonated_by_name' => $imp['admin_name'],
            'impersonated_member_id' => $imp['member_id'],
            'impersonated_member_name' => $imp['member_name'],
        ];
        if ($userId === 0) {
            $userId = null;
        }
    }
    db()->prepare(
        'INSERT INTO partitions_journal (user_id, action, entity_type, entity_id, detail, created_at)
         VALUES (?, ?, ?, ?, ?, ?)'
    )->execute([$userId, $action, $entityType, $entityId === null ? null : (string)$entityId,
                json_encode($detail, JSON_UNESCAPED_UNICODE), now()]);
}

/** Adresse e-mail de configuration validée (aucun en-tête injectable). */
function mail_config_address(array $cfg, string $key, ?string $fallbackKey = null): string
{
    $value = trim((string)($cfg[$key] ?? ''));
    if ($value === '' && $fallbackKey !== null) {
        $value = trim((string)($cfg[$fallbackKey] ?? ''));
    }
    if ($value === '' || preg_match('/[\r\n<>]/', $value)
        || filter_var($value, FILTER_VALIDATE_EMAIL) === false) {
        throw new RuntimeException("Configuration e-mail invalide : $key doit contenir une adresse e-mail valide.");
    }
    return $value;
}

/**
 * Adresse d'expédition SMTP, dissociée de l'authentification :
 *  - `smtp_from` : adresse visible/enveloppe (MAIL FROM + en-tête From) ;
 *  - `smtp_user` : compte Google Workspace utilisé uniquement pour AUTH.
 * Repli historique sur `mail_from` si `smtp_from` n'est pas renseigné.
 */
function smtp_from_address(array $cfg): string
{
    return mail_config_address($cfg, 'smtp_from', 'mail_from');
}

/**
 * Nom d'expéditeur affiché dans la liste des e-mails, configurable par
 * `mail_from_name`. Absent de la configuration : « Partitions de Shoogly
 * Peg ». Chaîne vide explicite : aucun nom, adresse seule.
 */
function mail_from_name(array $cfg): string
{
    if (!array_key_exists('mail_from_name', $cfg)) {
        return t('Partitions du groupe');
    }
    $name = trim((string)$cfg['mail_from_name']);
    if (preg_match('/[\r\n]/', $name)) {
        throw new RuntimeException("Configuration e-mail invalide : mail_from_name ne doit pas contenir de retour à la ligne.");
    }
    return preg_replace('/\s+/u', ' ', $name);
}

/**
 * En-tête From complet : nom affiché encodé UTF-8 (RFC 2047, encoded-word
 * base64, sûr même avec accents ou caractères spéciaux) + adresse validée.
 * L'adresse d'enveloppe (MAIL FROM) reste l'adresse seule.
 */
function mail_from_header(array $cfg, string $address): string
{
    $name = mail_from_name($cfg);
    if ($name === '') {
        return $address;
    }
    return '=?UTF-8?B?' . base64_encode($name) . '?= <' . $address . '>';
}

/** Avertissements de cohérence SMTP, sans jamais exposer le mot de passe. */
function smtp_config_warnings(array $cfg): array
{
    $warnings = [];
    try {
        $from = smtp_from_address($cfg);
        $user = mail_config_address($cfg, 'smtp_user');
    } catch (RuntimeException $e) {
        return [$e->getMessage()];
    }
    $fromDomain = strtolower(substr(strrchr($from, '@') ?: '', 1));
    $userDomain = strtolower(substr(strrchr($user, '@') ?: '', 1));
    if ($fromDomain !== '' && $userDomain !== '' && $fromDomain !== $userDomain) {
        $warnings[] = "Expéditeur SMTP hors du domaine d'authentification ($fromDomain ≠ $userDomain) : "
            . 'le relais Google Workspace peut refuser ou réécrire l\'adresse. '
            . 'Utiliser une adresse ou un alias du domaine Workspace comme smtp_from.';
    }
    if (trim((string)($cfg['smtp_password'] ?? '')) === '') {
        $warnings[] = 'Mot de passe SMTP absent.';
    }
    return $warnings;
}

/**
 * Envoi d'e-mail abstrait :
 *  - 'smtp' : relais SMTP Google Workspace du groupe (smtp-relay.gmail.com:587,
 *    STARTTLS ; `smtp_user` authentifie, `smtp_from` expédie) — voie retenue ;
 *  - 'mail' : fonction mail() PHP ;
 *  - 'log'  : journal local (tests, aucun envoi réel).
 */
function send_mail(string $to, string $subject, string $body): void
{
    $cfg = config();
    if (($cfg['mail_driver'] ?? 'log') === 'smtp') {
        smtp_send($cfg, $to, $subject, $body);
    } elseif (($cfg['mail_driver'] ?? 'log') === 'mail') {
        $from = mail_config_address($cfg, 'mail_from');
        $headers = 'From: ' . mail_from_header($cfg, $from) . "\r\n"
                 . "Content-Type: text/plain; charset=UTF-8\r\n";
        mail($to, $subject, $body, $headers);
    } else {
        $dir = $cfg['storage_dir'];
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
        $from = mail_config_address($cfg, 'smtp_from', 'mail_from');
        file_put_contents($dir . '/mail.log',
            "=== " . now() . " De: " . mail_from_header($cfg, $from) . " À: $to\nSujet: $subject\n$body\n\n", FILE_APPEND);
    }
}

/** Client SMTP minimal : STARTTLS + AUTH LOGIN, un destinataire. */
function smtp_send(array $cfg, string $to, string $subject, string $body): void
{
    // Dissociation explicite : smtp_user authentifie, smtp_from expédie.
    $authUser = mail_config_address($cfg, 'smtp_user');
    $from = smtp_from_address($cfg);
    if (preg_match('/[\r\n<>]/', $to) || filter_var($to, FILTER_VALIDATE_EMAIL) === false) {
        throw new RuntimeException('Adresse destinataire invalide.');
    }
    if (trim((string)($cfg['smtp_password'] ?? '')) === '') {
        throw new RuntimeException('Configuration e-mail invalide : smtp_password absent.');
    }
    foreach (smtp_config_warnings($cfg) as $warning) {
        error_log('SMTP : ' . $warning);
    }
    $host = $cfg['smtp_host'] ?? 'smtp-relay.gmail.com';
    $port = (int)($cfg['smtp_port'] ?? 587);
    $fp = stream_socket_client("tcp://$host:$port", $errno, $errstr, 15);
    if (!$fp) {
        throw new RuntimeException("SMTP injoignable : $errstr");
    }
    stream_set_timeout($fp, 15);
    $read = function () use ($fp): string {
        $data = '';
        while (($line = fgets($fp, 1024)) !== false) {
            $data .= $line;
            if (strlen($line) >= 4 && $line[3] === ' ') {
                break;
            }
        }
        return $data;
    };
    $cmd = function (string $c, string $expect) use ($fp, $read): void {
        fwrite($fp, $c . "\r\n");
        $r = $read();
        if (!str_starts_with($r, $expect)) {
            throw new RuntimeException('SMTP : réponse inattendue à « ' . strtok($c, ' ') . ' » : ' . trim($r));
        }
    };
    try {
        $read(); // bannière
        $ehlo = parse_url($cfg['base_url'] ?? '', PHP_URL_HOST) ?: 'localhost';
        $cmd("EHLO $ehlo", '250');
        $cmd('STARTTLS', '220');
        if (!stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
            throw new RuntimeException('SMTP : échec STARTTLS');
        }
        $cmd("EHLO $ehlo", '250');
        $cmd('AUTH LOGIN', '334');
        $cmd(base64_encode($authUser), '334');
        $cmd(base64_encode($cfg['smtp_password']), '235');
        $cmd('MAIL FROM: <' . $from . '>', '250');
        $cmd("RCPT TO: <$to>", '250');
        $cmd('DATA', '354');
        $headers = 'From: ' . mail_from_header($cfg, $from) . "\r\n"
                 . "To: $to\r\n"
                 . 'Subject: =?UTF-8?B?' . base64_encode($subject) . "?=\r\n"
                 . "MIME-Version: 1.0\r\nContent-Type: text/plain; charset=UTF-8\r\n\r\n";
        $data = preg_replace('/^\./m', '..', str_replace("\n", "\r\n", $body));
        fwrite($fp, $headers . $data . "\r\n.\r\n");
        $r = $read();
        if (!str_starts_with($r, '250')) {
            throw new RuntimeException('SMTP : envoi refusé : ' . trim($r));
        }
        $cmd('QUIT', '221');
    } finally {
        fclose($fp);
    }
}

/** Durée en secondes -> "3:45" ; null -> "—". */
function fmt_duration(?int $seconds): string
{
    if ($seconds === null) {
        return '—';
    }
    return sprintf('%d:%02d', intdiv($seconds, 60), $seconds % 60);
}

/** "3:45" ou "225" -> secondes ; chaîne vide -> null. */
function parse_duration(?string $s): ?int
{
    $s = trim((string)$s);
    if ($s === '') {
        return null;
    }
    if (preg_match('/^(\d+):([0-5]?\d)$/', $s, $m)) {
        return (int)$m[1] * 60 + (int)$m[2];
    }
    return ctype_digit($s) ? (int)$s : null;
}

/**
 * Transposition d'un accord de N demi-tons (notation anglaise). $key : tonalité
 * du morceau avant transposition, dont dépend le choix entre dièses et bémols
 * (Bb en F, A# en B). Sans elle, ou dans une tonalité peu altérée, les noms
 * les plus courants : Bb, Eb, Ab, mais C#, F# et G#m.
 */
function transpose_chord(string $chord, int $semitones, ?string $key = null): string
{
    if ($semitones === 0) {
        return $chord;
    }
    $pitch = fn(string $note): int => (['C' => 0, 'D' => 2, 'E' => 4, 'F' => 5, 'G' => 7, 'A' => 9, 'B' => 11][$note[0]]
        + match (substr($note, 1)) { '#' => 1, 'b' => 11, default => 0 }) % 12;
    $move = fn(string $note): int => (($pitch($note) + $semitones) % 12 + 12) % 12;
    $spelling = 'usual';
    if (preg_match('/^([A-G][#b]?)(m(?!aj))?/', (string)$key, $k)) {
        // Rapportée à la tonalité majeure de même armure.
        $major = ($move($k[1]) + (empty($k[2]) ? 0 : 3)) % 12;
        $spelling = in_array($major, [5, 10, 3, 8, 1], true) ? 'flat'
            : (in_array($major, [9, 4, 11, 6], true) ? 'sharp' : 'usual');
    }
    $sharps = ['C', 'C#', 'D', 'D#', 'E', 'F', 'F#', 'G', 'G#', 'A', 'A#', 'B'];
    $flats = ['C', 'Db', 'D', 'Eb', 'E', 'F', 'Gb', 'G', 'Ab', 'A', 'Bb', 'B'];
    $root = null;
    return preg_replace_callback('#(?<!N)(?<!N\.)(/?)([A-G][\#b]?)(m(?!aj))?#',
        function (array $m) use ($move, $spelling, $sharps, $flats, &$root): string {
            $note = $move($m[2]);
            $minor = $m[3] ?? '';
            $flat = $spelling === 'flat' || ($spelling === 'usual'
                && ($note === 3 || $note === 10 || ($note === 8 && $minor === '')));
            if ($m[1] === '/' && $root !== null && ($note - $root + 12) % 12 === 4) {
                // Basse à la tierce : D/F#, E/G#, quelle que soit la tonalité.
                $flat = false;
            }
            if ($m[1] === '') {
                $root = $note;
            }
            return $m[1] . ($flat ? $flats : $sharps)[$note] . $minor;
        }, $chord);
}

/** Applique la transposition aux accords entre crochets [Am] dans les paroles. */
function transpose_lyrics(string $lyrics, int $semitones, ?string $key = null): string
{
    if ($semitones === 0) {
        return $lyrics;
    }
    return preg_replace_callback('/\[([^\]]+)\]/',
        fn($m) => '[' . transpose_chord($m[1], $semitones, $key) . ']', $lyrics);
}

/** Doigtés standards (6 cordes, grave -> aigu, x = étouffée, 0 = à vide). */
function chord_fingering(string $chord): ?string
{
    static $map = [
        'A'=>'x02220','Am'=>'x02210','A7'=>'x02020','Am7'=>'x02010','Amaj7'=>'x02120',
        'Asus2'=>'x02200','Asus4'=>'x02230','Aadd9'=>'x02420','A6'=>'x02222','A9'=>'x02423',
        'B'=>'x24442','Bm'=>'x24432','B7'=>'x21202','Bm7'=>'x24232','Bmaj7'=>'x24342',
        'Bb'=>'x13331','Bbm'=>'x13321','Bb7'=>'x13131',
        'C'=>'x32010','Cm'=>'x35543','C7'=>'x32310','Cmaj7'=>'x32000','Cadd9'=>'x32030',
        'Csus2'=>'x30033','Csus4'=>'x33011','C6'=>'x32210','C9'=>'x32333',
        'C#m'=>'x46654','C#'=>'x46664','C#m7'=>'x46454',
        'D'=>'xx0232','Dm'=>'xx0231','D7'=>'xx0212','Dm7'=>'xx0211','Dmaj7'=>'xx0222',
        'Dsus2'=>'xx0230','Dsus4'=>'xx0233','Dadd9'=>'xx0252','D6'=>'xx0202','D9'=>'xx0210',
        'Eb'=>'xx1343','Ebmaj7'=>'xx1333',
        'E'=>'022100','Em'=>'022000','E7'=>'020100','Em7'=>'022030','Emaj7'=>'021100',
        'Esus4'=>'022200','Eadd9'=>'024100','E6'=>'022120','E9'=>'020102',
        'F'=>'133211','Fm'=>'133111','F7'=>'131211','Fmaj7'=>'xx3210','Fm7'=>'131111',
        'F#'=>'244322','F#m'=>'244222','F#7'=>'242322','F#m7'=>'242222','F#maj7'=>'xx4321',
        'G'=>'320003','Gm'=>'355333','G7'=>'320001','Gm7'=>'353333','Gmaj7'=>'320002',
        'Gsus4'=>'330013','Gadd9'=>'320203','G6'=>'320000',
        'G#m'=>'466444','Ab'=>'466544',
        'D/F#'=>'2x0232','D7/F#'=>'200212','Am/G'=>'3x2210','C/G'=>'332010','G/B'=>'x20003',
        'Em/G'=>'3x2000','C/E'=>'xx2010','Am/E'=>'xx2210','G/D'=>'xx0003','D/A'=>'x00232',
        'Fmaj7(#11)/E'=>'033200','Am7/G'=>'3x2010','C/B'=>'x22010','G/F#'=>'2x0003',
        'Bm7b5'=>'x2323x','F#m7b5'=>'2x221x','C#m7b5'=>'x4545x','Ebdim7'=>'xx1212',
        'Adim'=>'xx1212','Bdim'=>'xx3434','Cdim'=>'xx1212',
    ];
    return $map[$chord] ?? null;
}

/** Cases d'un doigté : « x32010 » ou « 10-x-10-9-8-8 » -> un jeton par corde de l'instrument. */
function fingering_tokens(string $fingering, string $instrument = 'guitar'): ?array
{
    $fingering = trim($fingering);
    $tokens = str_contains($fingering, '-')
        ? explode('-', $fingering) : str_split($fingering);
    if (count($tokens) !== count(INSTRUMENTS[$instrument]['midi'])) {
        return null;
    }
    foreach ($tokens as $t) {
        if ($t !== 'x' && $t !== 'X' && !ctype_digit($t)) {
            return null;
        }
    }
    return array_map(fn($t) => ($t === 'x' || $t === 'X') ? 'x' : (string)(int)$t, $tokens);
}

/** Forme canonique d'un doigté : compacte, tirets si une case >= 10. */
function fingering_canonical(array $tokens): string
{
    $wide = false;
    foreach ($tokens as $t) {
        if (ctype_digit($t) && (int)$t >= 10) {
            $wide = true;
        }
    }
    return $wide ? implode('-', $tokens) : implode('', $tokens);
}

/**
 * Valide un doigté soumis par l'éditeur visuel : une case par corde, au moins une
 * jouée, cases dans la fenêtre [base, base+4], base 1..12.
 * Retourne [doigté canonique, base] ou null.
 */
function fingering_validate(string $fingering, int $base, string $instrument = 'guitar'): ?array
{
    $tokens = fingering_tokens($fingering, $instrument);
    if ($tokens === null || $base < 1 || $base > 12) {
        return null;
    }
    $played = 0;
    foreach ($tokens as $t) {
        if ($t === 'x') {
            continue;
        }
        $played++;
        $fret = (int)$t;
        if ($fret > 0 && ($fret < $base || $fret > $base + 4)) {
            return null;
        }
    }
    if ($played === 0) {
        return null;
    }
    return [fingering_canonical($tokens), $base];
}

/**
 * Barrés à dessiner pour un doigté, liste de [case, première corde,
 * dernière corde] triée par case croissante.
 *
 * Règle (Guillaume, 22/12/2026, A# x13331 : barré en 1 de La à mi
 * aigu, Ré/Sol/Si pressées en 3 par-dessus) : en case F, les deux
 * cordes extrêmes pressées en F délimitent la zone ; toute corde
 * entre elles doit être pressée en F ou plus haut — une corde à
 * vide, étouffée ou plus basse que F casse la zone. La zone déduite
 * fait au moins 4 cordes quand seuls les extrêmes sont en F, pour
 * ne pas inventer un barré sur xx0232 (2 extrêmes en 2, une seule
 * corde entre eux) ; 3 doigts alignés en F restent un barré dès
 * 3 cordes, comme avant. Le doigté texte n'est jamais modifié,
 * seul le dessin change. Même règle côté JS (diagramSVG).
 */
function chord_barres(array $frets): array
{
    $values = array_map(
        fn($c) => ctype_digit((string)$c) ? (int)$c : null, $frets);
    $fretList = array_values(array_unique(array_filter(
        $values, fn($v) => $v !== null && $v > 0)));
    sort($fretList);
    $barres = [];
    foreach ($fretList as $fret) {
        $segment = [];
        $flush = function () use (&$segment, &$barres, $fret): void {
            if (count($segment) >= 2) {
                $first = $segment[0];
                $last = $segment[count($segment) - 1];
                if ($last - $first + 1 >= 4 || count($segment) >= 3) {
                    $barres[] = [$fret, $first, $last];
                }
            }
            $segment = [];
        };
        foreach ($values as $i => $v) {
            if ($v === null || $v < $fret) {
                $flush();
            } elseif ($v === $fret) {
                $segment[] = $i;
            }
        }
        $flush();
    }
    return $barres;
}

/** Diagramme SVG d'un accord à partir de son doigté chiffré. */
function chord_diagram_svg(string $fingering, ?int $baseFret = null, string $instrument = 'guitar'): string
{
    $strings = count(INSTRUMENTS[$instrument]['midi']);
    $frets = fingering_tokens($fingering, $instrument) ?? array_fill(0, $strings, 'x');
    $played = array_filter(array_map(fn($c) => ctype_digit($c) ? (int)$c : 0, $frets));
    $max = $played ? max($played) : 0;
    $base = $baseFret ?? (($max > 5) ? min(array_filter($played)) : 1);
    $rows = 5; $w = 54; $h = 66; $y0 = 14; $dx = 8; $dy = 10;
    $x0 = 7 + (6 - $strings) * intdiv($dx, 2); // manche étroit centré dans la même largeur
    $x1 = $x0 + ($strings - 1) * $dx;
    $svg = '<svg class="chord-svg" viewBox="0 0 ' . $w . ' ' . $h . '" role="img" aria-label="' . t('doigté') . ' ' . e($fingering) . '">';
    for ($i = 0; $i < $strings; $i++) {
        $x = $x0 + $i * $dx;
        $svg .= '<line x1="' . $x . '" y1="' . $y0 . '" x2="' . $x . '" y2="' . ($y0 + $rows * $dy) . '" stroke="#999" stroke-width="1"/>';
        $c = $frets[$i] ?? 'x';
        if ($c === 'x') {
            $svg .= '<text x="' . $x . '" y="10" text-anchor="middle" font-size="8" fill="#b00020">×</text>';
        } elseif ($c === '0') {
            $svg .= '<circle cx="' . $x . '" cy="7" r="3" fill="none" stroke="#666"/>';
        }
    }
    for ($r = 0; $r <= $rows; $r++) {
        $y = $y0 + $r * $dy;
        // Sillet : trait gras sur la bordure supérieure de la case 1.
        $svg .= '<line x1="' . $x0 . '" y1="' . $y . '" x2="' . $x1 . '" y2="' . $y
              . '" stroke="#999" stroke-width="' . ($r === 0 && $base === 1 ? 3 : 1) . '"/>';
    }
    if ($base > 1) {
        $svg .= '<text x="' . ($x1 + 3) . '" y="' . ($y0 + 8) . '" font-size="8" fill="#666">' . $base . '</text>';
    }
    // Barrés déduits du doigté (règle validée par Guillaume le
    // 22/12/2026, cas A# x13331) : voir chord_barres().
    foreach (chord_barres($frets) as [$fret, $first, $last]) {
        $cy = $y0 + ($fret - $base) * $dy + intdiv($dy, 2);
        $svg .= '<rect x="' . ($x0 + $first * $dx - 3.4) . '" y="' . ($cy - 3.4)
              . '" width="' . (($last - $first) * $dx + 6.8)
              . '" height="6.8" rx="3.4" fill="#8a3b00" opacity="0.85"/>';
    }
    foreach ($frets as $i => $c) {
        if (ctype_digit($c) && (int)$c > 0) {
            $cx = $x0 + $i * $dx;
            $cy = $y0 + ((int)$c - $base) * $dy + intdiv($dy, 2);
            $svg .= '<circle cx="' . $cx . '" cy="' . $cy . '" r="3.4" fill="#8a3b00"/>';
        }
    }
    return $svg . '</svg>';
}

/**
 * Cadre refermable « Accords » : diagrammes des accords du morceau,
 * extraction canonique editor_song_chords() partagée lecture / Jouer /
 * édition / PDF, dédupliqués dans l'ordre d'apparition, compteur =
 * accords individuels du morceau partout. Fermé par défaut (mobile),
 * ouvert automatiquement sur écran large via le petit script inline.
 * En édition seulement, deux sections distinctes hors compteur :
 * « À corriger » (suites collées séparables, bouton Séparer, pas de
 * diagramme ni de « doigté à compléter ») et « Définis, pas encore
 * placés » (doigtés du morceau et bibliothèque partagée non placés,
 * tuiles éditables, palette — comptés seulement une fois placés).
 */
function chords_box_html(string $lyrics, ?string $songUuid = null,
                         bool $canEdit = false, bool $isAdmin = false,
                         int $transpose = 0, bool $inEditor = false,
                         array $definedUnused = [], array $splitInfo = [],
                         array $splitChords = [], string $instrument = 'guitar'): string
{
    $chords = editor_song_chords($lyrics);
    if ($chords === [] && !$inEditor) {
        return '';
    }
    // Crayon uniquement dans l'écran d'édition de la partition
    // (décision Guillaume 22/12/2026) : jamais en lecture de la fiche,
    // jamais en mode Jouer, jamais en transposition (le nom affiché
    // n'est plus celui des paroles).
    $editable = $inEditor && $canEdit && $songUuid !== null && $transpose === 0;
    $unused = [];
    if ($editable) {
        foreach (editor_expand_chord_names($definedUnused) as $c) {
            if (!in_array($c, $chords, true)) {
                $unused[] = $c;
            }
        }
    }
    $cardHtml = function (string $c, bool $notPlaced) use ($songUuid, $transpose, $editable, $instrument): string {
        $eff = effective_chord_fingering($c, $songUuid, $transpose, $instrument);
        $scopeLabel = match ($eff['scope']) {
            'song' => t('doigté du morceau'),
            'shared' => t('bibliothèque partagée'),
            default => '',
        };
        return '<figure class="chord-card" data-chord-card="' . e($c)
            . '"><figcaption>' . e($c) . '</figcaption>'
            . ($eff['fingering'] !== null
                ? chord_diagram_svg($eff['fingering'], $eff['base'], $instrument)
                  . '<span class="chord-fingering">' . e($eff['fingering']) . '</span>'
                : '<span class="chord-unknown">' . t('doigté à compléter') . '</span>')
            . ($scopeLabel !== ''
                ? '<span class="chord-scope">' . e($scopeLabel) . '</span>' : '')
            . ($notPlaced
                ? '<span class="chord-not-placed">' . t('pas encore placé') . '</span>' : '')
            . ($editable
                ? '<button type="button" class="chord-pencil" data-chord="' . e($c)
                  . '" data-fingering="' . e($eff['fingering'] ?? '') . '" data-base="'
                  . (int)($eff['base'] ?? 1) . '" data-scope="' . e($eff['scope'] ?? '')
                  . '" aria-label="' . t('Éditer le doigté de') . ' ' . e($c)
                  . '" title="' . t('Éditer le doigté de') . ' ' . e($c) . '">'
                  . '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"'
                  . ' stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">'
                  . '<path d="M17 3a2.8 2.8 0 1 1 4 4L7.5 20.5 2 22l1.5-5.5Z"/></svg></button>'
                : '')
            . '</figure>';
    };
    $items = '';
    foreach ($chords as $c) {
        $items .= $cardHtml($c, false);
    }
    if ($editable) {
        $items .= '<button type="button" class="chord-card chord-add"'
            . ' id="chord-add" aria-label="' . t('Ajouter un accord') . '">'
            . '<span class="chord-add-plus" aria-hidden="true">+</span>'
            . '<span>' . t('Ajouter un accord') . '</span></button>';
    }
    $sections = '';
    if ($editable && $splitInfo !== []) {
        $rows = '';
        foreach ($splitInfo as $name => $info) {
            $parts = $info['parts'] ?? editor_chord_split_parts((string)$name) ?? [];
            $occ = (int)($info['occurrences'] ?? 0);
            $before = (string)($info['before'] ?? ('[' . $name . ']'));
            $after = implode('', array_map(fn($part) => '[' . $part . ']', $parts));
            $rows .= '<li class="chord-correction" data-correction="' . e((string)$name) . '">'
                . '<span class="chord-correction-name">' . e((string)$name) . '</span>'
                . '<span class="chord-correction-detail">'
                . e($before) . ' → ' . e($after)
                . ($occ > 0 ? ' · ' . $occ . ' ' . t('occurrence') . ($occ > 1 ? 's' : '') : '')
                . '</span>'
                . '<button type="button" class="chord-split" data-split="' . e((string)$name)
                . '" data-parts="' . e(json_encode($parts, JSON_UNESCAPED_UNICODE))
                . '" data-occurrences="' . $occ
                . '" data-before="' . e($before)
                . '" aria-label="' . t('Séparer %s en', e((string)$name)) . ' '
                . e(implode(' ' . t('et') . ' ', $parts))
                . '" title="' . t('Séparer %s en', e((string)$name)) . ' '
                . e(implode(' + ', $parts)) . '">'
                . '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"'
                . ' stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">'
                . '<path d="M12 21v-7"/><path d="M12 14 5 6"/><path d="m12 14 7-8"/>'
                . '<path d="M2 6h6"/><path d="M16 6h6"/></svg>'
                . '<span>' . t('Séparer') . '</span></button></li>';
        }
        $sections .= '<section class="chords-corrections" id="chords-corrections">'
            . '<h4>' . t('À corriger') . ' '
            . hint_html(t('À corriger'), t('Suites d’accords collées par l’analyse : ce ne sont pas des accords du morceau. Séparez-les pour les placer comme accords distincts.'))
            . '</h4>'
            . '<ul class="chord-corrections-list">' . $rows . '</ul></section>';
    }
    if ($editable) {
        $unusedItems = '';
        foreach ($unused as $c) {
            $unusedItems .= $cardHtml($c, true);
        }
        $sections .= '<section class="chords-unused" id="chords-unused"'
            . ($unused === [] ? ' hidden' : '') . '>'
            . '<h4>' . t('Définis, pas encore placés') . ' (<span id="chords-unused-count">'
            . count($unused) . '</span>)</h4>'
            . '<div class="chords-grid" id="chords-unused-grid">'
            . $unusedItems . '</div></section>';
    }
    // En édition, les grilles suivent les accords placés dans l'éditeur
    // B, modifications non enregistrées comprises, et les définis non
    // placés : on embarque leur doigté effectif pour reconstruire les
    // cartes côté navigateur sans recharger la page.
    $mapAttr = '';
    if ($editable) {
        $map = [];
        foreach (array_merge($chords, $unused) as $c) {
            $eff = effective_chord_fingering($c, $songUuid, 0, $instrument);
            $map[$c] = ['fingering' => $eff['fingering'],
                        'base' => $eff['base'], 'scope' => $eff['scope']];
        }
        $mapAttr = ' id="editor-chords-box" data-fingering-map="'
            . e(json_encode($map, JSON_UNESCAPED_UNICODE))
            . '" data-song-chords="'
            . e(json_encode($chords, JSON_UNESCAPED_UNICODE))
            . '" data-defined-unused="'
            . e(json_encode($unused, JSON_UNESCAPED_UNICODE))
            . '" data-split-info="'
            . e(json_encode($splitInfo, JSON_UNESCAPED_UNICODE))
            . '" data-split-chords="'
            . e(json_encode(array_values($splitChords), JSON_UNESCAPED_UNICODE))
            . '"';
    }
    $html = '<details class="chords-box' . ($editable ? ' chords-box-editor' : '') . '"' . $mapAttr
        . '><summary>' . t('Accords') . ' (<span id="chords-count">' . count($chords)
        . '</span>)</summary>'
        . '<div class="chords-grid" id="chords-grid">' . $items . '</div>'
        . $sections . '</details>'
        . '<script>if(window.matchMedia("(min-width: 760px)").matches){'
        . 'document.currentScript.previousElementSibling.open=true;}</script>';
    return $html;
}

/** Ligne d'accords sans paroles : uniquement [Accords], barres, marques de répétition et espaces. */
function is_chord_line(string $line): bool
{
    return str_contains($line, '[')
        && preg_match('/^[\s\|\:\/xX×%\-–—\.\(\)0-9]*$/u', preg_replace('/\[[^\]]+\]/', '', $line)) === 1;
}

/**
 * Rend les paroles : [Accord]mot -> accord au-dessus du mot, sections en rouge.
 * $annotations, pour une ligne seule : HTML à placer au-dessus de l'accord, par
 * position (rang du caractère sans accords ni espaces, ou rang de l'accord dans
 * une ligne sans paroles). null : la page n'a pas besoin des positions.
 */
function render_lyrics(string $lyrics, ?array $annotations = null): string
{
    // Attribut d'un endroit de la ligne, et annotations posées de $from à $to exclu.
    $at = fn(int $pos): string => $annotations === null ? '' : ' data-at="' . $pos . '"';
    $on = fn(int $from, int $to): string => implode('', array_filter($annotations ?? [],
        fn(int $pos): bool => $pos >= $from && $pos < $to, ARRAY_FILTER_USE_KEY));
    $html = '';
    foreach (preg_split('/\r?\n/', $lyrics) as $line) {
        $clean = lyrics_section_title($line);
        if ($clean !== null) {
            $html .= '<div class="section"' . $at(0) . '>' . $on(0, PHP_INT_MAX) . e($clean) . '</div>';
            continue;
        }
        // Ligne d'accords sans paroles : chaque accord reste visible, aéré,
        // barres à leur place (défaut Shallow : Intro écrasée).
        $pos = 0;
        if (is_chord_line($line)) {
            $html .= '<div class="line chord-line">';
            $tokens = preg_split('/(\[[^\]]+\])/', trim($line), -1, PREG_SPLIT_DELIM_CAPTURE);
            foreach ($tokens as $tok) {
                if (preg_match('/^\[([^\]]+)\]$/', $tok, $m)) {
                    $html .= '<span class="chord-only"' . $at($pos) . '>' . $on($pos, $pos + 1) . e($m[1]) . '</span>';
                    $pos++;
                } elseif (trim($tok) !== '') {
                    $html .= '<span class="bar">' . e(trim($tok)) . '</span>';
                }
            }
            $html .= '</div>';
            continue;
        }
        $parts = preg_split('/(\[[^\]]+\])/', $line, -1, PREG_SPLIT_DELIM_CAPTURE);
        $html .= '<div class="line">';
        $pending = [];
        foreach ($parts as $part) {
            if (preg_match('/^\[([^\]]+)\]$/', $part, $m)) {
                $pending[] = $m[1]; // accords consécutifs : aucun perdu
                continue;
            }
            // Découpe en mots pour placer l'accord sur le premier mot suivant.
            $words = preg_split('/(\s+)/', $part, -1, PREG_SPLIT_DELIM_CAPTURE);
            foreach ($words as $w) {
                if ($w === '') {
                    continue;
                }
                if (trim($w) === '') {
                    $html .= ' ';
                    continue;
                }
                $next = $pos + mb_strlen($w);
                $html .= '<span class="w"' . $at($pos) . '>' . $on($pos, $next) . '<span class="ch">'
                       . e(implode(' ', $pending)) . '</span>' . e($w) . '</span>';
                $pending = [];
                $pos = $next;
            }
        }
        if ($pending !== []) {
            $html .= '<span class="w"' . $at($pos) . '>' . $on($pos, PHP_INT_MAX) . '<span class="ch">' . e(implode(' ', $pending)) . '</span>&nbsp;</span>';
        }
        $html .= '</div>';
    }
    return $html;
}
