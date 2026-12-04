<?php
declare(strict_types=1);

// Run by docker/init.sh at startup: converts the rich-text (HTML) notes of
// every account to Markdown, the one-time migration of Poznote 7.0
// (lib/html-note-migration.php). Each account's database is opened the way a
// request of that account opens it (poznoteOpenAccountDatabase), so the
// schema bootstrap of db_connect.php runs in that account's context, with its
// attachment storage, and performs the conversion itself. An account that
// was already converted costs one COUNT query.
//
// The same conversion runs on an account's first request after the update,
// so a failure here never loses anything: it is logged and startup goes on.

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

// Poznote always reads its data from src/data (the data directory argument
// that init.sh passes to every maintenance script is that same folder).
function htmlMigrationLog(string $message): void
{
    fwrite(STDOUT, '[html-to-markdown] ' . $message . PHP_EOL);
}

try {
    require_once __DIR__ . '/../config.php';
    require_once __DIR__ . '/../lib/account-transfer.php';
    require_once __DIR__ . '/../lib/html-note-migration.php';
} catch (Throwable $e) {
    htmlMigrationLog('cannot load Poznote: ' . $e->getMessage());
    exit(1);
}

$usersDir = dirname(__DIR__) . '/data/users';
if (!is_dir($usersDir)) {
    htmlMigrationLog('no users directory, nothing to do');
    exit(0);
}

$userIds = [];
foreach (scandir($usersDir) ?: [] as $entry) {
    if (ctype_digit($entry) && is_file($usersDir . '/' . $entry . '/database/poznote.db')) {
        $userIds[] = (int)$entry;
    }
}
sort($userIds);

$failures = 0;
foreach ($userIds as $userId) {
    try {
        // Count first, so an account with nothing left to convert is not
        // logged at all.
        $probe = new PDO('sqlite:' . $usersDir . '/' . $userId . '/database/poznote.db');
        $probe->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pending = 0;
        try {
            $pending = (int)$probe->query('SELECT COUNT(*) FROM entries WHERE ' . POZNOTE_LEGACY_HTML_NOTE_SQL)->fetchColumn();
        } catch (Throwable $e) {
            $pending = 0; // no entries table yet: nothing to convert
        }
        $probe = null;
        if ($pending === 0) {
            continue;
        }

        htmlMigrationLog('account ' . $userId . ': ' . $pending . ' rich-text note(s) to convert');
        $con = poznoteOpenAccountDatabase($userId);
        $left = (int)$con->query('SELECT COUNT(*) FROM entries WHERE ' . POZNOTE_LEGACY_HTML_NOTE_SQL)->fetchColumn();
        if ($left > 0) {
            // The bootstrap skipped it (schema already current, lock held by
            // a request): run it here.
            $report = poznoteMigrateHtmlNotes($con, $usersDir . '/' . $userId, 'htmlMigrationLog', $userId);
            $left = (int)$con->query('SELECT COUNT(*) FROM entries WHERE ' . POZNOTE_LEGACY_HTML_NOTE_SQL)->fetchColumn();
            htmlMigrationLog('account ' . $userId . ': ' . $report['converted'] . ' converted, ' . $report['failed'] . ' failed');
        }
        htmlMigrationLog('account ' . $userId . ': ' . ($left === 0 ? 'done' : $left . ' note(s) left, retried on the next start'));
        if ($left > 0) {
            $failures++;
        }
    } catch (Throwable $e) {
        $failures++;
        htmlMigrationLog('account ' . $userId . ': ' . $e->getMessage());
    }
}

exit($failures > 0 ? 1 : 0);
