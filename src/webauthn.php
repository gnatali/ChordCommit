<?php
declare(strict_types=1);
require_once __DIR__ . '/i18n.php';

// Clés d'accès (passkeys WebAuthn), implémentation maison limitée et testée :
// attestation « none » uniquement, algorithmes ES256 (-7), RS256 (-257),
// EdDSA (-8). Aucune bibliothèque externe (pas de Composer sur OVH), aucune
// dépendance réseau. La clé privée ne quitte jamais l'appareil du membre ;
// le serveur ne stocke que la clé publique (PEM), le compteur de signature
// et les métadonnées d'affichage. Connexion « discoverable » : aucun e-mail
// saisi, allowCredentials vide, resident key exigée à l'enregistrement.
// ATTENTION domaine : une clé est liée au RP id (domaine courant). Au
// changement de domaine, les clés devront être recréées (mot de passe en
// secours pendant la transition).

const PASSKEY_CHALLENGE_TTL = 300; // 5 minutes, usage unique

function b64url_encode(string $bin): string
{
    return rtrim(strtr(base64_encode($bin), '+/', '-_'), '=');
}

function b64url_decode(string $s): ?string
{
    if (!preg_match('/^[A-Za-z0-9_-]*={0,2}$/', $s)) {
        return null;
    }
    $bin = base64_decode(strtr($s, '-_', '+/'), true);
    return $bin === false ? null : $bin;
}

/** RP id = hôte de l'URL publique configurée (domaine courant). */
function passkey_rp_id(): string
{
    $host = parse_url(config()['base_url'] ?? '', PHP_URL_HOST);
    if (!$host) {
        $host = preg_replace('/:\d+$/', '', $_SERVER['HTTP_HOST'] ?? 'localhost');
    }
    return strtolower($host);
}

/** Origine attendue dans clientDataJSON (schéma://hôte[:port]). */
function passkey_origin(): string
{
    $base = config()['base_url'] ?? '';
    $scheme = parse_url($base, PHP_URL_SCHEME) ?: 'https';
    $host = parse_url($base, PHP_URL_HOST) ?: passkey_rp_id();
    $port = parse_url($base, PHP_URL_PORT);
    return $scheme . '://' . $host . ($port ? ':' . $port : '');
}

function passkey_user_handle(int $userId): string
{
    return 'user-' . $userId; // opaque, stable, sans donnée personnelle
}

// ---------- CBOR minimal (décodage) ----------
// Suffisant pour attestationObject et clé COSE : entiers, chaînes d'octets,
// textes, tableaux, cartes (clés entières ou texte), booléens/null,
// longueurs indéfinies. Retourne [valeur, nouvel offset].
function cbor_decode(string $bin, int $offset = 0): array
{
    $len = strlen($bin);
    if ($offset >= $len) {
        throw new RuntimeException(t('CBOR tronqué'));
    }
    $initial = ord($bin[$offset++]);
    $major = $initial >> 5;
    $minor = $initial & 0x1f;
    $readArg = function () use ($bin, $len, $minor, &$offset): ?int {
        if ($minor < 24) {
            return $minor;
        }
        $bytes = [24 => 1, 25 => 2, 26 => 4, 27 => 8][$minor] ?? null;
        if ($bytes === null) {
            return null; // 31 = indéfini, géré par l'appelant
        }
        if ($offset + $bytes > $len) {
            throw new RuntimeException(t('CBOR tronqué'));
        }
        $value = 0;
        for ($i = 0; $i < $bytes; $i++) {
            $value = ($value << 8) | ord($bin[$offset++]);
        }
        return $value;
    };
    switch ($major) {
        case 0:
            return [$readArg(), $offset];
        case 1:
            return [-1 - $readArg(), $offset];
        case 2:
        case 3:
            if ($minor === 31) { // indéfini : morceaux jusqu'au break 0xff
                $out = '';
                while ($offset < $len && ord($bin[$offset]) !== 0xff) {
                    [$chunk, $offset] = cbor_decode($bin, $offset);
                    if (!is_string($chunk)) {
                        throw new RuntimeException(t('CBOR : morceau non textuel'));
                    }
                    $out .= $chunk;
                }
                $offset++; // break
                return [$out, $offset];
            }
            $n = $readArg();
            if ($n === null || $offset + $n > $len) {
                throw new RuntimeException(t('CBOR tronqué'));
            }
            $out = substr($bin, $offset, $n);
            return [$out, $offset + $n];
        case 4:
            $items = [];
            if ($minor === 31) {
                while ($offset < $len && ord($bin[$offset]) !== 0xff) {
                    [$v, $offset] = cbor_decode($bin, $offset);
                    $items[] = $v;
                }
                $offset++;
            } else {
                for ($i = 0, $n = $readArg(); $i < $n; $i++) {
                    [$v, $offset] = cbor_decode($bin, $offset);
                    $items[] = $v;
                }
            }
            return [$items, $offset];
        case 5:
            $map = [];
            $pairs = $minor === 31 ? null : $readArg();
            for ($i = 0; $pairs === null || $i < $pairs; $i++) {
                if ($pairs === null) {
                    if ($offset < $len && ord($bin[$offset]) === 0xff) {
                        $offset++;
                        break;
                    }
                }
                [$k, $offset] = cbor_decode($bin, $offset);
                [$v, $offset] = cbor_decode($bin, $offset);
                if (!is_int($k) && !is_string($k)) {
                    throw new RuntimeException(t('CBOR : clé de carte invalide'));
                }
                $map[$k] = $v;
            }
            return [$map, $offset];
        case 6: // tag : on décode la valeur étiquetée
            $readArg();
            return cbor_decode($bin, $offset);
        case 7:
            if ($minor === 20) return [false, $offset];
            if ($minor === 21) return [true, $offset];
            if ($minor === 22 || $minor === 23) return [null, $offset];
            if ($minor === 25) { $offset += 2; return [null, $offset]; } // float16 ignoré
            if ($minor === 26) { $offset += 4; return [null, $offset]; } // float32
            if ($minor === 27) { $offset += 8; return [null, $offset]; } // float64
            if ($minor === 24) { $offset += 1; return [null, $offset]; }
            throw new RuntimeException(t('CBOR : valeur simple inconnue'));
    }
    throw new RuntimeException(t('CBOR : type majeur inconnu'));
}

// ---------- Clé COSE -> PEM (SubjectPublicKeyInfo) ----------
function der_length(int $n): string
{
    if ($n < 128) {
        return chr($n);
    }
    $bytes = '';
    while ($n > 0) {
        $bytes = chr($n & 0xff) . $bytes;
        $n >>= 8;
    }
    return chr(0x80 | strlen($bytes)) . $bytes;
}

function der_tlv(int $tag, string $content): string
{
    return chr($tag) . der_length(strlen($content)) . $content;
}

function der_integer(string $bigEndian): string
{
    $bigEndian = ltrim($bigEndian, "\x00");
    if ($bigEndian === '') {
        $bigEndian = "\x00";
    }
    if (ord($bigEndian[0]) & 0x80) {
        $bigEndian = "\x00" . $bigEndian;
    }
    return der_tlv(0x02, $bigEndian);
}

function pem_from_der(string $der): string
{
    return "-----BEGIN PUBLIC KEY-----\n"
        . chunk_split(base64_encode($der), 64, "\n")
        . "-----END PUBLIC KEY-----\n";
}

/**
 * Convertit une clé COSE en PEM. Algorithmes acceptés :
 * ES256 (EC2 P-256, -7), RS256 (RSA, -257), EdDSA (OKP Ed25519, -8).
 * Lève RuntimeException sinon.
 */
function cose_key_to_pem(array $cose): array
{
    $kty = $cose[1] ?? null;
    $alg = $cose[3] ?? null;
    if ($kty === 2 && $alg === -7) { // EC2, courbe P-256 (crv=1)
        $x = $cose[-2] ?? null;
        $y = $cose[-3] ?? null;
        if (($cose[-1] ?? null) !== 1 || !is_string($x) || !is_string($y)
            || strlen($x) !== 32 || strlen($y) !== 32) {
            throw new RuntimeException(t('Clé EC256 invalide'));
        }
        $der = hex2bin('3059301306072a8648ce3d020106082a8648ce3d03010703420004') . $x . $y;
        return [pem_from_der($der), -7];
    }
    if ($kty === 3 && $alg === -257) { // RSA : -1 = n, -2 = e
        $n = $cose[-1] ?? null;
        $e = $cose[-2] ?? null;
        if (!is_string($n) || !is_string($e) || strlen($n) < 128) {
            throw new RuntimeException(t('Clé RSA invalide'));
        }
        $rsaKey = der_tlv(0x30, der_integer($n) . der_integer($e));
        $spki = der_tlv(0x30,
            der_tlv(0x30, hex2bin('06092a864886f70d0101010500'))
            . der_tlv(0x03, "\x00" . $rsaKey));
        return [pem_from_der($spki), -257];
    }
    if ($kty === 1 && $alg === -8) { // OKP Ed25519 (crv=6)
        $x = $cose[-2] ?? null;
        if (($cose[-1] ?? null) !== 6 || !is_string($x) || strlen($x) !== 32) {
            throw new RuntimeException(t('Clé Ed25519 invalide'));
        }
        $der = hex2bin('302a300506032b6570032100') . $x;
        return [pem_from_der($der), -8];
    }
    throw new RuntimeException(t('Algorithme de clé non pris en charge'));
}

/** Vérifie une signature d'assertion selon l'algorithme COSE stocké. */
function passkey_verify_signature(int $alg, string $pem, string $message, string $signature): bool
{
    if ($alg === -8) {
        // Ed25519 : la clé brute est les 32 derniers octets du SPKI.
        $der = base64_decode(preg_replace('/-----[^-]+-----|\s/', '', $pem));
        if ($der === false || strlen($der) < 32 || !function_exists('sodium_crypto_sign_verify_detached')) {
            return false;
        }
        try {
            return sodium_crypto_sign_verify_detached($signature, $message, substr($der, -32));
        } catch (Throwable) {
            return false;
        }
    }
    if ($alg === -7 || $alg === -257) {
        return openssl_verify($message, $signature, $pem, OPENSSL_ALGO_SHA256) === 1;
    }
    return false;
}

// ---------- Données d'authentificateur ----------
/**
 * Découpe authenticatorData. Retourne rpIdHash, flags, signCount et,
 * si attested credential data présent, credentialId + clé COSE.
 */
function parse_authenticator_data(string $authData): array
{
    if (strlen($authData) < 37) {
        throw new RuntimeException(t('Données d’authentificateur trop courtes'));
    }
    $out = [
        'rp_id_hash' => substr($authData, 0, 32),
        'flags'      => ord($authData[32]),
        'sign_count' => unpack('N', substr($authData, 33, 4))[1],
        'credential_id' => null,
        'cose_key' => null,
    ];
    if ($out['flags'] & 0x40) { // AT : attested credential data
        if (strlen($authData) < 55) {
            throw new RuntimeException(t('Données d’attestation tronquées'));
        }
        $credLen = unpack('n', substr($authData, 53, 2))[1];
        if (strlen($authData) < 55 + $credLen) {
            throw new RuntimeException(t('Identifiant de clé tronqué'));
        }
        $out['credential_id'] = substr($authData, 55, $credLen);
        [$cose] = cbor_decode($authData, 55 + $credLen);
        if (!is_array($cose)) {
            throw new RuntimeException(t('Clé COSE illisible'));
        }
        $out['cose_key'] = $cose;
    }
    return $out;
}

/** Vérifie clientDataJSON : type, défi, origine, pas de cross-origin. */
function verify_client_data(string $clientDataJson, string $expectedType, string $expectedChallengeB64): void
{
    $data = json_decode($clientDataJson, true);
    if (!is_array($data)) {
        throw new RuntimeException(t('clientDataJSON illisible'));
    }
    if (($data['type'] ?? '') !== $expectedType) {
        throw new RuntimeException(t('Type de cérémonie inattendu'));
    }
    if (!hash_equals($expectedChallengeB64, (string)($data['challenge'] ?? ''))) {
        throw new RuntimeException(t('Défi invalide ou rejoué'));
    }
    if (($data['origin'] ?? '') !== passkey_origin()) {
        throw new RuntimeException(t('Origine inattendue'));
    }
    if (!empty($data['crossOrigin'])) {
        throw new RuntimeException(t('Cérémonie cross-origin refusée'));
    }
}

/** Vérifie RP id hash et présence utilisateur (UP). UV préférée, non exigée. */
function verify_auth_data_common(array $parsed): void
{
    if (!hash_equals(hash('sha256', passkey_rp_id(), true), $parsed['rp_id_hash'])) {
        throw new RuntimeException(t('Domaine (RP id) inattendu'));
    }
    if (!($parsed['flags'] & 0x01)) {
        throw new RuntimeException(t('Présence utilisateur non attestée'));
    }
}

// ---------- Défis en session (usage unique, expiration courte) ----------
function passkey_issue_challenge(string $kind, ?int $userId = null): string
{
    start_session();
    $challenge = b64url_encode(random_bytes(32));
    $_SESSION['passkey_' . $kind] = [
        'challenge' => $challenge,
        'expires'   => time() + PASSKEY_CHALLENGE_TTL,
        'user_id'   => $userId,
    ];
    return $challenge;
}

/** Consomme le défi (même en cas d'échec : anti-rejeu). */
function passkey_consume_challenge(string $kind): array
{
    start_session();
    $stored = $_SESSION['passkey_' . $kind] ?? null;
    unset($_SESSION['passkey_' . $kind]);
    if (!is_array($stored) || ($stored['expires'] ?? 0) < time()) {
        throw new RuntimeException(t('Défi expiré, recommencez'));
    }
    return $stored;
}

// ---------- Accès base ----------
function passkeys_for_user(int $userId, bool $includeRevoked = false): array
{
    $sql = 'SELECT * FROM partitions_passkey_credentials WHERE user_id = ?'
         . ($includeRevoked ? '' : ' AND revoked_at IS NULL')
         . ' ORDER BY created_at';
    $st = db()->prepare($sql);
    $st->execute([$userId]);
    return $st->fetchAll();
}

function passkey_by_credential_id(string $credentialIdB64): ?array
{
    $st = db()->prepare('SELECT * FROM partitions_passkey_credentials WHERE credential_id = ?');
    $st->execute([$credentialIdB64]);
    return $st->fetch() ?: null;
}

/** Révoque une clé (idempotent) et journalise, sans donnée sensible. */
function revoke_passkey(array $cred, int $actorUserId, string $reason = 'manual'): void
{
    if (!empty($cred['revoked_at'])) {
        return;
    }
    db()->prepare('UPDATE partitions_passkey_credentials SET revoked_at = ? WHERE id = ?')
        ->execute([now(), $cred['id']]);
    journal($actorUserId, 'passkey.revoke', 'user', $cred['user_id'],
        ['name' => $cred['name'], 'reason' => $reason,
         'by_admin' => $actorUserId !== (int)$cred['user_id']]);
}
