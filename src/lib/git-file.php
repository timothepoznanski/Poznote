<?php
/**
 * Read one file of a Git repository, for "File from a Git repository" in the
 * slash menu (discussion #1852).
 *
 * The person pastes the address of the file as their browser shows it
 * (GitHub, GitLab, Forgejo / Gitea, self-hosted or not), with an optional line
 * range in the anchor (#L10-L40, the one these sites write when lines are
 * selected). The server asks the provider's API for the commit behind the
 * branch, tag or commit of the address, then for the file at that commit, and
 * returns its text. The note keeps a copy of the text: nothing is fetched when
 * the note is displayed, and the "Refresh" button of the block fetches again.
 *
 * Credentials: the Git Sync token of the account, sent only to the host of
 * the Git Sync API base, and only when the request comes from the account's
 * owner. Any other address is read without a token, which is enough for a
 * public repository.
 *
 * The parsing, the line range and the language are pure functions
 * (tests/git-file.test.php); the network goes through one function that a
 * test can replace.
 */

require_once __DIR__ . '/outbound-url.php';

/** Largest file the server reads, in bytes. A copy lives in the note. */
const POZNOTE_GIT_FILE_MAX_BYTES = 1048576;

/** A branch name with slashes: how many segments a ref is tried with. */
const POZNOTE_GIT_FILE_MAX_REF_SEGMENTS = 6;

/**
 * The line range of an anchor: #L10, #L10-L40 (GitHub, Forgejo), #L10-40
 * (GitLab). Null when the anchor names none, or a backwards one.
 *
 * @return array{0:int,1:int}|null
 */
function poznoteGitFileLineRange(string $fragment): ?array
{
    // GitHub may add the columns of a selection (#L10C5-L12C8): the lines
    // are what is kept
    if (!preg_match('/^L(\d{1,7})(?:C\d{1,7})?(?:-L?(\d{1,7})(?:C\d{1,7})?)?$/i', trim($fragment), $m)) {
        return null;
    }
    $from = (int)$m[1];
    $to = isset($m[2]) && $m[2] !== '' ? (int)$m[2] : $from;
    if ($from < 1 || $to < $from) {
        return null;
    }
    return [$from, $to];
}

/**
 * What an address points at, before any network call.
 *
 * Returns null for an address that is not the page of a file on a provider
 * this knows. 'rest' holds the ref and the path together: a branch may have
 * slashes in its name ("feature/login"), so where the ref stops is only known
 * once the provider has been asked (poznoteGitFileFetch()).
 *
 * @return array{provider:string,host:string,api_base:string,repo:string,rest:string[],lines:?array,url:string}|null
 */
function poznoteGitFileParseUrl(string $url): ?array
{
    $url = trim($url);
    if ($url === '' || strlen($url) > 2048 || preg_match('/\s/', $url)) {
        return null;
    }
    $parts = parse_url($url);
    if (!is_array($parts) || empty($parts['host']) || !in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)) {
        return null;
    }
    if (isset($parts['user']) || isset($parts['pass'])) {
        return null;
    }

    $scheme = strtolower($parts['scheme']);
    $host = strtolower($parts['host']);
    $origin = $scheme . '://' . $host . (isset($parts['port']) ? ':' . (int)$parts['port'] : '');
    $lines = isset($parts['fragment']) ? poznoteGitFileLineRange($parts['fragment']) : null;

    $segments = array_values(array_filter(explode('/', $parts['path'] ?? ''), function ($s) {
        return $s !== '';
    }));
    $segments = array_map('rawurldecode', $segments);
    foreach ($segments as $segment) {
        if ($segment === '.' || $segment === '..') {
            return null;
        }
    }

    $result = function (string $provider, string $apiBase, string $repo, array $rest) use ($lines, $url): ?array {
        // A ref and a path, at least one segment each
        if ($repo === '' || count($rest) < 2) {
            return null;
        }
        return [
            'provider' => $provider,
            'host' => strtolower((string)parse_url($apiBase, PHP_URL_HOST)) . (parse_url($apiBase, PHP_URL_PORT) ? ':' . (int)parse_url($apiBase, PHP_URL_PORT) : ''),
            'api_base' => $apiBase,
            'repo' => $repo,
            'rest' => array_values($rest),
            'lines' => $lines,
            'url' => $url,
        ];
    };

    // raw.githubusercontent.com/owner/repo/<ref>/<path>, the address of the
    // "Raw" button (refs/heads/<branch> is its long form)
    if ($host === 'raw.githubusercontent.com') {
        if (count($segments) < 4) {
            return null;
        }
        $rest = array_slice($segments, 2);
        if (count($rest) > 3 && $rest[0] === 'refs' && in_array($rest[1], ['heads', 'tags'], true)) {
            $rest = array_slice($rest, 2);
        }
        return $result('github', 'https://api.github.com', $segments[0] . '/' . $segments[1], $rest);
    }

    // GitLab: group/subgroup/project/-/blob/<ref>/<path> (or /-/raw/)
    $dash = array_search('-', $segments, true);
    if ($dash !== false && $dash >= 2 && isset($segments[$dash + 1]) && in_array($segments[$dash + 1], ['blob', 'raw'], true)) {
        return $result('gitlab', $origin . '/api/v4', implode('/', array_slice($segments, 0, $dash)), array_slice($segments, $dash + 2));
    }

    if (count($segments) < 5) {
        return null;
    }

    // Forgejo, Gitea: owner/repo/src/branch|tag|commit/<ref>/<path> (or /raw/)
    if (in_array($segments[2], ['src', 'raw'], true) && in_array($segments[3], ['branch', 'tag', 'commit'], true)) {
        return $result('forgejo', $origin . '/api/v1', $segments[0] . '/' . $segments[1], array_slice($segments, 4));
    }

    // GitHub and GitHub Enterprise: owner/repo/blob/<ref>/<path> (or /raw/)
    if (in_array($segments[2], ['blob', 'raw'], true)) {
        $apiBase = ($host === 'github.com' || $host === 'www.github.com') ? 'https://api.github.com' : $origin . '/api/v3';
        return $result('github', $apiBase, $segments[0] . '/' . $segments[1], array_slice($segments, 3));
    }

    return null;
}

/**
 * The fence language for a file, among those the note highlights. A file of
 * another kind gets "text": a fence with an unknown word is drawn with
 * Markdown emphasis inside it (markdownUsesPlainFormattingCodeBlockLanguage()),
 * and a configuration file is full of asterisks.
 */
function poznoteGitFileLanguageFor(string $path): string
{
    $name = strtolower(basename($path));
    $byName = [
        'makefile' => 'makefile', 'gnumakefile' => 'makefile',
        '.bashrc' => 'bash', '.bash_profile' => 'bash', '.profile' => 'bash', '.zshrc' => 'bash',
        '.env' => 'ini', '.gitconfig' => 'ini', '.editorconfig' => 'ini',
    ];
    if (isset($byName[$name])) {
        return $byName[$name];
    }
    $dot = strrpos($name, '.');
    $ext = $dot === false ? '' : substr($name, $dot + 1);
    $byExtension = [
        'yml' => 'yaml', 'yaml' => 'yaml', 'json' => 'json', 'toml' => 'toml',
        'tf' => 'terraform', 'tfvars' => 'terraform', 'hcl' => 'terraform',
        'sh' => 'bash', 'bash' => 'bash', 'zsh' => 'bash', 'ksh' => 'bash',
        'ps1' => 'powershell', 'psm1' => 'powershell', 'psd1' => 'powershell',
        'py' => 'python', 'js' => 'javascript', 'mjs' => 'javascript', 'cjs' => 'javascript', 'jsx' => 'javascript',
        'ts' => 'typescript', 'tsx' => 'typescript', 'mts' => 'typescript', 'cts' => 'typescript',
        'php' => 'php', 'rb' => 'ruby', 'rs' => 'rust', 'go' => 'go', 'java' => 'java',
        'kt' => 'kotlin', 'kts' => 'kotlin', 'swift' => 'swift', 'lua' => 'lua', 'pl' => 'perl', 'pm' => 'perl',
        'r' => 'r', 'c' => 'c', 'h' => 'c', 'cpp' => 'cpp', 'cc' => 'cpp', 'cxx' => 'cpp', 'hpp' => 'cpp', 'hh' => 'cpp',
        'cs' => 'csharp', 'sql' => 'sql', 'graphql' => 'graphql', 'gql' => 'graphql',
        'css' => 'css', 'scss' => 'scss', 'less' => 'less', 'html' => 'html', 'htm' => 'html',
        'xml' => 'xml', 'svg' => 'xml', 'xsd' => 'xml', 'xsl' => 'xml', 'plist' => 'xml',
        'md' => 'markdown', 'markdown' => 'markdown',
        'ini' => 'ini', 'cfg' => 'ini', 'properties' => 'ini', 'env' => 'ini',
        'diff' => 'diff', 'patch' => 'diff', 'mk' => 'makefile',
    ];
    return $byExtension[$ext] ?? 'text';
}

/**
 * Keep lines $range[0] to $range[1] (1-based, inclusive) of a text. A range
 * running past the end stops at the last line; one that starts past it is
 * refused (null).
 *
 * @param array{0:int,1:int}|null $range
 * @return array{text:string,lines:?array,total:int}|null
 */
function poznoteGitFileSliceLines(string $text, ?array $range): ?array
{
    $text = str_replace(["\r\n", "\r"], "\n", $text);
    // A last line ended by a newline is not followed by an empty line
    $body = substr($text, -1) === "\n" ? substr($text, 0, -1) : $text;
    $lines = explode("\n", $body);
    $total = count($lines);
    if ($range === null) {
        return ['text' => $body, 'lines' => null, 'total' => $total];
    }
    if ($range[0] > $total) {
        return null;
    }
    $to = min($range[1], $total);
    return ['text' => implode("\n", array_slice($lines, $range[0] - 1, $to - $range[0] + 1)), 'lines' => [$range[0], $to], 'total' => $total];
}

/**
 * The headers that carry a token on each provider, as Git Sync sends them.
 *
 * @return string[]
 */
function poznoteGitFileAuthHeaders(string $provider, string $token): array
{
    if ($token === '') {
        return [];
    }
    if ($provider === 'github') {
        return ['Authorization: Bearer ' . $token];
    }
    if ($provider === 'gitlab') {
        return ['PRIVATE-TOKEN: ' . $token];
    }
    return ['Authorization: token ' . $token];
}

/**
 * One GET, read up to $maxBytes. Redirects are followed here, each hop checked
 * by the outbound rules when $restricted, and the token is dropped on a hop to
 * another origin.
 *
 * @param string[] $headers
 * @return array{status:int,body:string,error:string}
 */
function poznoteGitFileHttpGet(string $url, array $headers, bool $restricted, int $maxBytes): array
{
    $headers[] = 'User-Agent: Poznote';
    $origin = strtolower((string)parse_url($url, PHP_URL_SCHEME) . '://' . (string)parse_url($url, PHP_URL_HOST) . ':' . (string)parse_url($url, PHP_URL_PORT));
    for ($hop = 0; $hop <= 5; $hop++) {
        $ch = curl_init();
        $body = '';
        $tooLarge = false;
        curl_setopt_array($ch, [
            CURLOPT_URL => $url,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_WRITEFUNCTION => function ($ch, $chunk) use (&$body, &$tooLarge, $maxBytes) {
                if (strlen($body) + strlen($chunk) > $maxBytes) {
                    $tooLarge = true;
                    return 0;
                }
                $body .= $chunk;
                return strlen($chunk);
            },
        ]);
        $blocked = poznoteOutboundPrepareCurl($ch, $url, $restricted);
        if ($blocked !== '') {
            return ['status' => 0, 'body' => '', 'error' => 'blocked'];
        }
        // poznoteOutboundPrepareCurl() lets an unrestricted request follow
        // redirects itself: the token would then follow them to any host
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false);
        curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $redirect = (string)curl_getinfo($ch, CURLINFO_REDIRECT_URL);
        $error = curl_error($ch);
        if ($tooLarge) {
            return ['status' => $status, 'body' => '', 'error' => 'too_large'];
        }
        if ($error !== '' && $status === 0) {
            return ['status' => 0, 'body' => '', 'error' => 'unreachable'];
        }
        if ($redirect === '' || !in_array($status, [301, 302, 303, 307, 308], true)) {
            return ['status' => $status, 'body' => $body, 'error' => ''];
        }
        $url = $redirect;
        $hopOrigin = strtolower((string)parse_url($url, PHP_URL_SCHEME) . '://' . (string)parse_url($url, PHP_URL_HOST) . ':' . (string)parse_url($url, PHP_URL_PORT));
        if ($hopOrigin !== $origin) {
            $headers = array_values(array_filter($headers, function ($header) {
                return preg_match('/^(Authorization|PRIVATE-TOKEN|Token):/i', $header) !== 1;
            }));
        }
    }
    return ['status' => 0, 'body' => '', 'error' => 'unreachable'];
}

/**
 * The commit a ref points at, or why there is none: 'not_found' (no such ref,
 * or a repository this token cannot see, which providers answer alike) or the
 * error of the request.
 *
 * @return array{sha:?string,error:string}
 */
function poznoteGitFileResolveCommit(array $file, string $ref, array $headers, callable $get): array
{
    $api = rtrim($file['api_base'], '/');
    $repo = $file['repo'];
    if ($file['provider'] === 'gitlab') {
        $response = $get($api . '/projects/' . rawurlencode($repo) . '/repository/commits/' . rawurlencode($ref), array_merge($headers, ['Accept: application/json']));
        $data = $response['status'] === 200 ? json_decode($response['body'], true) : null;
        $sha = is_array($data) ? ($data['id'] ?? null) : null;
    } elseif ($file['provider'] === 'forgejo') {
        $response = $get($api . '/repos/' . $repo . '/commits?sha=' . rawurlencode($ref) . '&limit=1&stat=false&verification=false&files=false', array_merge($headers, ['Accept: application/json']));
        $data = $response['status'] === 200 ? json_decode($response['body'], true) : null;
        $sha = is_array($data) && isset($data[0]['sha']) ? $data[0]['sha'] : null;
    } else {
        $response = $get($api . '/repos/' . $repo . '/commits/' . rawurlencode($ref), array_merge($headers, ['Accept: application/vnd.github.sha', 'X-GitHub-Api-Version: 2022-11-28']));
        $sha = $response['status'] === 200 ? trim($response['body']) : null;
    }
    if (is_string($sha) && preg_match('/^[0-9a-f]{7,64}$/i', $sha)) {
        return ['sha' => strtolower($sha), 'error' => ''];
    }
    if ($response['error'] !== '') {
        return ['sha' => null, 'error' => $response['error']];
    }
    if (in_array($response['status'], [200, 400, 404, 409, 422], true)) {
        return ['sha' => null, 'error' => 'not_found'];
    }
    if (in_array($response['status'], [401, 403], true)) {
        return ['sha' => null, 'error' => 'no_access'];
    }
    return ['sha' => null, 'error' => 'upstream'];
}

/**
 * Fetch the file an address points at.
 *
 * $credentials: ['api_base' => ..., 'token' => ...] when the address is on
 * the account's Git Sync host (its API base then replaces the guessed one,
 * which covers an instance served under a sub-path), null otherwise.
 * $get(url, headers) replaces the network in tests.
 *
 * @return array{success:bool,error?:string,content?:string,language?:string,repo?:string,path?:string,ref?:string,commit?:string,lines?:?array,provider?:string,url?:string}
 */
function poznoteGitFileFetch(array $file, ?array $credentials, bool $restricted, ?callable $get = null): array
{
    if ($get === null) {
        $get = function (string $url, array $headers) use ($restricted) {
            return poznoteGitFileHttpGet($url, $headers, $restricted, POZNOTE_GIT_FILE_MAX_BYTES);
        };
    }
    $headers = [];
    if ($credentials !== null) {
        $file['api_base'] = $credentials['api_base'];
        $headers = poznoteGitFileAuthHeaders($file['provider'], (string)($credentials['token'] ?? ''));
    }

    // The ref is the shortest run of segments the provider knows
    $rest = $file['rest'];
    $commit = null;
    $ref = '';
    $path = '';
    $max = min(POZNOTE_GIT_FILE_MAX_REF_SEGMENTS, count($rest) - 1);
    for ($i = 1; $i <= $max; $i++) {
        $ref = implode('/', array_slice($rest, 0, $i));
        $resolved = poznoteGitFileResolveCommit($file, $ref, $headers, $get);
        if ($resolved['sha'] !== null) {
            $commit = $resolved['sha'];
            $path = implode('/', array_slice($rest, $i));
            break;
        }
        if ($resolved['error'] !== 'not_found') {
            return ['success' => false, 'error' => $resolved['error']];
        }
    }
    if ($commit === null) {
        return ['success' => false, 'error' => 'not_found'];
    }

    $api = rtrim($file['api_base'], '/');
    $repo = $file['repo'];
    if ($file['provider'] === 'gitlab') {
        $url = $api . '/projects/' . rawurlencode($repo) . '/repository/files/' . rawurlencode($path) . '/raw?ref=' . rawurlencode($commit);
        $accept = [];
    } elseif ($file['provider'] === 'forgejo') {
        $url = $api . '/repos/' . $repo . '/raw/' . implode('/', array_map('rawurlencode', explode('/', $path))) . '?ref=' . rawurlencode($commit);
        $accept = [];
    } else {
        $url = $api . '/repos/' . $repo . '/contents/' . implode('/', array_map('rawurlencode', explode('/', $path))) . '?ref=' . rawurlencode($commit);
        $accept = ['Accept: application/vnd.github.raw', 'X-GitHub-Api-Version: 2022-11-28'];
    }
    $response = $get($url, array_merge($headers, $accept));
    if ($response['error'] !== '') {
        return ['success' => false, 'error' => $response['error']];
    }
    if ($response['status'] === 404) {
        return ['success' => false, 'error' => 'not_found'];
    }
    if (in_array($response['status'], [401, 403], true)) {
        return ['success' => false, 'error' => 'no_access'];
    }
    if ($response['status'] !== 200) {
        return ['success' => false, 'error' => 'upstream'];
    }

    $body = $response['body'];
    if (strncmp($body, "\xEF\xBB\xBF", 3) === 0) {
        $body = substr($body, 3);
    }
    // A folder answers with a JSON listing on GitHub; binary data is not text
    if (strpos($body, "\0") !== false || !mb_check_encoding($body, 'UTF-8')) {
        return ['success' => false, 'error' => 'not_text'];
    }
    $sliced = poznoteGitFileSliceLines($body, $file['lines']);
    if ($sliced === null) {
        return ['success' => false, 'error' => 'lines_out_of_range'];
    }

    return [
        'success' => true,
        'content' => $sliced['text'],
        'language' => poznoteGitFileLanguageFor($path),
        'provider' => $file['provider'],
        'repo' => $repo,
        'path' => $path,
        'ref' => $ref,
        'commit' => $commit,
        'lines' => $sliced['lines'],
        'url' => $file['url'],
    ];
}
