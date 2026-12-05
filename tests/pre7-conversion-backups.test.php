<?php
require_once dirname(__DIR__) . '/src/users/pre7_conversion_backups.php';

// The "Conversion to 7.0" dialog of the Maintenance section: what the 7.0
// conversion left in each account's pre-7.0-html folder, and its removal.

function pre7ScanTempDir(): string
{
    $dir = sys_get_temp_dir() . '/pz-pre7-scan-' . bin2hex(random_bytes(4));
    mkdir($dir, 0755, true);
    return $dir;
}

test('a missing folder reports nothing', function () {
    $row = poznoteDescribePre7Folder(pre7ScanTempDir() . '/pre-7.0-html');
    assertFalse($row['folder_exists']);
    assertFalse($row['backup_exists']);
    assertSame(0, $row['converted_notes']);
    assertSame(0, $row['folder_size']);
});

test('the report counts the converted notes, the backup is described', function () {
    $keep = pre7ScanTempDir() . '/pre-7.0-html';
    mkdir($keep);
    file_put_contents($keep . '/12.html', '<p>a</p>');
    file_put_contents($keep . '/13.html', '<p>b</p>');
    file_put_contents($keep . '/report.json', json_encode(['notes' => ['12' => [], '13' => [], '14' => []]]));
    file_put_contents($keep . '/' . POZNOTE_PRE_7_BACKUP_NAME, str_repeat('z', 100));
    $row = poznoteDescribePre7Folder($keep);
    assertTrue($row['folder_exists']);
    assertSame(3, $row['converted_notes'], 'report.json names notes with no HTML kept too');
    assertSame(2, $row['originals']);
    assertTrue($row['backup_exists']);
    assertSame(100, $row['backup_size']);
    assertTrue(is_string($row['backup_date']));
    assertTrue($row['folder_size'] >= 100 + 16);
    poznoteRemovePre7Folder($keep);
});

test('without a report, the originals stand in for the count', function () {
    $keep = pre7ScanTempDir() . '/pre-7.0-html';
    mkdir($keep);
    file_put_contents($keep . '/7.html', 'x');
    file_put_contents($keep . '/notes.txt', 'not an original');
    $row = poznoteDescribePre7Folder($keep);
    assertSame(1, $row['converted_notes']);
    assertFalse($row['backup_exists']);
    poznoteRemovePre7Folder($keep);
});

test('removal deletes the folder but never follows a link out of it', function () {
    $base = pre7ScanTempDir();
    $outside = $base . '/outside';
    mkdir($outside);
    file_put_contents($outside . '/keep.txt', 'keep me');
    $keep = $base . '/pre-7.0-html';
    mkdir($keep . '/sub', 0755, true);
    file_put_contents($keep . '/sub/1.html', 'x');
    symlink($outside, $keep . '/link');
    assertTrue(poznoteRemovePre7Folder($keep));
    assertFalse(is_dir($keep));
    assertSame('keep me', file_get_contents($outside . '/keep.txt'), 'the target of a link survives');
});
