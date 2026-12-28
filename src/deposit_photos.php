<?php
declare(strict_types=1);
require_once __DIR__ . '/i18n.php';

// Dépôt par photo : contrôle des pages reçues et assemblage en un seul PDF,
// relu, téléchargé et publié ensuite comme n'importe quel PDF déposé.

const DEPOSIT_PHOTOS_MAX = 12;

/**
 * Limites d'envoi réelles du serveur : réglage du site et réglages PHP.
 *
 * @return array{pages: int, page_bytes: int, total_bytes: int}
 */
function photo_limits(): array
{
    $ini = fn(string $name): int => ini_parse_quantity((string)ini_get($name));
    $total = (int)config()['max_upload_bytes'];
    if ($ini('post_max_size') > 0) {
        // Marge pour les champs du formulaire et les en-têtes de chaque page.
        $total = min($total, (int)($ini('post_max_size') * 0.95));
    }
    $page = $ini('upload_max_filesize') > 0 ? min($total, $ini('upload_max_filesize')) : $total;
    return ['pages' => max(1, min(DEPOSIT_PHOTOS_MAX, $ini('max_file_uploads'))),
            'page_bytes' => $page, 'total_bytes' => $total];
}

/**
 * Contrôle les photos reçues (champ « photos[] »), dans l'ordre d'envoi.
 * Seul le JPEG est accepté : l'écran de photo convertit tout avant l'envoi.
 *
 * @return array{0: list<array{width: int, height: int, gray: bool, data: string}>, 1: ?string}
 */
function photos_read(mixed $files): array
{
    if (!is_array($files) || !is_array($files['tmp_name'] ?? null) || $files['tmp_name'] === []) {
        return [[], t('Aucune photo reçue : ajoutez au moins une page.')];
    }
    $limits = photo_limits();
    if (count($files['tmp_name']) > $limits['pages']) {
        return [[], $limits['pages'] . ' ' . t('pages au plus par partition.')];
    }
    if (array_sum(array_map('intval', $files['size'])) > $limits['total_bytes']) {
        return [[], t('Photos trop lourdes : retirez une page ou déposez la partition en plusieurs fois.')];
    }
    $photos = [];
    foreach (array_values($files['tmp_name']) as $i => $tmp) {
        $page = t('Page %s :', ($i + 1)) . ' ';
        if (array_values($files['error'])[$i] !== UPLOAD_ERR_OK || !is_uploaded_file((string)$tmp)) {
            return [[], $page . t('photo trop lourde ou envoi interrompu.')];
        }
        $photo = photo_check((string)file_get_contents($tmp));
        if ($photo === null) {
            return [[], $page . t('cette photo n’est pas lisible. Reprenez-la.')];
        }
        $photos[] = $photo;
    }
    return [$photos, null];
}

/** Vérifie une photo JPEG et la décrit, ou null si elle ne convient pas. */
function photo_check(string $data): ?array
{
    $info = @getimagesizefromstring($data);
    if (!$info || $info[2] !== IMAGETYPE_JPEG || ($info['bits'] ?? 0) !== 8
        || !in_array($info['channels'] ?? 0, [1, 3], true)
        || min($info[0], $info[1]) < 50 || max($info[0], $info[1]) > 6000) {
        return null;
    }
    return ['width' => $info[0], 'height' => $info[1], 'gray' => $info['channels'] === 1, 'data' => $data];
}

/** PDF d'une photo par page. Les JPEG y sont copiés tels quels, sans perte. */
function photos_pdf(array $photos): string
{
    $count = count($photos);
    $objects = [
        '<< /Type /Catalog /Pages 2 0 R >>',
        '<< /Type /Pages /Count ' . $count . ' /Kids ['
            . implode(' ', array_map(fn($i) => (3 + 3 * $i) . ' 0 R', array_keys($photos))) . '] >>',
    ];
    foreach ($photos as $i => $p) {
        // Plus petit côté à la largeur d'un A4 (595 points), proportions gardées.
        $scale = 595 / min($p['width'], $p['height']);
        $size = sprintf('%.2F %.2F', $p['width'] * $scale, $p['height'] * $scale);
        [$w, $h] = explode(' ', $size);
        $draw = "q $w 0 0 $h 0 0 cm /P Do Q";
        $objects[] = "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 $size] /Resources << /XObject << /P "
            . (5 + 3 * $i) . ' 0 R >> >> /Contents ' . (4 + 3 * $i) . ' 0 R >>';
        $objects[] = '<< /Length ' . strlen($draw) . " >>\nstream\n$draw\nendstream";
        $objects[] = "<< /Type /XObject /Subtype /Image /Width {$p['width']} /Height {$p['height']}"
            . ' /ColorSpace /' . ($p['gray'] ? 'DeviceGray' : 'DeviceRGB')
            . ' /BitsPerComponent 8 /Filter /DCTDecode /Length ' . strlen($p['data'])
            . " >>\nstream\n" . $p['data'] . "\nendstream";
    }
    $pdf = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
    $offsets = '';
    foreach ($objects as $i => $object) {
        $offsets .= sprintf("%010d 00000 n \n", strlen($pdf));
        $pdf .= ($i + 1) . " 0 obj\n$object\nendobj\n";
    }
    $total = count($objects) + 1;
    return $pdf . "xref\n0 $total\n0000000000 65535 f \n" . $offsets
        . "trailer\n<< /Size $total /Root 1 0 R >>\nstartxref\n" . (strlen($pdf)) . "\n%%EOF\n";
}

/**
 * Retrouve les photos d'un PDF écrit par photos_pdf(), dans l'ordre des pages.
 * Tableau vide pour tout autre PDF.
 *
 * @return list<string> données JPEG
 */
function photos_from_pdf(string $pdf): array
{
    $photos = [];
    $from = 0;
    while (preg_match('~\d+ 0 obj\n<< /Type /XObject /Subtype /Image /Width \d+ /Height \d+ /ColorSpace /Device(?:RGB|Gray)'
        . ' /BitsPerComponent 8 /Filter /DCTDecode /Length (\d+) >>\nstream\n~', $pdf, $m, PREG_OFFSET_CAPTURE, $from)) {
        $start = $m[0][1] + strlen($m[0][0]);
        $photos[] = substr($pdf, $start, (int)$m[1][0]);
        $from = $start + (int)$m[1][0]; // ne jamais chercher dans une photo
    }
    return count($photos) === photos_count($pdf) ? $photos : [];
}

/** Nombre de photos annoncé au début d'un PDF écrit par photos_pdf(), sinon 0. */
function photos_count(string $start): int
{
    return preg_match('~^%PDF-1\.4\n%\xE2\xE3\xCF\xD3\n1 0 obj\n<< /Type /Catalog /Pages 2 0 R >>\nendobj\n'
        . '2 0 obj\n<< /Type /Pages /Count (\d+) .{0,400}/Resources << /XObject << /P 5 0 R >> >>~s', $start, $m)
        && $m[1] <= DEPOSIT_PHOTOS_MAX ? (int)$m[1] : 0;
}

/** Nombre de photos d'un dépôt, 0 s'il ne vient pas de l'écran de photo. */
function deposit_photos_count(array $deposit): int
{
    $full = config()['storage_dir'] . '/' . $deposit['storage_path'];
    return $deposit['file_type'] === 'pdf' && is_file($full)
        ? photos_count((string)file_get_contents($full, false, null, 0, 2000)) : 0;
}

/** Nom du fichier assemblé, d'après le titre saisi. */
function photos_filename(string $title): string
{
    $name = trim(mb_substr(preg_replace('/[^\p{L}\p{N}’\'_-]+/u', ' ', $title) ?? '', 0, 80));
    return ($name === '' ? 'partition' : $name) . '.pdf';
}

/** Écran de photo ; public/assets/deposit-photo.js gère les pages. */
function photo_deposit_html(array $user): string
{
    $limits = photo_limits();
    return '<p class="hors-app"><a href="/deposits">' . t('← Dépôts') . '</a></p><h1>' . t('Photographier une partition') . '</h1>'
        . '<noscript><p class="note">' . t('Cet écran a besoin de JavaScript.') . ' '
        . '<a href="/deposits/new">' . t('Déposer un PDF ou un DOCX') . '</a></p></noscript>'
        . '<form id="photo-form" data-account="' . e(offline_account_key($user)) . '"'
        . ' data-pages="' . $limits['pages'] . '" data-page-bytes="' . $limits['page_bytes'] . '"'
        . ' data-total-bytes="' . $limits['total_bytes'] . '">' . csrf_field()
        . '<p class="muted">' . t('Une photo par page, feuille à plat et bien éclairée. %s pages au plus.', $limits['pages']) . '</p>'
        . '<ol class="photo-pages" id="photo-pages"></ol>'
        . '<p class="actions photo-choix">'
        . '<label class="button primary photo-pick"><span class="app-only">' . app_icon('photo') . '</span><span id="photo-camera-label">' . t('Prendre une photo') . '</span>'
        . '<input type="file" id="photo-camera" accept="image/*" capture="environment"></label>'
        . '<label class="button photo-pick"><span class="app-only">' . app_icon('images') . '</span><span>' . t('Choisir dans mes photos') . '</span>'
        . '<input type="file" id="photo-gallery" accept="image/*" multiple></label></p>'
        . '<p id="photo-status" class="photo-status" role="status" aria-live="polite"></p>'
        . '<div class="form-grid">' . deposit_common_fields() . '</div>' . deposit_visibility_field()
        . '<div class="pied"><button class="primary" id="photo-send" disabled>' . t('Déposer') . '</button></div></form>'
        . '<dialog class="variant-dialog photo-dialog" id="photo-dialog" aria-labelledby="photo-dialog-title">'
        . '<h3 id="photo-dialog-title">' . t('Cadrer la page') . '</h3>'
        . '<p class="muted">' . t('Placez les quatre coins sur ceux de la feuille.') . '</p>'
        . '<div class="photo-crop" id="photo-crop"><canvas role="img" aria-label="' . t('Photo à cadrer') . '"></canvas>'
        . '<svg viewBox="0 0 100 100" preserveAspectRatio="none" aria-hidden="true"><polygon/></svg>'
        . implode('', array_map(fn($n) => '<button type="button" class="photo-corner" aria-label="' . t('Coin %s : glisser, ou flèches du clavier', $n) . '"></button>',
            [t('haut gauche'), t('haut droit'), t('bas droit'), t('bas gauche')]))
        . '<canvas class="photo-loupe" id="photo-loupe" width="390" height="390" hidden aria-hidden="true"></canvas>'
        . '</div><p class="actions"><button type="button" id="photo-detect">' . t('Détecter les coins') . '</button>'
        . '<button type="button" id="photo-rotate">' . t('Tourner') . '</button>'
        . '<button type="button" id="photo-full">' . t('Photo entière') . '</button></p>'
        . '<p class="photo-crop-status" id="photo-crop-status" role="status"></p>'
        . '<div class="variant-dialog-actions"><button type="button" id="photo-cancel">' . t('Annuler') . '</button>'
        . '<button type="button" class="primary" id="photo-ok">' . t('Valider la page') . '</button></div></dialog>'
        . '<script src="/assets/deposit-photo.js?v=81" defer></script>';
}
