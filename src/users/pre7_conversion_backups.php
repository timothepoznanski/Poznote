<?php
/**
 * What the 7.0 conversion left behind, per account, for the administrator.
 *
 * Each account converted by Poznote 7.0 keeps a pre-7.0-html folder
 * (lib/html-note-migration.php): the complete backup taken just before the
 * conversion (poznote_backup_before_7.0.zip), the original HTML of every
 * converted note ({id}.html) and report.json. Nothing else reads that folder
 * once the account is converted, apart from the 7.0 notice, which offers the
 * backup only while it exists, so it can go once the administrator is happy
 * with the result.
 *
 * Behind GET / DELETE /api/v1/admin/pre7-conversion, which the "7.0
 * conversion" dialog of the Maintenance section of Settings calls.
 */

require_once dirname(__DIR__) . '/lib/html-note-migration.php';

/** Where the account folders are, as the orphan scanner finds them */
function poznotePre7UsersDir(): ?string
{
    $usersDir = dirname(SQLITE_DATABASE, 2) . '/users';
    if (!is_dir($usersDir)) {
        $usersDir = dirname(__DIR__) . '/data/users';
    }
    return is_dir($usersDir) ? $usersDir : null;
}

/**
 * What a pre-7.0-html folder holds. Pure apart from reading $keepDir, for the
 * tests.
 *
 * @return array{converted_notes:int, originals:int, backup_exists:bool, backup_size:int, backup_date:?string, folder_exists:bool, folder_size:int}
 */
function poznoteDescribePre7Folder(string $keepDir): array
{
    $row = [
        'converted_notes' => 0,
        'originals' => 0,
        'backup_exists' => false,
        'backup_size' => 0,
        'backup_date' => null,
        'folder_exists' => is_dir($keepDir) && !is_link($keepDir),
        'folder_size' => 0,
    ];
    if (!$row['folder_exists']) {
        return $row;
    }

    foreach (new DirectoryIterator($keepDir) as $file) {
        if ($file->isFile() && !$file->isLink() && preg_match('/^\d+\.html$/', $file->getFilename())) {
            $row['originals']++;
        }
    }

    // report.json names every note converted, including those that had no
    // HTML left to keep; the originals stand in when it is missing
    $report = is_file($keepDir . '/report.json') ? json_decode((string)@file_get_contents($keepDir . '/report.json'), true) : null;
    $row['converted_notes'] = is_array($report) && isset($report['notes']) && is_array($report['notes'])
        ? count($report['notes'])
        : $row['originals'];

    $backup = $keepDir . '/' . POZNOTE_PRE_7_BACKUP_NAME;
    if (is_file($backup) && !is_link($backup)) {
        $row['backup_exists'] = true;
        $row['backup_size'] = (int)@filesize($backup);
        $mtime = @filemtime($backup);
        $row['backup_date'] = $mtime ? date('c', $mtime) : null;
    }

    $row['folder_size'] = poznoteDirectoryBytes($keepDir);
    return $row;
}

/**
 * Removes $dir and what it holds. A symbolic link is removed, never followed:
 * deleteDirectory() of lib/paths.php resolves real paths, which would delete
 * the target of a link left in the folder.
 */
function poznoteRemovePre7Folder(string $dir): bool
{
    if (is_link($dir)) {
        return @unlink($dir);
    }
    if (!is_dir($dir)) {
        return true;
    }
    $files = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($files as $file) {
        $path = $file->getPathname();
        if ($file->isDir() && !$file->isLink()) {
            @rmdir($path);
        } else {
            @unlink($path);
        }
    }
    return @rmdir($dir) || !is_dir($dir);
}

/**
 * One row per account folder: what the conversion left, and, when asked, the
 * folder removed. $deleteUserIds null = delete nothing, [] = every account.
 *
 * @param int[]|null $deleteUserIds
 * @return array<int, array<string, mixed>>
 */
function poznoteScanPre7Conversion(?array $deleteUserIds = null): array
{
    $usersDir = poznotePre7UsersDir();
    if ($usersDir === null) {
        return [];
    }

    $names = [];
    try {
        require_once __DIR__ . '/db_master.php';
        foreach (getMasterConnection()->query('SELECT id, username FROM users') as $user) {
            $names[(int)$user['id']] = (string)$user['username'];
        }
    } catch (Throwable $e) {
        // master.db unreadable: the accounts are shown by their id
    }

    $userIds = array_values(array_filter(scandir($usersDir) ?: [], static function ($dir) use ($usersDir) {
        return ctype_digit((string)$dir) && is_dir($usersDir . '/' . $dir);
    }));
    sort($userIds, SORT_NUMERIC);

    $rows = [];
    foreach ($userIds as $userId) {
        $userId = (int)$userId;
        $userDir = $usersDir . '/' . $userId;
        $keepDir = $userDir . '/' . POZNOTE_PRE_7_HTML_DIR;
        // Shown in the dialog: relative to the installation, where the data
        // folder is mounted (./data next to docker-compose.yml)
        $row = [
            'user_id' => $userId,
            'username' => $names[$userId] ?? null,
            'path' => basename(dirname($usersDir)) . '/users/' . $userId . '/' . POZNOTE_PRE_7_HTML_DIR . '/',
            'deleted' => false,
            'error' => null,
        ];

        $wanted = $deleteUserIds !== null && ($deleteUserIds === [] || in_array($userId, $deleteUserIds, true));
        if ($wanted && is_dir($keepDir)) {
            // Not while the account is being converted: the backup and the
            // originals are written under this lock
            $lock = @fopen($userDir . '/.html-migration.lock', 'c');
            if ($lock && !flock($lock, LOCK_EX | LOCK_NB)) {
                fclose($lock);
                $row['error'] = 'conversion_in_progress';
            } else {
                $row['deleted'] = poznoteRemovePre7Folder($keepDir);
                if (!$row['deleted']) {
                    $row['error'] = 'delete_failed';
                }
                if ($lock) {
                    flock($lock, LOCK_UN);
                    fclose($lock);
                }
            }
        }

        $rows[] = $row + poznoteDescribePre7Folder($keepDir);
    }
    return $rows;
}
