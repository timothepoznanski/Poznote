<?php

require_once __DIR__ . '/lib/app-secret.php';
require_once __DIR__ . '/lib/share-access.php';

function poznoteSharePasswordEncryptionKey(): string {
    return poznoteAppSecretKey();
}

function poznoteEncryptSharePassword(?string $plainPassword): ?string {
    $plainPassword = trim((string)$plainPassword);
    if ($plainPassword === '') {
        return null;
    }

    if (!function_exists('openssl_encrypt')) {
        throw new RuntimeException('OpenSSL encryption support is required to store recoverable share passwords.');
    }

    $iv = random_bytes(12);
    $tag = '';
    $cipher = openssl_encrypt($plainPassword, 'aes-256-gcm', poznoteSharePasswordEncryptionKey(), OPENSSL_RAW_DATA, $iv, $tag);
    if ($cipher === false) {
        throw new RuntimeException('Could not encrypt share password.');
    }

    return 'enc1:' . base64_encode($iv . $tag . $cipher);
}

function poznoteDecryptSharePassword(?string $storedPassword): string {
    $storedPassword = trim((string)$storedPassword);
    if ($storedPassword === '') {
        return '';
    }

    if (strncmp($storedPassword, 'enc1:', 5) !== 0) {
        return $storedPassword;
    }

    if (!function_exists('openssl_decrypt')) {
        return '';
    }

    $data = base64_decode(substr($storedPassword, 5), true);
    if ($data === false || strlen($data) < 29) {
        return '';
    }

    $iv = substr($data, 0, 12);
    $tag = substr($data, 12, 16);
    $cipher = substr($data, 28);
    $plain = openssl_decrypt($cipher, 'aes-256-gcm', poznoteSharePasswordEncryptionKey(), OPENSSL_RAW_DATA, $iv, $tag);

    return $plain !== false ? $plain : '';
}

/**
 * A note reached through a shared folder can be exempted from the password of
 * that folder share, one note at a time (the padlock on the Shares page). The
 * exemption lives on the note's row in `shared_notes`: its own share row when
 * it has one, otherwise the marker row (access_mode NULL) that also carries a
 * per-note block, so the folder share and its other notes stay untouched.
 *
 * Only the password is waived: a folder share restricted to specific users
 * keeps asking those visitors to log in.
 */
function poznoteNoteIsFolderPasswordExempt(PDO $con, int $noteId): bool {
    if ($noteId <= 0) {
        return false;
    }

    try {
        $stmt = $con->prepare('SELECT 1 FROM shared_notes WHERE note_id = ? AND COALESCE(password_exempt, 0) = 1 LIMIT 1');
        $stmt->execute([$noteId]);
        return $stmt->fetchColumn() !== false;
    } catch (Throwable $e) {
        // A database missing the column (never migrated) simply has no exemption.
        return false;
    }
}

/**
 * Minimum length of a share password (GHSA-xjrf-pv7g-w46j): anyone holding
 * the link can guess it, so a PIN would fall even with the unlock throttle of
 * lib/login-throttle.php. Counted in characters, after the trim the share
 * endpoints already apply.
 */
const POZNOTE_SHARE_PASSWORD_MIN_LENGTH = 8;

/**
 * Whether a share password may be stored. An empty password removes the
 * protection and is always accepted. A password equal to one already stored
 * for the share is accepted whatever its length: the share settings dialog
 * sends the current password back on every save, and shares created before
 * the minimum existed must keep working and stay editable.
 *
 * @param string[] $existingHashes hashes currently stored for this share
 */
function poznoteSharePasswordAccepted(string $password, array $existingHashes = []): bool {
    if ($password === '') {
        return true;
    }
    if (mb_strlen($password, 'UTF-8') >= POZNOTE_SHARE_PASSWORD_MIN_LENGTH) {
        return true;
    }
    foreach ($existingHashes as $hash) {
        if (is_string($hash) && $hash !== '' && password_verify($password, $hash)) {
            return true;
        }
    }
    return false;
}

/**
 * The 400 body the share endpoints send for a refused password.
 */
function poznoteSharePasswordTooShortResponse(): array {
    return [
        'success' => false,
        'error' => t(
            'public.errors.password_too_short',
            ['count' => POZNOTE_SHARE_PASSWORD_MIN_LENGTH],
            'The password must be at least {{count}} characters.'
        ),
        'error_code' => 'share_password_too_short',
        'min_length' => POZNOTE_SHARE_PASSWORD_MIN_LENGTH,
    ];
}
