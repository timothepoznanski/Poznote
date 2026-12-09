<?php
/**
 * Brute-force protection for password checks: account logins (form, API
 * Basic Auth, two-factor) and share password unlocks (public_note.php,
 * public_folder.php).
 *
 * Strategy: progressive delay, not a hard lockout. Each consecutive failure
 * makes the next attempt slower (0s -> 1s -> 2s -> 4s ... capped), so a
 * legitimate user fumbling a few passwords is never locked out, while a
 * brute-forcer is throttled to a handful of guesses per minute. A very high
 * hard cap stays as a last-resort safety net against sustained attacks.
 *
 * Failures are counted per key in master.db (`login_attempts`). A request
 * carries several keys (the account or the share, plus the source IP) and the
 * highest count among them decides.
 */

if (!defined('LOGIN_DELAY_FREE_ATTEMPTS')) {
    define('LOGIN_DELAY_FREE_ATTEMPTS', 2);     // first N failures incur no delay
    define('LOGIN_DELAY_MAX_SECONDS', 10);      // per-attempt delay cap
    define('LOGIN_HARD_BLOCK_ATTEMPTS', 50);    // safety-net hard block threshold
    define('LOGIN_ATTEMPT_WINDOW_SECONDS', 15 * 60); // failures older than this are forgotten
}

function getLoginRateLimitConnection(): ?PDO {
    static $initialized = false;

    try {
        require_once dirname(__DIR__) . '/users/db_master.php';
        $con = getMasterConnection();
        if (!$initialized) {
            $con->exec('CREATE TABLE IF NOT EXISTS login_attempts (
                key TEXT PRIMARY KEY,
                attempts INTEGER NOT NULL DEFAULT 0,
                first_attempt_at INTEGER NOT NULL
            )');
            $initialized = true;
        }
        return $con;
    } catch (Throwable $e) {
        error_log('Poznote login rate limit storage unavailable: ' . $e->getMessage());
        return null;
    }
}

/**
 * Source address of the request. REMOTE_ADDR is used on purpose:
 * X-Forwarded-For is client-controlled.
 */
function poznoteRateLimitRemoteAddr(): string {
    return trim((string)($_SERVER['REMOTE_ADDR'] ?? ''));
}

/**
 * Rate limit keys of a login: per-account (primary) and per-source-IP (backstop).
 */
function getLoginRateLimitKeys(string $identifier): array {
    $keys = [];
    $identifier = strtolower(trim($identifier));
    if ($identifier !== '') {
        $keys[] = 'user:' . $identifier;
    }
    $remoteAddr = poznoteRateLimitRemoteAddr();
    if ($remoteAddr !== '') {
        $keys[] = 'ip:' . $remoteAddr;
    }
    return $keys;
}

/**
 * Rate limit keys of a share password unlock. A share is keyed by the stored
 * hash of the password being guessed, not by the token in the address: a
 * folder password is reachable through the folder page and through the page
 * of every note in it (`?folder_token=…&id=N`), and all of these must share
 * one counter. The hash never leaves the server, only its digest is stored.
 * The source-IP key has its own namespace so that guessing share passwords and
 * signing in do not reset or slow each other.
 *
 * @param string[] $passwordHashes stored hashes the submitted password is checked against
 */
function poznoteShareUnlockRateLimitKeys(array $passwordHashes): array {
    $keys = [];
    foreach ($passwordHashes as $hash) {
        $hash = (string)$hash;
        if ($hash !== '') {
            $keys[] = 'share:' . hash('sha256', $hash);
        }
    }
    $remoteAddr = poznoteRateLimitRemoteAddr();
    if ($remoteAddr !== '') {
        $keys[] = 'share-ip:' . $remoteAddr;
    }
    return array_values(array_unique($keys));
}

/**
 * Highest active failure count across the given keys, ignoring failures older
 * than the forget window.
 */
function poznoteRecentFailedAttemptCount(array $keys): int {
    $con = getLoginRateLimitConnection();
    if ($con === null) {
        return 0;
    }

    $maxAttempts = 0;
    try {
        $windowStart = time() - LOGIN_ATTEMPT_WINDOW_SECONDS;
        foreach ($keys as $key) {
            $stmt = $con->prepare('SELECT attempts FROM login_attempts WHERE key = ? AND first_attempt_at >= ?');
            $stmt->execute([$key, $windowStart]);
            $attempts = $stmt->fetchColumn();
            if ($attempts !== false) {
                $maxAttempts = max($maxAttempts, (int)$attempts);
            }
        }
    } catch (Throwable $e) {
        error_log('Poznote login rate limit check failed: ' . $e->getMessage());
    }

    return $maxAttempts;
}

function getRecentFailedLoginCount(string $identifier): int {
    return poznoteRecentFailedAttemptCount(getLoginRateLimitKeys($identifier));
}

/**
 * Delay (in seconds) to apply before processing an attempt, based on how many
 * recent failures precede it: 0 while under the free allowance, then doubling
 * (1, 2, 4, 8, ...) up to the cap.
 */
function computeLoginDelaySeconds(int $recentFailures): int {
    $over = $recentFailures - LOGIN_DELAY_FREE_ATTEMPTS;
    if ($over <= 0) {
        return 0;
    }

    $delay = 1 << ($over - 1); // 1, 2, 4, 8, ...
    return (int)min($delay, LOGIN_DELAY_MAX_SECONDS);
}

/**
 * Throttle an attempt carrying these keys. Sleeps a progressively longer time
 * as recent failures accumulate. Returns true when the hard safety-net block
 * is in effect and the caller should reject the attempt outright.
 */
function poznoteThrottleAttempt(array $keys, string $label): bool {
    $recentFailures = poznoteRecentFailedAttemptCount($keys);

    if ($recentFailures >= LOGIN_HARD_BLOCK_ATTEMPTS) {
        error_log("Poznote Auth: $label hard-blocked after $recentFailures failures");
        return true;
    }

    $delay = computeLoginDelaySeconds($recentFailures);
    if ($delay > 0) {
        sleep($delay);
    }

    return false;
}

function throttleLoginAttempt(string $identifier): bool {
    return poznoteThrottleAttempt(getLoginRateLimitKeys($identifier), "Login for '$identifier'");
}

function poznoteRecordFailedAttempt(array $keys): void {
    $con = getLoginRateLimitConnection();
    if ($con === null) {
        return;
    }

    try {
        $now = time();
        $windowStart = $now - LOGIN_ATTEMPT_WINDOW_SECONDS;
        // Opportunistically drop forgotten windows so the table stays small.
        $con->prepare('DELETE FROM login_attempts WHERE first_attempt_at < ?')->execute([$windowStart]);
        foreach ($keys as $key) {
            $con->prepare('INSERT INTO login_attempts (key, attempts, first_attempt_at) VALUES (?, 1, ?)
                ON CONFLICT(key) DO UPDATE SET attempts = attempts + 1')->execute([$key, $now]);
        }
    } catch (Throwable $e) {
        error_log('Poznote login rate limit record failed: ' . $e->getMessage());
    }
}

function recordFailedLoginAttempt(string $identifier): void {
    poznoteRecordFailedAttempt(getLoginRateLimitKeys($identifier));
}

function poznoteClearAttempts(array $keys): void {
    $con = getLoginRateLimitConnection();
    if ($con === null) {
        return;
    }

    try {
        foreach ($keys as $key) {
            $con->prepare('DELETE FROM login_attempts WHERE key = ?')->execute([$key]);
        }
    } catch (Throwable $e) {
        error_log('Poznote login rate limit clear failed: ' . $e->getMessage());
    }
}

function clearLoginRateLimit(string $identifier): void {
    poznoteClearAttempts(getLoginRateLimitKeys($identifier));
}
