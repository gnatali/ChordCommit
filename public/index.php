<?php
declare(strict_types=1);
require dirname(__DIR__) . '/src/bootstrap.php';
require_once dirname(__DIR__) . '/src/i18n.php';
require dirname(__DIR__) . '/src/instruments.php';
require dirname(__DIR__) . '/src/pdf.php';
require dirname(__DIR__) . '/src/webauthn.php';
require_once dirname(__DIR__) . '/src/editor.php';
require dirname(__DIR__) . '/src/chord_editor.php';
require dirname(__DIR__) . '/src/app_shell.php';
require dirname(__DIR__) . '/src/page.php';
require dirname(__DIR__) . '/src/songs.php';
require_once dirname(__DIR__) . '/src/pdf_fonts.php';
require_once dirname(__DIR__) . '/src/pdf_reader.php';
require_once dirname(__DIR__) . '/src/docx_reader.php';
require dirname(__DIR__) . '/src/sheet_analysis.php';
require dirname(__DIR__) . '/src/deposits.php';
require dirname(__DIR__) . '/src/deposit_photos.php';
require dirname(__DIR__) . '/src/photo_reading.php';
require dirname(__DIR__) . '/src/deposit_review.php';
require dirname(__DIR__) . '/src/sync.php';
require dirname(__DIR__) . '/src/sets.php';
require dirname(__DIR__) . '/src/set_print.php';
require dirname(__DIR__) . '/src/song_trash.php';
require dirname(__DIR__) . '/src/concurrent_edit.php';
require dirname(__DIR__) . '/src/capo.php';
require dirname(__DIR__) . '/src/play_menu.php';
require dirname(__DIR__) . '/src/annotations.php';
require dirname(__DIR__) . '/src/avatars.php';
require dirname(__DIR__) . '/src/variants.php';
require dirname(__DIR__) . '/src/members.php';
require dirname(__DIR__) . '/src/passkey_pages.php';
require dirname(__DIR__) . '/src/editor_page.php';

$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

// Serveur intégré PHP (tests locaux) : laisser servir les fichiers statiques.
// Sous Apache/OVH, .htaccess s'en charge et ce bloc ne s'exécute pas.
if (PHP_SAPI === 'cli-server' && $path !== '/'
    && is_file(__DIR__ . $path) && basename($path) !== 'index.php') {
    return false;
}
send_security_headers();
if (!str_starts_with($path, '/api/')) { // l'API répond toujours en français
    language(request_language());
}

// Routes, essayées dans cet ordre. Chaque fichier compare $path et $method,
// répond puis termine le script ; sinon la main passe au fichier suivant.
require dirname(__DIR__) . '/src/routes/auth.php';
require dirname(__DIR__) . '/src/routes/passkeys.php';
require dirname(__DIR__) . '/src/routes/songs.php';
require dirname(__DIR__) . '/src/routes/song_trash.php';
require dirname(__DIR__) . '/src/routes/song_editor.php';
require dirname(__DIR__) . '/src/routes/song_files.php';
require dirname(__DIR__) . '/src/routes/profile.php';
require dirname(__DIR__) . '/src/routes/play.php';
require dirname(__DIR__) . '/src/routes/sets.php';
require dirname(__DIR__) . '/src/routes/deposits.php';
require dirname(__DIR__) . '/src/routes/deposit_review.php';
require dirname(__DIR__) . '/src/routes/admin.php';
require dirname(__DIR__) . '/src/routes/journal.php';
require dirname(__DIR__) . '/src/routes/api.php';

// Aucune route reconnue.
http_response_code(404);
layout('Introuvable', '<h1>Page introuvable</h1>', current_user());
