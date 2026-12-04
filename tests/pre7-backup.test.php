<?php
require_once dirname(__DIR__) . '/src/lib/html-note-migration.php';

// The backup taken before 7.0 converts an account (lib/html-note-migration.php)
// is skipped rather than allowed to fill the disk: twice its size must stay
// free where it is kept, and its size where it is built if that is another
// filesystem. The conversion goes on either way.

test('pre-7.0 backup: enough room on one filesystem', function () {
    $mb = 1024 * 1024;
    assertTrue(poznotePre7BackupFits(100 * $mb, 300 * $mb, 300 * $mb, true));
    assertFalse(poznotePre7BackupFits(100 * $mb, 250 * $mb, 10000 * $mb, true), 'twice the size plus a margin');
    assertFalse(poznotePre7BackupFits(100 * $mb, false, 300 * $mb, true), 'unknown free space is no room');
});

test('pre-7.0 backup: the temporary folder on another filesystem needs room too', function () {
    $mb = 1024 * 1024;
    assertTrue(poznotePre7BackupFits(100 * $mb, 300 * $mb, 200 * $mb, false));
    assertFalse(poznotePre7BackupFits(100 * $mb, 300 * $mb, 120 * $mb, false));
    assertFalse(poznotePre7BackupFits(100 * $mb, 300 * $mb, false, false));
});

test('pre-7.0 backup: kept with the originals of the converted notes', function () {
    assertSame('/data/users/7/pre-7.0-html/poznote_backup_before_7.0.zip', poznotePre7BackupPath('/data/users/7/'));
});

// Taken at every update of a 6.x database in place, rich-text notes or not,
// and never for a database just created or already at 7.0.
test('pre-7.0 backup: which bootstraps move a database to 7.0', function () {
    assertTrue(poznoteBootstrapMovesTo7(false, 56), 'a 6.x database');
    assertTrue(poznoteBootstrapMovesTo7(false, 12), 'an older one');
    assertTrue(poznoteBootstrapMovesTo7(false, 0), 'one without a version');
    assertFalse(poznoteBootstrapMovesTo7(true, 0), 'a database created right now');
    assertFalse(poznoteBootstrapMovesTo7(false, 57), 'already at 7.0');
    assertFalse(poznoteBootstrapMovesTo7(false, 58), 'a later schema');
});

// A second request of the same update, or a restore, must not build another
// archive: it would hold notes already converted and replace the good one.
test('pre-7.0 backup: not taken again once done, nor once the update is over', function () {
    $dir = sys_get_temp_dir() . '/poznote-pre7-' . bin2hex(random_bytes(4));
    mkdir($dir, 0755, true);
    $con = new PDO('sqlite::memory:');
    $con->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $con->exec('CREATE TABLE settings (key TEXT PRIMARY KEY, value TEXT)');
    try {
        $con->exec("INSERT INTO settings VALUES ('schema_version', '56'), ('pre7_backup_done', '1')");
        assertSame(null, poznoteBackUpAccountMovingTo7($con, $dir, 1), 'marker set: no backup');
        assertFalse(is_file(poznotePre7BackupPath($dir)));

        $con->exec("DELETE FROM settings WHERE key = 'pre7_backup_done'");
        $con->exec("UPDATE settings SET value = '57' WHERE key = 'schema_version'");
        assertSame(null, poznoteBackUpAccountMovingTo7($con, $dir, 1), 'another request finished the update');
        assertFalse(is_file(poznotePre7BackupPath($dir)));
    } finally {
        @unlink($dir . '/.html-migration.lock');
        @rmdir($dir);
    }
});
