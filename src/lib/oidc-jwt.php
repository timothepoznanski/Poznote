<?php
/**
 * Checking the signature of a JWT issued by the OIDC provider.
 *
 * Two kinds of token come through here: the id_token of a sign-in and the JWT
 * Bearer tokens the REST API accepts (public/oidc.php does the claims; this
 * file does only the signature and the key that checks it).
 *
 * Until 7.1 only RS256 was accepted. Providers that sign with an elliptic
 * curve key (Authelia, Zitadel, Keycloak when told to) were refused, which is
 * discussion #1862. The algorithms are a table: adding one later (ML-DSA once
 * JOSE settles on it and OpenSSL in PHP can check it) is one line plus its key
 * conversion, not a rewrite.
 *
 * What an upgrade must not change: an RS256 token is checked exactly as
 * before (same key choice, same PEM, never filtered by the provider's
 * advertised list), so a working sign-in keeps working.
 *
 * What stays refused, on purpose: "none" and every HMAC algorithm (HS256…).
 * An HMAC "signed" with the provider's public key is the classic algorithm
 * confusion attack, so the algorithm in the header is only ever accepted when
 * it is in the table, and the key must be of the type the table names.
 *
 * Pure: no session, no database, no config, so tests/oidc-jwt.test.php can
 * pin it down.
 */

function oidc_base64url_encode($data) {
    return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
}

function oidc_base64url_decode($data) {
    $data = strtr((string)$data, '-_', '+/');
    $pad = strlen($data) % 4;
    if ($pad) {
        $data .= str_repeat('=', 4 - $pad);
    }
    return base64_decode($data, true);
}

function oidc_asn1_len($len) {
    if ($len < 128) {
        return chr($len);
    }
    $out = '';
    while ($len > 0) {
        $out = chr($len & 0xff) . $out;
        $len >>= 8;
    }
    return chr(0x80 | strlen($out)) . $out;
}

function oidc_asn1_int($data) {
    $data = ltrim($data, "\x00");
    if ($data === '') {
        $data = "\x00";
    }
    if (ord($data[0]) > 0x7f) {
        $data = "\x00" . $data;
    }
    return "\x02" . oidc_asn1_len(strlen($data)) . $data;
}

function oidc_asn1_seq($data) {
    return "\x30" . oidc_asn1_len(strlen($data)) . $data;
}

function oidc_asn1_bit_string($data) {
    // 0 unused bits
    $data = "\x00" . $data;
    return "\x03" . oidc_asn1_len(strlen($data)) . $data;
}

function oidc_asn1_oid($oid) {
    $parts = array_map('intval', explode('.', $oid));
    $first = (40 * $parts[0]) + $parts[1];
    $out = chr($first);
    for ($i = 2; $i < count($parts); $i++) {
        $v = $parts[$i];
        $tmp = '';
        do {
            $tmp = chr($v & 0x7f) . $tmp;
            $v >>= 7;
        } while ($v > 0);
        $tmpLen = strlen($tmp);
        for ($j = 0; $j < $tmpLen - 1; $j++) {
            $tmp[$j] = chr(ord($tmp[$j]) | 0x80);
        }
        $out .= $tmp;
    }
    return "\x06" . oidc_asn1_len(strlen($out)) . $out;
}

function oidc_rsa_jwk_to_pem($n_b64u, $e_b64u) {
    $n = oidc_base64url_decode($n_b64u);
    $e = oidc_base64url_decode($e_b64u);
    if ($n === false || $e === false) {
        return null;
    }

    $rsaPubKey = oidc_asn1_seq(oidc_asn1_int($n) . oidc_asn1_int($e));

    // AlgorithmIdentifier for rsaEncryption OID 1.2.840.113549.1.1.1 + NULL
    $algId = oidc_asn1_seq(oidc_asn1_oid('1.2.840.113549.1.1.1') . "\x05\x00");

    $spki = oidc_asn1_seq($algId . oidc_asn1_bit_string($rsaPubKey));

    $pem = "-----BEGIN PUBLIC KEY-----\n";
    $pem .= chunk_split(base64_encode($spki), 64, "\n");
    $pem .= "-----END PUBLIC KEY-----\n";
    return $pem;
}

/**
 * The signature algorithms accepted, by JOSE name. "kty" is the key type the
 * JWK must have; an elliptic curve algorithm also fixes the curve, the size of
 * a coordinate (and of r and s in the signature) and the curve's OID.
 *
 * @return array<string, array{kty: string, hash: int, crv?: string, bytes?: int, curve_oid?: string, openssl_curve?: string}>
 */
function poznoteOidcJwtAlgorithms(): array {
    return [
        'RS256' => ['kty' => 'RSA', 'hash' => OPENSSL_ALGO_SHA256],
        'RS384' => ['kty' => 'RSA', 'hash' => OPENSSL_ALGO_SHA384],
        'RS512' => ['kty' => 'RSA', 'hash' => OPENSSL_ALGO_SHA512],
        'ES256' => ['kty' => 'EC', 'hash' => OPENSSL_ALGO_SHA256, 'crv' => 'P-256', 'bytes' => 32,
            'curve_oid' => '1.2.840.10045.3.1.7', 'openssl_curve' => 'prime256v1'],
        'ES384' => ['kty' => 'EC', 'hash' => OPENSSL_ALGO_SHA384, 'crv' => 'P-384', 'bytes' => 48,
            'curve_oid' => '1.3.132.0.34', 'openssl_curve' => 'secp384r1'],
        'ES512' => ['kty' => 'EC', 'hash' => OPENSSL_ALGO_SHA512, 'crv' => 'P-521', 'bytes' => 66,
            'curve_oid' => '1.3.132.0.35', 'openssl_curve' => 'secp521r1'],
    ];
}

/**
 * Whether a token signed with $alg is accepted.
 *
 * $advertised is the provider's id_token_signing_alg_values_supported (pass
 * null for tokens it does not describe, such as API access tokens). When it is
 * a non-empty list, an algorithm it does not name is refused, which narrows
 * what a forged header can ask for. RS256 is never filtered by it: it was the
 * only algorithm before and some providers list it loosely, so filtering it
 * could lock out an install that signs in today.
 *
 * @param mixed $advertised
 */
function poznoteOidcJwtAlgorithmAccepted($alg, $advertised = null): bool {
    if (!is_string($alg) || !isset(poznoteOidcJwtAlgorithms()[$alg])) {
        return false;
    }
    if ($alg === 'RS256' || !is_array($advertised) || $advertised === []) {
        return true;
    }
    return in_array($alg, $advertised, true);
}

/**
 * The algorithms accepted, for an error message.
 */
function poznoteOidcJwtAlgorithmNames(): string {
    return implode(', ', array_keys(poznoteOidcJwtAlgorithms()));
}

/**
 * Whether a JWK can check a token signed with $alg: a signing key (or one
 * that does not say), of the type the algorithm needs, and for an elliptic
 * curve on the algorithm's curve. The JWK's own "alg" is not read: for RSA the
 * hash comes from the token header, for EC the curve already fixes it, and
 * reading it would refuse keys that sign in today.
 *
 * @param mixed $jwk
 */
function poznoteOidcJwkMatchesAlgorithm($jwk, string $alg): bool {
    $spec = poznoteOidcJwtAlgorithms()[$alg] ?? null;
    if ($spec === null || !is_array($jwk)) {
        return false;
    }
    if (($jwk['use'] ?? 'sig') !== 'sig') {
        return false;
    }
    if (($jwk['kty'] ?? '') !== $spec['kty']) {
        return false;
    }
    if ($spec['kty'] === 'EC' && ($jwk['crv'] ?? '') !== $spec['crv']) {
        return false;
    }
    return true;
}

/**
 * The key of the set whose "kid" is $kid and that can check $alg, or null.
 *
 * @param array<mixed> $keys
 * @param mixed $kid
 * @return array<string, mixed>|null
 */
function poznoteOidcFindJwkByKid(array $keys, $kid, string $alg): ?array {
    if (!is_string($kid) || $kid === '') {
        return null;
    }
    foreach ($keys as $jwk) {
        if (poznoteOidcJwkMatchesAlgorithm($jwk, $alg) && isset($jwk['kid']) && $jwk['kid'] === $kid) {
            return $jwk;
        }
    }
    return null;
}

/**
 * The key that checks a token: the one its header names by "kid", otherwise
 * the first key that can check its algorithm. The fallback is the behaviour
 * RS256 always had (a provider with one key and no kid), kept for every
 * algorithm; the signature check still decides.
 *
 * @param array<mixed> $keys
 * @param array<mixed> $header
 * @return array<string, mixed>|null
 */
function poznoteOidcSelectJwk(array $keys, array $header, string $alg): ?array {
    $byKid = poznoteOidcFindJwkByKid($keys, $header['kid'] ?? null, $alg);
    if ($byKid !== null) {
        return $byKid;
    }
    foreach ($keys as $jwk) {
        if (poznoteOidcJwkMatchesAlgorithm($jwk, $alg)) {
            return $jwk;
        }
    }
    return null;
}

/**
 * The PEM of an elliptic curve JWK (uncompressed point x, y on the curve of
 * $alg), or null when the coordinates are missing or too long. A coordinate
 * shorter than the curve's size is padded: RFC 7518 asks for the full length,
 * some encoders drop leading zeros anyway.
 *
 * @param array<mixed> $jwk
 */
function poznoteOidcEcJwkToPem(array $jwk, string $alg): ?string {
    $spec = poznoteOidcJwtAlgorithms()[$alg] ?? null;
    if ($spec === null || $spec['kty'] !== 'EC' || !is_string($jwk['x'] ?? null) || !is_string($jwk['y'] ?? null)) {
        return null;
    }
    $x = oidc_base64url_decode($jwk['x']);
    $y = oidc_base64url_decode($jwk['y']);
    $size = $spec['bytes'];
    if ($x === false || $y === false || $x === '' || $y === '' || strlen($x) > $size || strlen($y) > $size) {
        return null;
    }
    $point = "\x04" . str_pad($x, $size, "\x00", STR_PAD_LEFT) . str_pad($y, $size, "\x00", STR_PAD_LEFT);

    // AlgorithmIdentifier: id-ecPublicKey 1.2.840.10045.2.1 and the named curve.
    $algId = oidc_asn1_seq(oidc_asn1_oid('1.2.840.10045.2.1') . oidc_asn1_oid($spec['curve_oid']));
    $spki = oidc_asn1_seq($algId . oidc_asn1_bit_string($point));

    return "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($spki), 64, "\n") . "-----END PUBLIC KEY-----\n";
}

/**
 * Whether an OpenSSL key is of the type (and curve) $alg needs.
 *
 * @param mixed $key
 */
function poznoteOidcKeyFitsAlgorithm($key, string $alg): bool {
    $spec = poznoteOidcJwtAlgorithms()[$alg] ?? null;
    if ($spec === null || !($key instanceof OpenSSLAsymmetricKey)) {
        return false;
    }
    $details = openssl_pkey_get_details($key);
    if (!is_array($details)) {
        return false;
    }
    if ($spec['kty'] === 'RSA') {
        return ($details['type'] ?? null) === OPENSSL_KEYTYPE_RSA;
    }
    return ($details['type'] ?? null) === OPENSSL_KEYTYPE_EC
        && ($details['ec']['curve_name'] ?? null) === $spec['openssl_curve'];
}

/**
 * The public key of a JWK, for $alg: its certificate (x5c) first, as before,
 * then its components (n, e for RSA; x, y for EC). A key of another type than
 * the algorithm needs is refused.
 *
 * @param mixed $jwk
 */
function poznoteOidcJwkPublicKey($jwk, string $alg): ?OpenSSLAsymmetricKey {
    $spec = poznoteOidcJwtAlgorithms()[$alg] ?? null;
    if ($spec === null || !is_array($jwk)) {
        return null;
    }

    if (!empty($jwk['x5c']) && is_array($jwk['x5c']) && !empty($jwk['x5c'][0]) && is_string($jwk['x5c'][0])) {
        $cert = "-----BEGIN CERTIFICATE-----\n" . chunk_split($jwk['x5c'][0], 64, "\n") . "-----END CERTIFICATE-----\n";
        $pk = @openssl_pkey_get_public($cert);
        if ($pk !== false && poznoteOidcKeyFitsAlgorithm($pk, $alg)) {
            return $pk;
        }
    }

    $pem = null;
    if ($spec['kty'] === 'RSA') {
        if (!empty($jwk['n']) && !empty($jwk['e']) && is_string($jwk['n']) && is_string($jwk['e'])) {
            $pem = oidc_rsa_jwk_to_pem($jwk['n'], $jwk['e']);
        }
    } else {
        $pem = poznoteOidcEcJwkToPem($jwk, $alg);
    }
    if (!is_string($pem) || $pem === '') {
        return null;
    }
    $pk = @openssl_pkey_get_public($pem);
    return ($pk !== false && poznoteOidcKeyFitsAlgorithm($pk, $alg)) ? $pk : null;
}

/**
 * The signature as openssl_verify() wants it. RSA signatures are used as
 * they are. A JWS elliptic curve signature is r and s side by side, each the
 * size of a coordinate (RFC 7518 section 3.4), and OpenSSL wants the DER
 * SEQUENCE of two INTEGERs; any other length is not a signature of $alg.
 */
function poznoteOidcJwsSignatureToOpenssl(string $signature, string $alg): ?string {
    $spec = poznoteOidcJwtAlgorithms()[$alg] ?? null;
    if ($spec === null || $signature === '') {
        return null;
    }
    if ($spec['kty'] === 'RSA') {
        return $signature;
    }
    $size = $spec['bytes'];
    if (strlen($signature) !== 2 * $size) {
        return null;
    }
    return oidc_asn1_seq(oidc_asn1_int(substr($signature, 0, $size)) . oidc_asn1_int(substr($signature, $size)));
}

/**
 * Whether $signature (as it travels in the JWT, base64url-decoded) signs
 * $signingInput ("header.payload") with $key under $alg.
 */
function poznoteOidcVerifyJwsSignature(string $signingInput, string $signature, OpenSSLAsymmetricKey $key, string $alg): bool {
    $spec = poznoteOidcJwtAlgorithms()[$alg] ?? null;
    if ($spec === null || !poznoteOidcKeyFitsAlgorithm($key, $alg)) {
        return false;
    }
    $der = poznoteOidcJwsSignatureToOpenssl($signature, $alg);
    if ($der === null) {
        return false;
    }
    return openssl_verify($signingInput, $der, $key, $spec['hash']) === 1;
}
