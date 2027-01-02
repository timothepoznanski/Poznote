<?php
lib('personal-settings');

// GHSA-2pvh-5px8-fc6f: a member of a shared workspace works on the owner's
// database, but the AI and transcription servers, keys, tools, instructions
// and prompts they use are their own.

test('personal settings are those of the person signed in, not of the account that is open', function () {
    assertSame(7, poznotePersonalSettingsOwner(7, 1, false), 'member of a shared workspace');
    assertSame(1, poznotePersonalSettingsOwner(1, 1, false), 'own account');
    assertSame(0, poznotePersonalSettingsOwner(0, 1, false), 'nobody signed in is not the owner');
});

test('the MCP service token acts for the account it names', function () {
    assertSame(5, poznotePersonalSettingsOwner(1, 5, true));
});

test('with bob\'s account open, everyone uses their own settings or none', function () {
    $data = sys_get_temp_dir() . '/poznote-personal-' . bin2hex(random_bytes(6));
    mkdir($data . '/database', 0777, true);
    try {
        $output = (string)shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/fixtures/personal-settings-member.php')
            . ' ' . escapeshellarg($data) . ' 2>&1');
    } finally {
        shell_exec('rm -rf ' . escapeshellarg($data));
    }
    $answers = json_decode((string)(explode("\nANSWERS:", $output)[1] ?? ''), true);
    if (!is_array($answers)) {
        fail('no answer from the script: ' . substr($output, 0, 800));
    }

    $filled = fn(string $name, bool $restricted): array => [
        'ai' => "key-$name", 'stt' => "stt-$name", 'mcp' => ["mcp-$name"], 'restricted' => [$restricted],
        'instructions' => "instructions-$name", 'prompts' => ["prompt-$name"], 'disabled' => ["tool-$name"],
    ];
    $none = ['ai' => '', 'stt' => '', 'mcp' => [], 'restricted' => [], 'instructions' => '', 'prompts' => [], 'disabled' => []];

    assertSame($filled('bob', false), $answers[1], 'bob, the owner and an administrator');
    assertSame($filled('alice', true), $answers[2], 'alice, held to public hosts although bob is not');
    assertSame($none, $answers[3], 'carol, who set nothing up');
    assertSame($none, $answers[4], 'dave, who has no database yet');
});
