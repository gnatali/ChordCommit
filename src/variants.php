<?php
declare(strict_types=1);

// Variantes de jeu : catalogue et choix des membres.

/**
 * Classe à ajouter sur un fond de la couleur d'une variante : « fond-clair »
 * (texte noir) quand le noir y contraste mieux que le blanc, au sens des WCAG.
 * Le contraste atteint ainsi au moins 4,5 quelle que soit la couleur.
 * Même calcul en JavaScript dans l'aperçu de src/routes/admin.php.
 */
function variant_text_class(?string $color): string
{
    if (!preg_match('/^#[0-9a-f]{6}$/i', (string)$color)) {
        return '';
    }
    [$r, $g, $b] = array_map(static function (string $hex): float {
        $c = hexdec($hex) / 255;
        return $c <= 0.04045 ? $c / 12.92 : (($c + 0.055) / 1.055) ** 2.4;
    }, str_split(substr($color, 1), 2));
    // 0,179 : luminance où le noir et le blanc contrastent autant.
    return 0.2126 * $r + 0.7152 * $g + 0.0722 * $b > 0.179 ? ' fond-clair' : '';
}

/** Tri alphabétique des variantes : accents et casse ignorés. */
function sort_variants_alpha(array $variants): array
{
    usort($variants, static function (array $a, array $b): int {
        $byLabel = sort_key_text((string)$a['label']) <=> sort_key_text((string)$b['label']);
        return $byLabel !== 0 ? $byLabel : ((int)$a['id'] <=> (int)$b['id']);
    });
    return $variants;
}

/** Catalogue global « Variantes de jeu », toujours alphabétique. */
function variant_catalogue(): array
{
    return sort_variants_alpha(db()->query(
        'SELECT * FROM partitions_config_options WHERE deleted_at IS NULL')->fetchAll());
}

/** Ids des variantes cochées pour un membre (profil / fiche admin). */
function member_variant_ids(int $memberId): array
{
    $st = db()->prepare('SELECT config_option_id FROM partitions_member_variants WHERE member_id = ?');
    $st->execute([$memberId]);
    return array_map('intval', array_column($st->fetchAll(), 'config_option_id'));
}

/** Variantes cochées par membre : [member_id => [options catalogue]]. */
function member_variants_map(): array
{
    $map = [];
    foreach (db()->query('SELECT mv.member_id AS variant_member_id, o.* FROM partitions_member_variants mv
                            JOIN partitions_config_options o ON o.id = mv.config_option_id
                           WHERE o.deleted_at IS NULL')->fetchAll() as $r) {
        $map[(int)$r['variant_member_id']][] = $r;
    }
    foreach ($map as $memberId => $variants) {
        $map[$memberId] = sort_variants_alpha($variants);
    }
    return $map;
}

/** Options <option> des variantes cochées, filtrables par membre en JS. */
function variant_member_options(array $members, array $variantsByMember): string
{
    $html = '<option value="">— aucune —</option>';
    foreach ($members as $mm) {
        foreach ($variantsByMember[(int)$mm['id']] ?? [] as $o) {
            $html .= '<option value="' . (int)$o['id'] . '" data-member-id="' . (int)$mm['id'] . '">'
                   . e($o['label']) . '</option>';
        }
    }
    return $html;
}

/** La variante est-elle cochée pour ce membre ? (garde-fou serveur) */
function member_has_variant(int $memberId, int $optionId): bool
{
    $st = db()->prepare('SELECT 1 FROM partitions_member_variants mv
                           JOIN partitions_config_options o ON o.id = mv.config_option_id
                          WHERE mv.member_id = ? AND mv.config_option_id = ?
                            AND o.deleted_at IS NULL');
    $st->execute([$memberId, $optionId]);
    return (bool)$st->fetch();
}

/** Enregistre les variantes cochées d'un membre (ids validés catalogue). */
function save_member_variants(int $memberId, array $ids, array $actor, string $source): void
{
    $valid = [];
    foreach (variant_catalogue() as $o) {
        if (in_array((int)$o['id'], $ids, true)) $valid[] = (int)$o['id'];
    }
    db()->prepare('DELETE FROM partitions_member_variants WHERE member_id = ?')->execute([$memberId]);
    foreach ($valid as $id) {
        db()->prepare('INSERT INTO partitions_member_variants (member_id, config_option_id) VALUES (?,?)')
            ->execute([$memberId, $id]);
    }
    journal((int)$actor['id'], 'variant.member_selection', 'member', $memberId,
        ['source' => $source, 'variant_ids' => $valid]);
}

/** Cases à cocher « Variantes de jeu par morceau » d'un membre. */
function variant_fields(int $memberId): string
{
    $checked = member_variant_ids($memberId);
    $html = '<fieldset class="instruments"><legend>Variantes de jeu par morceau '
        . hint_html('Variantes de jeu par morceau',
            'Cochez les variantes que ce membre peut jouer — guitare Normal, Slide, 12 Cordes, '
            . 'Cajon, Shake… La liste est gérée par l’administrateur. Seules les variantes '
            . 'cochées sont proposées pour ce membre dans « Qui joue quoi » et les surcharges de set.')
        . '</legend>';
    foreach (variant_catalogue() as $o) {
        $html .= '<label class="check"><input type="checkbox" name="variants[]" value="'
               . (int)$o['id'] . '"' . (in_array((int)$o['id'], $checked, true) ? ' checked' : '')
               . '> <span class="badge' . variant_text_class($o['color']) . '" style="background:' . e($o['color'] ?: '#444') . '">'
               . e($o['label']) . '</span></label>';
    }
    return $html . '</fieldset>';
}
