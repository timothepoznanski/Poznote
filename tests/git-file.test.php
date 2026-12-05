<?php
lib('git-file');

// Discussion #1852: a code block copied from a file of a Git repository. The
// person pastes the address of the file as the provider shows it; the server
// finds the provider, the repository, the ref and the path in it.

test('git file: the page of a file on each provider is understood', function () {
    $github = poznoteGitFileParseUrl('https://github.com/owner/repo/blob/main/conf/site.conf#L10-L40');
    assertSame('github', $github['provider']);
    assertSame('https://api.github.com', $github['api_base']);
    assertSame('api.github.com', $github['host']);
    assertSame('owner/repo', $github['repo']);
    assertSame(['main', 'conf', 'site.conf'], $github['rest']);
    assertSame([10, 40], $github['lines']);

    $raw = poznoteGitFileParseUrl('https://raw.githubusercontent.com/owner/repo/refs/heads/dev/a.yml');
    assertSame('github', $raw['provider']);
    assertSame(['dev', 'a.yml'], $raw['rest']);

    $enterprise = poznoteGitFileParseUrl('https://ghe.example.com/owner/repo/blob/v1.2/x.py');
    assertSame('https://ghe.example.com/api/v3', $enterprise['api_base']);

    $gitlab = poznoteGitFileParseUrl('https://gitlab.example.com:8443/group/sub/project/-/blob/main/k8s/app.yaml#L3-9');
    assertSame('gitlab', $gitlab['provider']);
    assertSame('https://gitlab.example.com:8443/api/v4', $gitlab['api_base']);
    assertSame('gitlab.example.com:8443', $gitlab['host']);
    assertSame('group/sub/project', $gitlab['repo']);
    assertSame([3, 9], $gitlab['lines']);

    $forgejo = poznoteGitFileParseUrl('http://git.lan:3000/me/homelab/src/branch/feature/x/compose.yml#L5');
    assertSame('forgejo', $forgejo['provider']);
    assertSame('http://git.lan:3000/api/v1', $forgejo['api_base']);
    assertSame(['feature', 'x', 'compose.yml'], $forgejo['rest']);
    assertSame([5, 5], $forgejo['lines']);
});

test('git file: anything else is refused before any request', function () {
    foreach ([
        '', 'not a url', 'ftp://github.com/o/r/blob/main/a', 'https://github.com/owner/repo',
        'https://github.com/owner/repo/blob/main', 'https://example.com/a/b/c/d/e',
        'https://user:pass@github.com/o/r/blob/main/a', 'https://github.com/o/r/blob/main/../secret',
        'javascript:alert(1)',
    ] as $url) {
        assertSame(null, poznoteGitFileParseUrl($url), $url);
    }
    // The columns GitHub may add are dropped
    assertSame([10, 12], poznoteGitFileLineRange('L10C5-L12C8'));
    assertSame([7, 7], poznoteGitFileLineRange('L7C3'));
    // A backwards range is no range
    assertSame(null, poznoteGitFileLineRange('L40-L10'));
    assertSame(null, poznoteGitFileLineRange('readme'));
});

test('git file: a line range keeps those lines, stops at the end, refuses past it', function () {
    $text = "one\ntwo\nthree\nfour\n";
    assertSame("two\nthree", poznoteGitFileSliceLines($text, [2, 3])['text']);
    assertSame([3, 4], poznoteGitFileSliceLines($text, [3, 99])['lines']);
    assertSame(null, poznoteGitFileSliceLines($text, [5, 6]));
    assertSame("one\ntwo\nthree\nfour", poznoteGitFileSliceLines("one\r\ntwo\r\nthree\r\nfour\r\n", null)['text']);
});

test('git file: the fence language is one the note highlights, else text', function () {
    assertSame('yaml', poznoteGitFileLanguageFor('docker-compose.yml'));
    assertSame('terraform', poznoteGitFileLanguageFor('infra/main.tf'));
    assertSame('makefile', poznoteGitFileLanguageFor('Makefile'));
    assertSame('bash', poznoteGitFileLanguageFor('scripts/backup.sh'));
    // nginx.conf, sshd_config: no highlighter, and no Markdown emphasis either
    assertSame('text', poznoteGitFileLanguageFor('nginx/site.conf'));
    assertSame('text', poznoteGitFileLanguageFor('sshd_config'));
});

test('git file: a branch with slashes is found, the token goes with every call', function () {
    $file = poznoteGitFileParseUrl('https://github.com/o/r/blob/feature/login/src/app.js#L2-L3');
    $calls = [];
    $get = function (string $url, array $headers) use (&$calls) {
        $calls[] = [$url, $headers];
        if (strpos($url, '/commits/feature%2Flogin') !== false) {
            return ['status' => 200, 'body' => str_repeat('a', 40), 'error' => ''];
        }
        if (strpos($url, '/commits/') !== false) {
            return ['status' => 404, 'body' => '{}', 'error' => ''];
        }
        return ['status' => 200, 'body' => "l1\nl2\nl3\nl4\n", 'error' => ''];
    };
    $result = poznoteGitFileFetch($file, ['api_base' => 'https://api.github.com', 'token' => 'secret'], true, $get);
    assertTrue($result['success']);
    assertSame('feature/login', $result['ref']);
    assertSame('src/app.js', $result['path']);
    assertSame("l2\nl3", $result['content']);
    assertSame('javascript', $result['language']);
    assertSame(str_repeat('a', 40), $result['commit']);
    assertContains('?ref=' . str_repeat('a', 40), $calls[count($calls) - 1][0]);
    foreach ($calls as $call) {
        assertTrue(in_array('Authorization: Bearer secret', $call[1], true));
    }
});

test('git file: no token without credentials, binary and missing files are refused', function () {
    $file = poznoteGitFileParseUrl('https://gitlab.com/g/p/-/blob/main/logo.png');
    $sawToken = false;
    $binary = function (string $url, array $headers) use (&$sawToken) {
        foreach ($headers as $header) {
            if (stripos($header, 'PRIVATE-TOKEN') === 0) $sawToken = true;
        }
        if (strpos($url, '/repository/commits/') !== false) {
            return ['status' => 200, 'body' => '{"id":"' . str_repeat('b', 40) . '"}', 'error' => ''];
        }
        return ['status' => 200, 'body' => "\x89PNG\0\0", 'error' => ''];
    };
    assertSame('not_text', poznoteGitFileFetch($file, null, true, $binary)['error']);
    assertFalse($sawToken);

    $missing = function () {
        return ['status' => 404, 'body' => '{"message":"404 Not Found"}', 'error' => ''];
    };
    assertSame('not_found', poznoteGitFileFetch($file, null, true, $missing)['error']);

    $denied = function () {
        return ['status' => 401, 'body' => '', 'error' => ''];
    };
    assertSame('no_access', poznoteGitFileFetch($file, null, true, $denied)['error']);
});
