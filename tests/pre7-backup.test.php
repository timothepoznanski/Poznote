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
