<?php
/**
 * A picture is stored and served as an image only when its bytes are one
 * (GHSA-h4wr-xhhh-h432): neither a filename extension nor the type written
 * in a data: URI decides it.
 */

require_once __DIR__ . '/../src/lib/attachments.php';
require_once __DIR__ . '/../src/lib/html-note-migration.php';

/** The smallest valid PNG: one transparent pixel. */
function imageSniffTestPng(): string
{
    return (string)base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==');
}

const IMAGE_SNIFF_TEST_HTML = "<!DOCTYPE html>\n<html><body><script>alert(document.domain)</script></body></html>\n";

test('image sniffing: the type of an image is read in its bytes', function () {
    assertSame('image/png', poznoteDetectedImageMimeType(imageSniffTestPng()), 'a real PNG');
    assertSame('image/gif', poznoteDetectedImageMimeType("GIF89a\x01\x00\x01\x00\x80\x00\x00\x00\x00\x00\xff\xff\xff\x21\xf9\x04\x01\x00\x00\x00\x00\x2c\x00\x00\x00\x00\x01\x00\x01\x00\x00\x02\x02\x44\x01\x00\x3b"), 'a real GIF');
    assertSame('image/svg+xml', poznoteDetectedImageMimeType('<?xml version="1.0"?><svg xmlns="http://www.w3.org/2000/svg" width="1" height="1"></svg>'), 'an SVG');
});

test('image sniffing: bytes that are not an image are never an image type', function () {
    assertSame(null, poznoteDetectedImageMimeType(IMAGE_SNIFF_TEST_HTML), 'an HTML page');
    assertSame(null, poznoteDetectedImageMimeType('just some text'), 'plain text');
    assertSame(null, poznoteDetectedImageMimeType(''), 'nothing');
});

test('loose image import: an HTML page named .png is stored with the type of its bytes', function () {
    // The rule the loose-image branch of the ZIP import now applies.
    $validation = poznoteValidateAttachmentFile('evil.png', null, IMAGE_SNIFF_TEST_HTML);
    assertTrue($validation['success'], 'a text file is not a blocked type');
    assertSame('text/html', $validation['mime_type'], 'stored as what it is, not image/png');
    assertSame(null, poznoteAttachmentInlineContentType(['file_type' => $validation['mime_type']]), 'so it is served as a download, not inline');

    $png = poznoteValidateAttachmentFile('photo.png', null, imageSniffTestPng());
    assertSame('image/png', $png['mime_type'], 'a real picture keeps its image type');
});

test('7.0 conversion: a data:image URI that holds no image is not stored as an attachment', function () {
    $html = '<p>x</p><img alt="evil" src="data:image/png;base64,' . base64_encode(IMAGE_SNIFF_TEST_HTML) . '">';
    $result = poznoteExtractDataImagesFromHtml($html, 12, []);
    assertSame($html, $result['content'], 'the tag is left as it is');
    assertSame([], $result['new_attachments'], 'nothing stored');
});
