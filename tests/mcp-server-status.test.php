<?php
lib('mcp-server-status');

// The MCP server reports how its endpoint is protected (GHSA-558f-96pv-cm68),
// and Settings shows it to administrators. Only known modes are kept, and a
// busy MCP server must not write master.db on every call.

test('only the modes the MCP server sends are known', function () {
    foreach (['none', 'none-loopback', 'token', 'per-caller'] as $mode) {
        assertSame($mode, poznoteNormalizeMcpAuthMode($mode));
    }
    assertSame('token', poznoteNormalizeMcpAuthMode('  TOKEN '));
    assertSame(null, poznoteNormalizeMcpAuthMode('open'));
    assertSame(null, poznoteNormalizeMcpAuthMode(''));
    assertSame(null, poznoteNormalizeMcpAuthMode(null));
    assertSame(null, poznoteNormalizeMcpAuthMode(['token']));
});

test('a stored report is read back, anything else is no report', function () {
    assertSame(['mode' => 'none', 'at' => 1794000000], poznoteDecodeMcpServerStatus('{"mode":"none","at":1794000000}'));
    assertSame(null, poznoteDecodeMcpServerStatus(''));
    assertSame(null, poznoteDecodeMcpServerStatus(null));
    assertSame(null, poznoteDecodeMcpServerStatus('not json'));
    assertSame(null, poznoteDecodeMcpServerStatus('{"mode":"wide-open","at":1794000000}'));
    assertSame(null, poznoteDecodeMcpServerStatus('{"mode":"none","at":"1794000000"}'));
    assertSame(null, poznoteDecodeMcpServerStatus('{"mode":"none"}'));
});

test('a new mode is written at once, the same mode at most every ten minutes', function () {
    $now = 1794000000;
    assertTrue(poznoteMcpStatusNeedsWrite(null, 'none', $now), 'first report');
    assertTrue(poznoteMcpStatusNeedsWrite(['mode' => 'none', 'at' => $now - 5], 'token', $now), 'mode changed');
    assertFalse(poznoteMcpStatusNeedsWrite(['mode' => 'none', 'at' => $now - 5], 'none', $now), 'same mode, just written');
    assertTrue(poznoteMcpStatusNeedsWrite(['mode' => 'none', 'at' => $now - 600], 'none', $now), 'same mode, old enough');
});

test('a report older than a day is stale', function () {
    $now = 1794000000;
    assertTrue(poznoteMcpServerStatusIsFresh(['mode' => 'none', 'at' => $now - 6 * 3600], $now));
    assertFalse(poznoteMcpServerStatusIsFresh(['mode' => 'none', 'at' => $now - 86400], $now));
});
