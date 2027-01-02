<?php
/**
 * Whose personal settings does a request use?
 *
 * Most requests run on the account whose notes are open ($con). That account
 * is not always the person signed in: a member of a shared workspace works on
 * the owner's database, and so does someone given access to an account. What
 * a person set up for themselves, their own AI or transcription server with
 * its API key, their external tools, instructions and saved prompts, belongs
 * to the person and not to the notes. Read through $con it was the owner's: a
 * member's chat called the owner's servers with the owner's keys
 * (GHSA-2pvh-5px8-fc6f).
 *
 * So the functions that read those settings (ai_config.php, stt_config.php)
 * take no connection: they ask for the signed-in person's here.
 */

/**
 * The account whose personal settings apply, 0 when nobody is signed in.
 *
 * The MCP service token signs in as the default administrator whoever it acts
 * for: the account named by X-User-ID is the person then.
 */
function poznotePersonalSettingsOwner(int $signedInUserId, int $activeUserId, bool $serviceToken): int
{
    return max(0, $serviceToken ? $activeUserId : $signedInUserId);
}

/** poznotePersonalSettingsOwner() for the current request. */
function poznotePersonalSettingsUserId(): int
{
    return poznotePersonalSettingsOwner(
        (int)(getAuthenticatedUserId() ?? 0),
        (int)(getCurrentUserId() ?? 0),
        isApiServiceTokenRequest()
    );
}

/**
 * The database holding the personal settings of the person behind the
 * request: the open one in their own account, theirs opened for reading in
 * somebody else's. Null when it cannot be read, which means no personal
 * settings, never the ones of the account that is open.
 */
function poznotePersonalSettingsDb(): ?PDO
{
    global $con;

    $userId = poznotePersonalSettingsUserId();
    if ($userId <= 0) {
        return null;
    }
    if ($userId === (int)(getCurrentUserId() ?? 0)) {
        return $con instanceof PDO ? $con : null;
    }

    static $opened = [];
    if (!array_key_exists($userId, $opened)) {
        $opened[$userId] = null;
        require_once dirname(__DIR__) . '/users/UserDataManager.php';
        try {
            $dbPath = (new UserDataManager($userId))->getUserDatabasePath();
            // Someone who never opened their own account has no database yet
            if (is_file($dbPath)) {
                $own = new PDO('sqlite:' . $dbPath);
                $own->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
                $own->exec('PRAGMA busy_timeout = 5000');
                $own->exec('PRAGMA query_only = ON');
                $opened[$userId] = $own;
            }
        } catch (Exception $e) {
            error_log('personal-settings: cannot open the database of user ' . $userId . ': ' . $e->getMessage());
        }
    }
    return $opened[$userId];
}
