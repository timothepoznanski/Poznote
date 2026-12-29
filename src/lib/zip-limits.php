<?php
/**
 * Opening an archive somebody else made (backup restore, imports).
 *
 * A few kilobytes of ZIP can unpack to gigabytes, and the size an archive
 * announces for a file is only what its author wrote there: extractTo()
 * unpacks whatever the file really holds. The size is therefore checked
 * before anything is unpacked, and held to while unpacking.
 */

/**
 * The announced size of the files of an archive, by top folder:
 * ['total' => bytes, 'dirs' => ['entries' => bytes, ...], 'files' => ['entries' => count, ...]].
 */
function poznoteZipSizes(ZipArchive $zip): array {
    $sizes = ['total' => 0, 'dirs' => [], 'files' => []];
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $stat = $zip->statIndex($i);
        if ($stat === false || substr($stat['name'], -1) === '/') {
            continue;
        }
        $path = poznoteZipEntryPath($stat['name']);
        $dir = strpos($path, '/') !== false ? strstr($path, '/', true) : '';
        $size = max(0, (int)$stat['size']);
        $sizes['total'] += $size;
        $sizes['dirs'][$dir] = ($sizes['dirs'][$dir] ?? 0) + $size;
        $sizes['files'][$dir] = ($sizes['files'][$dir] ?? 0) + 1;
    }
    return $sizes;
}

/** Where an entry goes below the target folder: never above it. */
function poznoteZipEntryPath(string $name): string {
    return implode('/', array_filter(explode('/', $name), static function (string $part): bool {
        return $part !== '' && $part !== '.' && $part !== '..';
    }));
}

/**
 * Unpack an archive like ZipArchive::extractTo(), refusing a file that holds
 * more, or less, than the archive announces. A symbolic link is written as
 * the small text file it is stored as.
 *
 * @return bool false when a file could not be unpacked whole (what was
 *         already written stays in $dir, for the caller to remove)
 */
function poznoteZipExtract(ZipArchive $zip, string $dir): bool {
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $stat = $zip->statIndex($i);
        $path = $stat !== false ? poznoteZipEntryPath($stat['name']) : '';
        if ($path === '') {
            continue;
        }
        $target = $dir . '/' . $path;
        if (substr($stat['name'], -1) === '/') {
            if (!is_dir($target) && !@mkdir($target, 0755, true)) {
                return false;
            }
            continue;
        }
        if (!is_dir(dirname($target)) && !@mkdir(dirname($target), 0755, true)) {
            return false;
        }

        $in = $zip->getStreamIndex($i);
        $out = $in !== false ? @fopen($target, 'wb') : false;
        if ($in === false || $out === false) {
            return false;
        }
        $left = (int)$stat['size'];
        $whole = true;
        while (!feof($in)) {
            $chunk = fread($in, 1048576);
            if ($chunk === false || strlen($chunk) > $left
                || ($chunk !== '' && fwrite($out, $chunk) !== strlen($chunk))) {
                $whole = false;
                break;
            }
            $left -= strlen($chunk);
        }
        fclose($in);
        fclose($out);
        if (!$whole || $left !== 0) {
            return false;
        }
    }
    return true;
}

/**
 * Read one entry in memory, or false when it cannot be: missing, damaged, or
 * too big for the memory PHP may use, which would end the request on a blank
 * error page.
 *
 * @param int $copies how many times the caller holds the content at once
 */
function poznoteZipReadEntry(ZipArchive $zip, int $index, int $copies = 1): string|false {
    $stat = $zip->statIndex($index);
    if ($stat === false || !poznoteFitsInMemory((int)$stat['size'] * max(1, $copies))) {
        return false;
    }
    return $zip->getFromIndex($index);
}

function poznoteFitsInMemory(int $bytes, ?int $limit = null, ?int $used = null): bool {
    $limit = $limit ?? ini_parse_quantity((string)ini_get('memory_limit'));
    if ($limit <= 0) {
        return true; // no limit
    }
    // Some room is left for the rest of the request
    return ($used ?? memory_get_usage()) + $bytes < $limit * 0.85;
}

/**
 * Whether an account may take in a backup of this size. A restore replaces
 * what the account holds, so it is the size of the backup that is compared
 * to the quota, not what it adds. An account already over it (a quota
 * lowered since) may still go back to something no bigger than what it has.
 */
function poznoteBackupFitsQuota(int $backup, int $quota, int $current): bool {
    return $quota <= 0 || $backup <= max($quota, $current);
}
