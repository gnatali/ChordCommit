<?php
declare(strict_types=1);
require_once __DIR__ . '/i18n.php';

// Lecteur PDF minimal sans dépendance : rend chaque caractère avec sa
// position, sa largeur, sa taille et sa couleur, d'après les tables du
// fichier (ToUnicode, Encoding, Widths). Ne dessine rien et ne lit pas les
// images : un scan ne contient aucun caractère.
//
// Les fichiers viennent des membres : tout est borné (volume décompressé,
// nombre de caractères, profondeur, durée). Un fichier illisible lève
// SheetUnreadable, dont le message est affichable tel quel.

final class SheetUnreadable extends RuntimeException
{
}

/** Référence indirecte « 12 0 R ». */
final class PdfRef
{
    public function __construct(public int $id)
    {
    }
}

/** Nom « /Type ». */
final class PdfName
{
    public function __construct(public string $value)
    {
    }
}

/** Mot-clé ou opérateur (« obj », « Tj »…). */
final class PdfWord
{
    public function __construct(public string $value)
    {
    }
}

/** Dictionnaire « << … >> ». */
final class PdfDict
{
    /** @param array<string, mixed> $items */
    public function __construct(public array $items)
    {
    }
}

/**
 * Découpe la syntaxe PDF. Valeurs rendues : float, string (chaîne),
 * array (tableau), PdfName, PdfDict, PdfRef, PdfWord ; null à la fin.
 */
final class PdfLexer
{
    private const DELIMITERS = "\0\t\n\f\r ()<>[]{}/%";
    private const MAX_DEPTH = 40;
    private int $length;

    public function __construct(private string $data, public int $pos = 0)
    {
        $this->length = strlen($data);
    }

    public function skipSpaces(): void
    {
        while ($this->pos < $this->length) {
            $this->pos += strspn($this->data, "\0\t\n\f\r ", $this->pos);
            if ($this->pos >= $this->length || $this->data[$this->pos] !== '%') {
                return;
            }
            $this->pos += strcspn($this->data, "\r\n", $this->pos);
        }
    }

    public function value(int $depth = 0): mixed
    {
        if ($depth > self::MAX_DEPTH) {
            throw new SheetUnreadable(t('Ce PDF est endommagé : sa structure est illisible.'));
        }
        $this->skipSpaces();
        if ($this->pos >= $this->length) {
            return null;
        }
        $c = $this->data[$this->pos];
        if ($c === '/') {
            $n = strcspn($this->data, self::DELIMITERS, $this->pos + 1);
            $name = substr($this->data, $this->pos + 1, $n);
            $this->pos += $n + 1;
            return new PdfName((string)preg_replace_callback('/#([0-9a-f]{2})/i',
                fn($m) => chr((int)hexdec($m[1])), $name));
        }
        if ($c === '(') {
            return $this->literalString();
        }
        if ($c === '<') {
            return ($this->data[$this->pos + 1] ?? '') === '<'
                ? $this->dictionary($depth) : $this->hexString();
        }
        if ($c === '[') {
            $this->pos++;
            $items = [];
            while (true) {
                $this->skipSpaces();
                if ($this->pos >= $this->length) {
                    return $items;
                }
                if ($this->data[$this->pos] === ']') {
                    $this->pos++;
                    return $items;
                }
                $items[] = $this->value($depth + 1);
            }
        }
        if (strpos(')>]{}', $c) !== false) {
            $this->pos++;
            return new PdfWord($c);
        }
        $n = strcspn($this->data, self::DELIMITERS, $this->pos);
        $word = substr($this->data, $this->pos, $n);
        $this->pos += $n;
        if (!is_numeric($word)) {
            return new PdfWord($word);
        }
        if (ctype_digit($word)
            && preg_match('/\G\s+\d+\s+R(?![A-Za-z])/', $this->data, $m, 0, $this->pos)) {
            $this->pos += strlen($m[0]);
            return new PdfRef((int)$word);
        }
        return (float)$word;
    }

    private function dictionary(int $depth): PdfDict
    {
        $this->pos += 2;
        $items = [];
        while (true) {
            $this->skipSpaces();
            if (substr($this->data, $this->pos, 2) === '>>') {
                $this->pos += 2;
                break;
            }
            $key = $this->value($depth + 1);
            if (!$key instanceof PdfName) {
                break; // dictionnaire abîmé ou fin des données
            }
            $items[$key->value] = $this->value($depth + 1);
        }
        return new PdfDict($items);
    }

    private function hexString(): string
    {
        $end = strpos($this->data, '>', $this->pos);
        $end = $end === false ? $this->length : $end;
        $hex = (string)preg_replace('/[^0-9a-f]/i', '',
            substr($this->data, $this->pos + 1, $end - $this->pos - 1));
        $this->pos = $end + 1;
        return (string)hex2bin(strlen($hex) % 2 ? $hex . '0' : $hex);
    }

    private function literalString(): string
    {
        $out = '';
        $depth = 1;
        $i = $this->pos + 1;
        while ($i < $this->length) {
            $n = strcspn($this->data, '\\()', $i);
            $out .= substr($this->data, $i, $n);
            $i += $n;
            if ($i >= $this->length) {
                break;
            }
            $c = $this->data[$i++];
            if ($c === '(') {
                $depth++;
                $out .= $c;
            } elseif ($c === ')') {
                if (--$depth === 0) {
                    break;
                }
                $out .= $c;
            } elseif (preg_match('/\G[0-7]{1,3}/', $this->data, $m, 0, $i)) {
                $out .= chr((int)octdec($m[0]) & 255);
                $i += strlen($m[0]);
            } else {
                $c = $this->data[$i++] ?? '';
                if ($c === "\r" && ($this->data[$i] ?? '') === "\n") {
                    $i++;
                }
                $out .= ['n' => "\n", 'r' => "\r", 't' => "\t", 'b' => "\x08",
                         'f' => "\f", "\n" => '', "\r" => ''][$c] ?? $c;
            }
        }
        $this->pos = $i;
        return $out;
    }
}

final class PdfReader
{
    private const MAX_INFLATED = 40_000_000;
    private const MAX_GLYPHS = 60_000;
    private const MAX_PAGES = 60;
    private const MAX_SECONDS = 15.0;
    private const MAX_CODES = 70_000;

    /** @var array<int, mixed> */
    private array $objects = [];
    /** @var array<int, string> flux bruts, par objet */
    private array $streams = [];
    /** @var array<int, array> */
    private array $fonts = [];
    /** @var list<array{page:int,x:float,y:float,w:float,size:float,text:string,red:bool}> */
    private array $glyphs = [];
    private int $inflated = 0;
    private int $unknown = 0;
    private float $deadline;

    private function __construct(string $data)
    {
        $this->deadline = microtime(true) + self::MAX_SECONDS;
        if (!str_contains(substr($data, 0, 1024), '%PDF')) {
            throw new SheetUnreadable(t('Ce fichier n’est pas un PDF.'));
        }
        $this->loadObjects($data);
        if (preg_match('~/Encrypt\s*(?:\d+\s+\d+\s+R|<<)~', $data)) {
            throw new SheetUnreadable(t('Ce PDF est protégé : enregistrez-en une copie sans protection.'));
        }
        $this->readPages();
    }

    /**
     * Caractères positionnés, origine en bas à gauche de la page.
     * @return array{glyphs: list<array>, unknown: int} unknown : caractères
     *         dessinés sans correspondance connue avec une lettre
     */
    public static function read(string $data): array
    {
        $reader = new self($data);
        return ['glyphs' => $reader->glyphs, 'unknown' => $reader->unknown];
    }

    private function checkTime(): void
    {
        if (microtime(true) > $this->deadline) {
            throw new SheetUnreadable(t('Ce PDF est trop complexe pour être analysé.'));
        }
    }

    // ---------- Objets ----------

    /** Lit les objets dans l'ordre du fichier : une version récente remplace l'ancienne. */
    private function loadObjects(string $data): void
    {
        $lexer = new PdfLexer($data);
        $offset = 0;
        while (preg_match('/(?<!\d)(\d{1,9})\s+\d+\s+obj\b/', $data, $m, PREG_OFFSET_CAPTURE, $offset)) {
            $this->checkTime();
            $id = (int)$m[1][0];
            $lexer->pos = $m[0][1] + strlen($m[0][0]);
            $value = $lexer->value();
            $this->objects[$id] = $value;
            unset($this->streams[$id]);
            $lexer->skipSpaces();
            $offset = $lexer->pos;
            if (!$value instanceof PdfDict || substr($data, $offset, 6) !== 'stream') {
                continue;
            }
            $start = $offset + 6;
            $start += ($data[$start] ?? '') === "\r" ? 1 : 0;
            $start += ($data[$start] ?? '') === "\n" ? 1 : 0;
            $length = $value->items['Length'] ?? null;
            if (!is_float($length) || $length < 0 || $start + $length > strlen($data)
                || !preg_match('/\G\s*endstream/', $data, $x, 0, $start + (int)$length)) {
                $end = strpos($data, 'endstream', $start);
                $length = ($end === false ? strlen($data) : $end) - $start;
            }
            $this->streams[$id] = substr($data, $start, (int)$length);
            $offset = $start + (int)$length;
            if ($this->name($value->items['Type'] ?? null) === 'ObjStm') {
                $this->loadObjectStream($id, $value);
            }
        }
    }

    private function loadObjectStream(int $id, PdfDict $dict): void
    {
        $content = $this->streamData($id);
        $first = (int)$this->number($dict->items['First'] ?? null);
        $header = preg_split('/\s+/', trim(substr($content, 0, $first))) ?: [];
        $lexer = new PdfLexer($content);
        for ($i = 0; $i + 1 < count($header); $i += 2) {
            $lexer->pos = $first + (int)$header[$i + 1];
            $this->objects[(int)$header[$i]] = $lexer->value();
            unset($this->streams[(int)$header[$i]]);
        }
    }

    private function resolve(mixed $value): mixed
    {
        for ($i = 0; $value instanceof PdfRef && $i < 20; $i++) {
            $value = $this->objects[$value->id] ?? null;
        }
        return $value instanceof PdfRef ? null : $value;
    }

    /** @return array<string, mixed> */
    private function dict(mixed $value): array
    {
        $value = $this->resolve($value);
        return $value instanceof PdfDict ? $value->items : [];
    }

    private function list(mixed $value): array
    {
        $value = $this->resolve($value);
        return is_array($value) ? $value : [];
    }

    private function name(mixed $value): string
    {
        $value = $this->resolve($value);
        return $value instanceof PdfName ? $value->value : '';
    }

    private function number(mixed $value, float $default = 0.0): float
    {
        $value = $this->resolve($value);
        return is_float($value) ? $value : $default;
    }

    private function streamData(int $id): string
    {
        $data = $this->streams[$id] ?? '';
        $filter = $this->resolve($this->dict(new PdfRef($id))['Filter'] ?? null);
        foreach (is_array($filter) ? $filter : [$filter] as $f) {
            $data = match ($this->name($f)) {
                '' => $data,
                'FlateDecode', 'Fl' => $this->inflate($data),
                'ASCII85Decode', 'A85' => $this->ascii85($data),
                'ASCIIHexDecode', 'AHx' => (new PdfLexer('<' . $data . '>'))->value(),
                default => '', // image ou compression non prise en charge
            };
        }
        return is_string($data) ? $data : '';
    }

    /** Décompresse par morceaux : garde le début lisible d'un flux abîmé. */
    private function inflate(string $data): string
    {
        $context = inflate_init(ZLIB_ENCODING_DEFLATE);
        $out = '';
        foreach (str_split($data, 8192) as $chunk) {
            $part = @inflate_add($context, $chunk, ZLIB_SYNC_FLUSH);
            if ($part === false) {
                break;
            }
            $out .= $part;
            $this->inflated += strlen($part);
            if ($this->inflated > self::MAX_INFLATED) {
                throw new SheetUnreadable(t('Ce PDF est trop volumineux pour être analysé.'));
            }
            if (inflate_get_status($context) === ZLIB_STREAM_END) {
                break;
            }
        }
        return $out;
    }

    private function ascii85(string $data): string
    {
        $data = (string)preg_replace('/\s+/', '', $data);
        $data = str_replace('z', '!!!!!', explode('~', ltrim($data, '<~'))[0]);
        $out = '';
        foreach ($data === '' ? [] : str_split($data, 5) as $group) {
            $n = 0;
            foreach (str_split(str_pad($group, 5, 'u')) as $c) {
                $n = $n * 85 + ord($c) - 33;
            }
            $out .= substr(pack('N', $n & 0xFFFFFFFF), 0, strlen($group) - 1);
        }
        return $out;
    }

    // ---------- Pages ----------

    private function readPages(): void
    {
        $root = null;
        foreach ($this->objects as $object) {
            if ($object instanceof PdfDict && $this->name($object->items['Type'] ?? null) === 'Catalog') {
                $root = $object->items['Pages'] ?? null;
            }
        }
        $pages = [];
        $seen = [];
        $this->collectPages($root, null, null, $pages, $seen);
        foreach ($pages as $i => [$page, $resources, $rotate]) {
            $contents = $page['Contents'] ?? null;
            $code = '';
            foreach (is_array($this->resolve($contents)) ? $this->list($contents) : [$contents] as $part) {
                $code .= $part instanceof PdfRef ? $this->streamData($part->id) . "\n" : '';
            }
            // Une page pivotée est lue dans le sens où elle s'affiche.
            $matrix = [90 => [0, -1, 1, 0, 0, 0], 180 => [-1, 0, 0, -1, 0, 0],
                       270 => [0, 1, -1, 0, 0, 0]][(((int)$rotate) % 360 + 360) % 360] ?? [1, 0, 0, 1, 0, 0];
            $this->run($code, $this->dict($resources), $matrix, $i, 0);
        }
    }

    private function collectPages(mixed $node, mixed $resources, mixed $rotate, array &$pages, array &$seen): void
    {
        if ($node instanceof PdfRef) {
            if (isset($seen[$node->id])) {
                return; // arbre en boucle
            }
            $seen[$node->id] = true;
        }
        $dict = $this->dict($node);
        if ($dict === [] || count($pages) >= self::MAX_PAGES || count($seen) > 5000) {
            return;
        }
        $resources = $dict['Resources'] ?? $resources;
        $rotate = isset($dict['Rotate']) ? $this->number($dict['Rotate']) : $rotate;
        if (!isset($dict['Kids'])) {
            $pages[] = [$dict, $resources, $rotate ?? 0.0];
            return;
        }
        foreach ($this->list($dict['Kids']) as $kid) {
            if ($kid instanceof PdfRef) {
                $this->collectPages($kid, $resources, $rotate, $pages, $seen);
            }
        }
    }

    // ---------- Polices ----------

    /** @return array{wide:bool, widths:array<int,float>, default:float, text:array<int,string>} */
    private function font(mixed $ref): array
    {
        $key = $ref instanceof PdfRef ? $ref->id : -1;
        if ($key >= 0 && isset($this->fonts[$key])) {
            return $this->fonts[$key];
        }
        $dict = $this->dict($ref);
        $subtype = $this->name($dict['Subtype'] ?? null);
        $toUnicode = $dict['ToUnicode'] ?? null;
        $text = $toUnicode instanceof PdfRef ? $this->unicodeMap($this->streamData($toUnicode->id)) : [];
        $widths = [];
        $default = 0.556;
        if ($subtype === 'Type0') {
            $child = $this->dict($this->list($dict['DescendantFonts'] ?? null)[0] ?? null);
            $default = $this->number($child['DW'] ?? null, 1000.0) / 1000;
            $widths = $this->wideWidths($this->list($child['W'] ?? null));
        } else {
            $scale = $subtype === 'Type3'
                ? abs($this->number($this->list($dict['FontMatrix'] ?? null)[0] ?? null, 0.001)) : 0.001;
            $first = (int)$this->number($dict['FirstChar'] ?? null);
            foreach ($this->list($dict['Widths'] ?? null) as $i => $w) {
                $widths[$first + $i] = $this->number($w) * $scale;
            }
            $text += $this->simpleEncoding($dict['Encoding'] ?? null);
            if ($widths === []) {
                // Police standard, non décrite dans le fichier.
                $widths = pdf_standard_widths($this->name($dict['BaseFont'] ?? null), $text);
            }
        }
        $font = ['wide' => $subtype === 'Type0', 'widths' => $widths, 'default' => $default, 'text' => $text];
        if ($key >= 0) {
            $this->fonts[$key] = $font;
        }
        return $font;
    }

    /** Largeurs d'une police à codes sur deux octets : « 3 [500 600] » ou « 3 9 500 ». */
    private function wideWidths(array $list): array
    {
        $widths = [];
        for ($i = 0; $i + 1 < count($list) && count($widths) < self::MAX_CODES;) {
            $from = (int)$this->number($list[$i]);
            $next = $this->resolve($list[$i + 1]);
            if (is_array($next)) {
                foreach ($next as $j => $w) {
                    $widths[$from + $j] = $this->number($w) / 1000;
                }
                $i += 2;
                continue;
            }
            $w = $this->number($list[$i + 2] ?? null) / 1000;
            for ($code = $from, $to = min((int)$this->number($next), 65535); $code <= $to; $code++) {
                $widths[$code] = $w;
            }
            $i += 3;
        }
        return $widths;
    }

    /** @return array<int, string> code -> texte, police à codes sur un octet */
    private function simpleEncoding(mixed $encoding): array
    {
        $encoding = $this->resolve($encoding);
        $base = $this->name($encoding instanceof PdfDict ? ($encoding->items['BaseEncoding'] ?? null) : $encoding);
        $map = [];
        for ($code = 32; $code < 256; $code++) {
            $char = $base === 'MacRomanEncoding'
                ? @iconv('MACINTOSH', 'UTF-8', chr($code))
                : @mb_convert_encoding(chr($code), 'UTF-8', 'Windows-1252');
            if (is_string($char) && $char !== '') {
                $map[$code] = $char;
            }
        }
        $code = 0;
        foreach ($this->list($encoding instanceof PdfDict ? ($encoding->items['Differences'] ?? null) : null) as $item) {
            $item = $this->resolve($item);
            if (is_float($item)) {
                $code = (int)$item;
            } elseif ($item instanceof PdfName) {
                $char = pdf_glyph_text($item->value);
                if ($char !== null) {
                    $map[$code] = $char;
                } else {
                    unset($map[$code]);
                }
                $code++;
            }
        }
        return $map;
    }

    /** @return array<int, string> table ToUnicode : code -> texte */
    private function unicodeMap(string $cmap): array
    {
        $text = function (string $hex): string {
            $hex = strlen($hex) % 4 ? str_pad($hex, 4, '0', STR_PAD_LEFT) : $hex;
            return $hex === '' ? '' : (string)mb_convert_encoding((string)hex2bin($hex), 'UTF-8', 'UTF-16BE');
        };
        $map = [];
        preg_match_all('/beginbfchar(.*?)endbfchar/s', $cmap, $blocks);
        foreach ($blocks[1] as $block) {
            preg_match_all('/<([0-9a-f]{1,8})>\s*<([0-9a-f]{0,64})>/i', $block, $pairs, PREG_SET_ORDER);
            foreach ($pairs as $p) {
                $map[(int)hexdec($p[1])] = $text($p[2]);
            }
        }
        preg_match_all('/beginbfrange(.*?)endbfrange/s', $cmap, $blocks);
        foreach ($blocks[1] as $block) {
            preg_match_all('/<([0-9a-f]{1,4})>\s*<([0-9a-f]{1,4})>\s*(?:<([0-9a-f]{1,64})>|\[([^\]]*)\])/i',
                $block, $ranges, PREG_SET_ORDER);
            foreach ($ranges as $r) {
                $from = (int)hexdec($r[1]);
                if (isset($r[4])) {
                    preg_match_all('/<([0-9a-f]{1,64})>/i', $r[4], $items);
                    foreach ($items[1] as $j => $hex) {
                        $map[$from + $j] = $text($hex);
                    }
                    continue;
                }
                // Seul le dernier caractère avance d'un code au suivant.
                $hex = str_pad($r[3], 4, '0', STR_PAD_LEFT);
                $head = substr($hex, 0, -4);
                $last = (int)hexdec(substr($hex, -4));
                for ($code = $from, $to = (int)hexdec($r[2]); $code <= $to && count($map) < self::MAX_CODES; $code++) {
                    $map[$code] = $text($head . sprintf('%04x', ($last + $code - $from) & 0xFFFF));
                }
            }
        }
        return $map;
    }

    // ---------- Contenu des pages ----------

    private static function multiply(array $a, array $b): array
    {
        return [
            $a[0] * $b[0] + $a[1] * $b[2], $a[0] * $b[1] + $a[1] * $b[3],
            $a[2] * $b[0] + $a[3] * $b[2], $a[2] * $b[1] + $a[3] * $b[3],
            $a[4] * $b[0] + $a[5] * $b[2] + $b[4], $a[4] * $b[1] + $a[5] * $b[3] + $b[5],
        ];
    }

    private function show(string $bytes, array $state, array &$tm, int $page): void
    {
        $font = $state['font'];
        if ($font === null) {
            return;
        }
        $step = $font['wide'] ? 2 : 1;
        for ($i = 0; $i + $step <= strlen($bytes); $i += $step) {
            $code = $step === 2 ? ord($bytes[$i]) << 8 | ord($bytes[$i + 1]) : ord($bytes[$i]);
            $width = ($font['widths'][$code] ?? $font['default']) * $state['size'];
            $m = self::multiply([1, 0, 0, 1, 0, $state['rise']], self::multiply($tm, $state['ctm']));
            $scale = hypot($m[0], $m[1]);
            $text = $font['text'][$code] ?? '';
            // Un texte en travers (filigrane) n'appartient pas aux lignes.
            if ($m[0] > 0 && abs($m[1]) < 0.2 * $m[0]) {
                if ($text === '' || $text === "\u{FFFD}" || preg_match('/^\p{Co}/u', $text)) {
                    $this->unknown++;
                } elseif (count($this->glyphs) >= self::MAX_GLYPHS) {
                    throw new SheetUnreadable(t('Ce PDF contient trop de texte pour une partition.'));
                } else {
                    [$r, $g, $b] = $state['color'];
                    $this->glyphs[] = ['page' => $page, 'x' => $m[4], 'y' => $m[5],
                        'w' => $width * $state['stretch'] * $scale, 'size' => abs($state['size']) * $scale,
                        'text' => $text, 'red' => $r > 0.55 && $r - $g > 0.30 && $r - $b > 0.30];
                }
            }
            $advance = $width + $state['charSpace'] + ($step === 1 && $code === 32 ? $state['wordSpace'] : 0);
            $tm = self::multiply([1, 0, 0, 1, $advance * $state['stretch'], 0], $tm);
        }
    }

    /** Exécute les opérateurs de texte d'une page ou d'un bloc réutilisé. */
    private function run(string $code, array $resources, array $ctm, int $page, int $depth): void
    {
        $lexer = new PdfLexer($code);
        $state = ['ctm' => $ctm, 'color' => [0, 0, 0], 'font' => null, 'size' => 1.0, 'charSpace' => 0.0,
                  'wordSpace' => 0.0, 'leading' => 0.0, 'stretch' => 1.0, 'rise' => 0.0];
        $identity = [1, 0, 0, 1, 0, 0];
        $tm = $lineMatrix = $identity;
        $stack = [];
        $args = [];
        $count = 0;
        while (($token = $lexer->value()) !== null) {
            if (!$token instanceof PdfWord) {
                $args[] = $token;
                continue;
            }
            if (++$count % 500 === 0) {
                $this->checkTime();
            }
            $n = array_values(array_filter($args, 'is_float'));
            $first = $args[0] ?? null;
            $last = end($args);
            $args = [];
            $one = $n[0] ?? 0.0;
            switch ($token->value) {
                case 'q':
                    if (count($stack) < 500) {
                        $stack[] = $state;
                    }
                    break;
                case 'Q':
                    $state = array_pop($stack) ?? $state;
                    break;
                case 'cm':
                    if (count($n) === 6) {
                        $state['ctm'] = self::multiply($n, $state['ctm']);
                    }
                    break;
                case 'rg': case 'g': case 'k': case 'sc': case 'scn':
                    $state['color'] = match (count($n)) {
                        1 => [$one, $one, $one],
                        3 => $n,
                        4 => [1 - min(1, $n[0] + $n[3]), 1 - min(1, $n[1] + $n[3]), 1 - min(1, $n[2] + $n[3])],
                        default => $state['color'],
                    };
                    break;
                case 'BT':
                    $tm = $lineMatrix = $identity;
                    break;
                case 'Tf':
                    $state['size'] = $one;
                    $ref = $first instanceof PdfName
                        ? ($this->dict($resources['Font'] ?? null)[$first->value] ?? null) : null;
                    $state['font'] = $ref === null ? null : $this->font($ref);
                    break;
                case 'Tc': $state['charSpace'] = $one; break;
                case 'Tw': $state['wordSpace'] = $one; break;
                case 'TL': $state['leading'] = $one; break;
                case 'Tz': $state['stretch'] = $one / 100; break;
                case 'Ts': $state['rise'] = $one; break;
                case 'Tm':
                    if (count($n) === 6) {
                        $tm = $lineMatrix = $n;
                    }
                    break;
                case 'Td': case 'TD':
                    if (count($n) === 2) {
                        $state['leading'] = $token->value === 'TD' ? -$n[1] : $state['leading'];
                        $tm = $lineMatrix = self::multiply([1, 0, 0, 1, $n[0], $n[1]], $lineMatrix);
                    }
                    break;
                case '"':
                    if (count($n) === 2) {
                        [$state['wordSpace'], $state['charSpace']] = $n;
                    }
                    // pas de break : « " » passe aussi à la ligne et affiche
                case "'": case 'T*':
                    $tm = $lineMatrix = self::multiply([1, 0, 0, 1, 0, -$state['leading']], $lineMatrix);
                    if (is_string($last)) {
                        $this->show($last, $state, $tm, $page);
                    }
                    break;
                case 'Tj':
                    if (is_string($last)) {
                        $this->show($last, $state, $tm, $page);
                    }
                    break;
                case 'TJ':
                    foreach (is_array($last) ? $last : [] as $part) {
                        if (is_string($part)) {
                            $this->show($part, $state, $tm, $page);
                        } elseif (is_float($part)) {
                            $tm = self::multiply(
                                [1, 0, 0, 1, -$part / 1000 * $state['size'] * $state['stretch'], 0], $tm);
                        }
                    }
                    break;
                case 'Do':
                    $form = $last instanceof PdfName
                        ? ($this->dict($resources['XObject'] ?? null)[$last->value] ?? null) : null;
                    $dict = $this->dict($form);
                    if ($form instanceof PdfRef && $depth < 6 && $this->name($dict['Subtype'] ?? null) === 'Form') {
                        $matrix = array_map(fn($v) => $this->number($v), $this->list($dict['Matrix'] ?? null));
                        $this->run($this->streamData($form->id),
                            isset($dict['Resources']) ? $this->dict($dict['Resources']) : $resources,
                            self::multiply(count($matrix) === 6 ? $matrix : $identity, $state['ctm']),
                            $page, $depth + 1);
                    }
                    break;
                case 'ID': // image dans le texte de la page : octets à sauter
                    $lexer->pos = preg_match('/\sEI(?=\s|$)/', $code, $m, PREG_OFFSET_CAPTURE, $lexer->pos)
                        ? $m[0][1] + 3 : strlen($code);
                    break;
            }
        }
    }
}
