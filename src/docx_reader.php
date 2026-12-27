<?php
declare(strict_types=1);
require_once __DIR__ . '/pdf_fonts.php';
require_once __DIR__ . '/pdf_reader.php'; // SheetUnreadable

// Lecteur DOCX minimal sans dépendance ni extension zip. Un DOCX ne contient
// aucune position : on rejoue la mise en page horizontale de chaque
// paragraphe (polices, tailles, tabulations, retraits, centrage) pour savoir
// quelle lettre se trouve sous chaque accord.

final class DocxReader
{
    private const NS = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';
    private const MAX_PART = 20_000_000;
    private const MAX_CHARS = 60_000;

    private DOMXPath $xpath;
    /** @var array<string, array> style -> propriétés, héritage déjà appliqué */
    private array $styles = [];
    private array $defaults = ['font' => 'Calibri', 'size' => 10.0, 'bold' => false, 'red' => false,
                               'spacing' => 0.0, 'hidden' => false];
    private float $defaultTab = 36.0;
    private float $textWidth = 453.6;
    /** @var array<string, true> polices sans table de largeurs, utilisées dans le texte */
    private array $unknownFonts = [];
    /** @var list<array> paragraphes : caractères et réglages, sans positions */
    private array $paragraphs = [];

    public function __construct(private string $zip)
    {
        $document = $this->part('word/document.xml');
        if ($document === null) {
            throw new SheetUnreadable(t('Ce fichier n’est pas un document Word lisible.'));
        }
        $this->readSettings();
        $this->readStyles();
        $this->readBody($document);
        $this->zip = '';
    }

    /** @return list<string> noms des polices dont les largeurs sont inconnues */
    public function unknownFonts(): array
    {
        return array_map('strval', array_keys($this->unknownFonts));
    }

    // ---------- Archive ZIP ----------

    private function part(string $name): ?DOMDocument
    {
        $xml = $this->zipEntry($name);
        if ($xml === null || $xml === '') {
            return null;
        }
        // Aucune déclaration DOCTYPE dans un DOCX normal : entités refusées.
        if (stripos($xml, '<!DOCTYPE') !== false || str_contains($xml, "\0")) {
            throw new SheetUnreadable(t('Ce document Word contient des éléments refusés.'));
        }
        $dom = new DOMDocument();
        return @$dom->loadXML($xml, LIBXML_NONET | LIBXML_COMPACT) ? $dom : null;
    }

    /** Contenu d'un fichier de l'archive, trouvé par le répertoire central. */
    private function zipEntry(string $name): ?string
    {
        $end = strrpos($this->zip, "PK\x05\x06");
        if ($end === false || strlen($this->zip) < $end + 22) {
            throw new SheetUnreadable(t('Ce fichier n’est pas un document Word lisible.'));
        }
        $info = unpack('vcount/Vsize/Voffset', $this->zip, $end + 10);
        $pos = $info['offset'];
        for ($i = 0; $i < $info['count']; $i++) {
            if (substr($this->zip, $pos, 4) !== "PK\x01\x02" || strlen($this->zip) < $pos + 46) {
                return null;
            }
            $entry = unpack('vflags/vmethod/x8/Vpacked/Vsize/vname/vextra/vcomment/x8/Vlocal', $this->zip, $pos + 8);
            if (substr($this->zip, $pos + 46, $entry['name']) !== $name) {
                $pos += 46 + $entry['name'] + $entry['extra'] + $entry['comment'];
                continue;
            }
            $local = $entry['local'];
            if (strlen($this->zip) < $local + 30 || ($entry['flags'] & 1) || $entry['size'] > self::MAX_PART) {
                throw new SheetUnreadable(t('Ce document Word est protégé, endommagé ou trop volumineux.'));
            }
            $lengths = unpack('vname/vextra', $this->zip, $local + 26);
            $data = substr($this->zip, $local + 30 + $lengths['name'] + $lengths['extra'], $entry['packed']);
            if ($entry['method'] === 8) {
                $data = @gzinflate($data, self::MAX_PART);
            }
            return is_string($data) ? $data : null;
        }
        return null;
    }

    // ---------- Styles et réglages ----------

    private static function attribute(?DOMNode $node, string $name): string
    {
        return $node instanceof DOMElement ? $node->getAttributeNS(self::NS, $name) : '';
    }

    private static function child(?DOMNode $node, string $name): ?DOMElement
    {
        for ($child = $node?->firstChild; $child !== null; $child = $child->nextSibling) {
            if ($child instanceof DOMElement && $child->localName === $name && $child->namespaceURI === self::NS) {
                return $child;
            }
        }
        return null;
    }

    private static function isOn(?DOMElement $node): bool
    {
        return !in_array(self::attribute($node, 'val'), ['0', 'false', 'off', 'none'], true);
    }

    private function readSettings(): void
    {
        $stop = $this->part('word/settings.xml')?->getElementsByTagNameNS(self::NS, 'defaultTabStop')->item(0);
        $value = (float)self::attribute($stop, 'val') / 20;
        $this->defaultTab = $value >= 5 ? $value : 36.0;
    }

    private function readStyles(): void
    {
        $theme = $this->zipEntry('word/theme/theme1.xml') ?? '';
        foreach (['minor', 'major'] as $kind) {
            $this->themeFonts[$kind] = preg_match("~<a:{$kind}Font>.*?<a:latin typeface=\"([^\"]+)\"~s", $theme, $m)
                ? $m[1] : 'Calibri';
        }
        $dom = $this->part('word/styles.xml');
        if ($dom === null) {
            return;
        }
        $default = $dom->getElementsByTagNameNS(self::NS, 'rPrDefault')->item(0);
        $this->defaults = $this->runProperties(self::child($default, 'rPr')) + $this->defaults;
        $nodes = [];
        foreach ($dom->getElementsByTagNameNS(self::NS, 'style') as $style) {
            $nodes[self::attribute($style, 'styleId')] = $style;
            if (self::attribute($style, 'type') === 'paragraph' && self::attribute($style, 'default') === '1') {
                $this->normalStyle = self::attribute($style, 'styleId');
            }
        }
        foreach ($nodes as $id => $style) {
            $run = $paragraph = [];
            for ($i = 0; $style !== null && $i < 20; $i++) {
                $run += $this->runProperties(self::child($style, 'rPr'));
                $paragraph += $this->paragraphProperties(self::child($style, 'pPr'));
                $style = $nodes[self::attribute(self::child($style, 'basedOn'), 'val')] ?? null;
            }
            $this->styles[$id] = ['run' => $run, 'paragraph' => $paragraph];
        }
    }

    /** @var array<string, string> */
    private array $themeFonts = ['minor' => 'Calibri', 'major' => 'Calibri'];
    private string $normalStyle = '';

    /** Propriétés présentes seulement : l'appelant complète par héritage. */
    private function runProperties(?DOMElement $rPr): array
    {
        $out = [];
        for ($node = $rPr?->firstChild; $node !== null; $node = $node->nextSibling) {
            switch ($node->localName) {
                case 'rFonts':
                    $font = self::attribute($node, 'ascii');
                    $themeName = self::attribute($node, 'asciiTheme');
                    if ($themeName !== '') {
                        $font = $this->themeFonts[str_starts_with($themeName, 'major') ? 'major' : 'minor'];
                    }
                    if ($font !== '') {
                        $out['font'] = $font;
                    }
                    break;
                case 'sz':
                    $size = (float)self::attribute($node, 'val') / 2;
                    if ($size >= 1 && $size <= 400) {
                        $out['size'] = $size;
                    }
                    break;
                case 'b': $out['bold'] = self::isOn($node); break;
                case 'vanish': $out['hidden'] = self::isOn($node); break;
                case 'spacing': $out['spacing'] = (float)self::attribute($node, 'val') / 20; break;
                case 'color':
                    $out['red'] = false;
                    if (preg_match('/^[0-9a-f]{6}$/i', self::attribute($node, 'val'))) {
                        [$r, $g, $b] = array_map(fn($h) => hexdec($h) / 255, str_split(self::attribute($node, 'val'), 2));
                        $out['red'] = $r > 0.55 && $r - $g > 0.30 && $r - $b > 0.30;
                    }
                    break;
            }
        }
        return $out;
    }

    private function paragraphProperties(?DOMElement $pPr): array
    {
        $out = [];
        $align = self::attribute(self::child($pPr, 'jc'), 'val');
        if ($align !== '') {
            $out['align'] = $align;
        }
        $indent = self::child($pPr, 'ind');
        if ($indent !== null) {
            $left = self::attribute($indent, 'left') !== ''
                ? self::attribute($indent, 'left') : self::attribute($indent, 'start');
            $out['indent'] = ((float)$left + (float)self::attribute($indent, 'firstLine')
                - (float)self::attribute($indent, 'hanging')) / 20;
        }
        $tabs = self::child($pPr, 'tabs');
        if ($tabs !== null) {
            $out['tabs'] = [];
            foreach ($tabs->getElementsByTagNameNS(self::NS, 'tab') as $tab) {
                if (self::attribute($tab, 'val') !== 'clear') {
                    $out['tabs'][] = (float)self::attribute($tab, 'pos') / 20;
                }
            }
            sort($out['tabs']);
        }
        return $out;
    }

    // ---------- Texte ----------

    private function readBody(DOMDocument $document): void
    {
        $this->xpath = new DOMXPath($document);
        $this->xpath->registerNamespace('w', self::NS);
        $this->xpath->registerNamespace('mc', 'http://schemas.openxmlformats.org/markup-compatibility/2006');
        $page = $this->xpath->query('//w:body/w:sectPr')->item(0);
        $margins = self::child($page, 'pgMar');
        $width = ((float)self::attribute(self::child($page, 'pgSz'), 'w')
            - (float)self::attribute($margins, 'left') - (float)self::attribute($margins, 'right')) / 20;
        $this->textWidth = $width > 100 ? $width : $this->textWidth;
        $total = 0;
        // Le bloc « Fallback » répète le contenu destiné aux anciens Word.
        foreach ($this->xpath->query('//w:body//w:p[not(ancestor::mc:Fallback)]') as $p) {
            $pPr = self::child($p, 'pPr');
            $style = $this->styles[self::attribute(self::child($pPr, 'pStyle'), 'val')]
                ?? $this->styles[$this->normalStyle] ?? ['run' => [], 'paragraph' => []];
            $settings = $this->paragraphProperties($pPr) + $style['paragraph']
                + ['align' => 'left', 'indent' => 0.0, 'tabs' => []];
            $chars = [];
            $hidden = false;
            // Un paragraphe peut contenir une zone de texte, lue à son tour.
            foreach ($this->xpath->query('.//w:r[count(ancestor::w:p) = ' . (1 + $this->depth($p)) . ']', $p) as $run) {
                $rPr = self::child($run, 'rPr');
                $character = $this->styles[self::attribute(self::child($rPr, 'rStyle'), 'val')]['run'] ?? [];
                $props = $this->runProperties($rPr) + $character + $style['run'] + $this->defaults;
                if ($props['hidden']) {
                    $hidden = true;
                    continue;
                }
                for ($node = $run->firstChild; $node !== null; $node = $node->nextSibling) {
                    $text = match ($node->localName) {
                        't' => $node->textContent, 'tab' => "\t", 'br', 'cr' => "\n",
                        'noBreakHyphen' => '-', default => '',
                    };
                    $text = str_replace("\u{A0}", ' ', $text);
                    foreach ($text === '' ? [] : mb_str_split($text) as $char) {
                        if (++$total > self::MAX_CHARS) {
                            throw new SheetUnreadable(t('Ce document contient trop de texte pour une partition.'));
                        }
                        if ($char === "\n") {
                            $this->paragraphs[] = ['chars' => $chars] + $settings;
                            $chars = [];
                        } else {
                            $chars[] = [$char, $props];
                            if (trim($char) !== '' && !self::isKnownFont($props['font'])) {
                                $this->unknownFonts[$props['font']] = true;
                            }
                        }
                    }
                }
            }
            if ($chars !== [] || !$hidden) { // masqué en entier : ne compte pas comme une ligne vide
                $this->paragraphs[] = ['chars' => $chars] + $settings;
            }
        }
    }

    private function depth(DOMNode $node): int
    {
        for ($n = 0, $up = $node->parentNode; $up !== null; $up = $up->parentNode) {
            $n += $up->localName === 'p' && $up->namespaceURI === self::NS ? 1 : 0;
        }
        return $n;
    }

    private static function isKnownFont(string $font): bool
    {
        return (bool)preg_match('/^(?:arial(?! (?:black|narrow|rounded))|helvetica|liberation|arimo|times|tinos'
            . '|calibri(?! light)|carlito|courier|cousine|consolas|.*\bmono\b|lucida console|menlo|monaco)/i', $font);
    }

    /**
     * Lignes de caractères positionnés, prêtes pour sheet_line_words().
     * $space : largeur de l'espace (en cadratin) dans les polices inconnues.
     */
    public function lines(float $space = 0.278): array
    {
        $lines = [];
        $blank = false;
        $widths = [];
        foreach ($this->paragraphs as $n => $paragraph) {
            $x = $paragraph['indent'];
            $glyphs = [];
            $size = 0.0;
            $end = $x;
            foreach ($paragraph['chars'] as [$char, $props]) {
                if ($char === "\t") {
                    $x = $this->nextTab($x, $paragraph['tabs']);
                    continue;
                }
                $key = $props['font'] . ($props['bold'] ? ' bold' : '');
                $widths[$key][$char] ??= $char === ' ' && !self::isKnownFont($props['font'])
                    ? $space : pdf_standard_widths($key, [$char])[0];
                $w = $widths[$key][$char] * $props['size'] + $props['spacing'];
                $glyphs[] = ['page' => 0, 'x' => $x, 'y' => 0.0, 'w' => $w, 'size' => $props['size'],
                             'text' => $char, 'red' => $props['red']];
                $x += $w;
                if ($char !== ' ') {
                    $end = $x;
                    $size = max($size, $props['size']);
                }
            }
            if ($size === 0.0) {
                $blank = true; // paragraphe vide : ligne blanche
                continue;
            }
            $shift = match ($paragraph['align']) {
                'center' => max(0, ($this->textWidth - $end) / 2),
                'right', 'end' => max(0, $this->textWidth - $end),
                default => 0,
            };
            foreach ($shift > 0 ? array_keys($glyphs) : [] as $i) {
                $glyphs[$i]['x'] += $shift;
            }
            $lines[] = ['page' => 0, 'column' => 0, 'y' => -(float)$n, 'size' => $size, 'glyphs' => $glyphs, 'blank' => $blank];
            $blank = false;
        }
        return $lines;
    }

    private function nextTab(float $x, array $tabs): float
    {
        foreach ($tabs as $stop) {
            if ($stop > $x + 0.01) {
                return $stop;
            }
        }
        return (floor($x / $this->defaultTab + 0.0001) + 1) * $this->defaultTab;
    }
}
