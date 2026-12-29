<?php
lib('zip-limits');

// Archives made by somebody else (src/lib/zip-limits.php): the size they
// announce is checked against the quota before anything is unpacked, and
// held to while unpacking.

function withTestZip(array $files, callable $body, ?callable $alter = null): void
{
    $dir = sys_get_temp_dir() . '/poznote-zip-test-' . bin2hex(random_bytes(6));
    mkdir($dir . '/out', 0777, true);
    $zip = new ZipArchive();
    $zip->open($dir . '/a.zip', ZipArchive::CREATE);
    foreach ($files as $name => $content) {
        $content === null ? $zip->addEmptyDir($name) : $zip->addFromString($name, $content);
    }
    $zip->close();
    if ($alter) {
        file_put_contents($dir . '/a.zip', $alter(file_get_contents($dir . '/a.zip')));
    }
    try {
        $zip = new ZipArchive();
        assertSame(true, $zip->open($dir . '/a.zip'), 'archive opens');
        $body($zip, $dir . '/out');
        $zip->close();
    } finally {
        exec('rm -rf ' . escapeshellarg($dir));
    }
}

test('the size of an archive is known by folder before it is unpacked', function () {
    withTestZip(['database/a.sql' => str_repeat('x', 100), 'entries/1.md' => 'abc', 'entries/2.md' => 'abcd', 'attachments' => null, 'attachments/b.bin' => str_repeat("\0", 5000), 'index.html' => 'i'], function (ZipArchive $zip) {
        $sizes = poznoteZipSizes($zip);
        assertSame(5108, $sizes['total']);
        assertSame(['database' => 100, 'entries' => 7, 'attachments' => 5000, '' => 1], $sizes['dirs']);
        assertSame(2, $sizes['files']['entries']);
    });
});

test('an ordinary archive is unpacked whole, and nothing leaves the folder', function () {
    $files = ['entries/1.md' => 'one', 'attachments/deep/er/x.bin' => random_bytes(3000000), 'empty/' => '', '../../up.txt' => 'up', '/abs.txt' => 'abs', 'zero.txt' => ''];
    withTestZip($files, function (ZipArchive $zip, string $out) use ($files) {
        assertSame(true, poznoteZipExtract($zip, $out));
        assertSame('one', file_get_contents($out . '/entries/1.md'));
        assertSame(md5($files['attachments/deep/er/x.bin']), md5_file($out . '/attachments/deep/er/x.bin'));
        assertSame('up', file_get_contents($out . '/up.txt'), 'kept inside');
        assertSame('abs', file_get_contents($out . '/abs.txt'), 'kept inside');
        assertSame(true, is_dir($out . '/empty'));
        assertSame('', file_get_contents($out . '/zero.txt'));
        assertSame(false, file_exists(dirname($out, 2) . '/up.txt'));
    });
});

test('a file that holds more than its archive announces is not unpacked', function () {
    $lie = fn (string $bytes): string => str_replace(pack('V', 20000000), pack('V', 1000), $bytes);
    withTestZip(['a.txt' => str_repeat('0', 20000000)], function (ZipArchive $zip, string $out) {
        assertSame(1000, poznoteZipSizes($zip)['total'], 'what it announces');
        assertSame(false, poznoteZipExtract($zip, $out));
        assertSame(true, (int)@filesize($out . '/a.txt') <= 1000, 'nothing much written');
    }, $lie);
});

test('a backup is compared to the quota as a whole', function () {
    assertSame(true, poznoteBackupFitsQuota(500, 0, 0), 'no quota');
    assertSame(true, poznoteBackupFitsQuota(90, 100, 0));
    assertSame(false, poznoteBackupFitsQuota(110, 100, 50));
    assertSame(true, poznoteBackupFitsQuota(110, 100, 120), 'already over, back to something smaller');
    assertSame(false, poznoteBackupFitsQuota(130, 100, 120));
});

test('an entry too big for the memory is refused instead of ending the request', function () {
    assertSame(true, poznoteFitsInMemory(100, 1000, 100));
    assertSame(false, poznoteFitsInMemory(800, 1000, 100));
    assertSame(true, poznoteFitsInMemory(PHP_INT_MAX - 1000, 0, 0), 'no limit');
    withTestZip(['a.txt' => 'hello'], function (ZipArchive $zip) {
        assertSame('hello', poznoteZipReadEntry($zip, 0));
        assertSame(false, poznoteZipReadEntry($zip, 9), 'no such entry');
    });
});
