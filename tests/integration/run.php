<?php
/**
 * Entry point for the integration suite. See bootstrap.php for what it needs.
 *
 *   php tests/integration/run.php            every group, side by side
 *   php tests/integration/run.php replay     one group
 *
 * Each group works on accounts of its own, so they can run at the same time.
 * That matters: the API checks an account password with a deliberately slow
 * hash on every request, and one after the other the groups take minutes.
 */

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/fixtures.php';

$baseUrl = rtrim(env('POZNOTE_TEST_URL', 'http://127.0.0.1:8042'), '/');
$adminUser = env('POZNOTE_TEST_USER', 'admin');
$adminPassword = env('POZNOTE_TEST_PASSWORD');

$admin = new ApiClient($baseUrl, $adminUser, $adminPassword);

// Fail on the setup rather than in the middle of the matrix, where a
// connection refused would read like a hundred isolation failures.
$reachable = @file_get_contents($baseUrl . '/api/health');
if ($reachable === false) {
    fwrite(STDERR, "Cannot reach $baseUrl. Start the dev instance, or set POZNOTE_TEST_URL.\n");
    exit(2);
}

$whoami = $admin->get('/admin/users', ['query' => ['limit' => 1]]);
if ($whoami->status !== 200) {
    fwrite(STDERR, "$adminUser cannot use the admin API at $baseUrl: " . $whoami->summary() . "\n"
        . "The suite creates and deletes accounts, so it needs administrator credentials.\n");
    exit(2);
}

/** Group => what it does. The order is the one the reports come out in. */
const GROUPS = [
    'replay' => 'every route, with another account\'s identifiers',
    'accounts' => 'every route, as oneself and posing as the owner',
    'guards' => 'share tokens, file names, app passwords, odd paths',
    'shares' => 'what the visitor of a public link can reach with it',
    'member' => 'every route, from a workspace shared by the owner',
    'member-pages' => 'every page, from a workspace shared by the owner',
    'read-only' => 'every write, from a workspace shared for reading',
];

$group = $argv[1] ?? null;
if ($group !== null && !isset(GROUPS[$group])) {
    fwrite(STDERR, "Unknown group $group. Groups: " . implode(', ', array_keys(GROUPS)) . "\n");
    exit(2);
}

if ($group === null) {
    printf("Poznote isolation suite against %s as %s\n\n", $baseUrl, $adminUser);
    exit(runEveryGroup());
}

/** Runs each group in a process of its own and reports them in order. */
function runEveryGroup(): int
{
    $running = [];
    foreach (array_keys(GROUPS) as $name) {
        $output = tmpfile();
        $process = proc_open([PHP_BINARY, __FILE__, $name], [1 => $output, 2 => $output], $pipes);
        if (!is_resource($process)) {
            fwrite(STDERR, "Could not start the $name group\n");
            return 2;
        }
        $running[$name] = [$process, $output];
    }

    $failed = [];
    foreach ($running as $name => [$process, $output]) {
        if (proc_close($process) !== 0) {
            $failed[] = $name;
        }
        rewind($output);
        echo stream_get_contents($output), "\n";
    }

    if ($failed !== []) {
        echo '❌ failed: ', implode(', ', $failed), "\n";
        return 1;
    }
    echo "✅ every group passed\n";
    return 0;
}

$factory = new Fixtures($baseUrl, $admin);

// Registered before the accounts exist so an exception, a fatal or a Ctrl-C
// still takes the throwaway profiles with it.
register_shutdown_function(function () use ($factory) {
    $factory->cleanup();
});

require_once __DIR__ . '/isolation.test.php';
require_once __DIR__ . '/shared-workspace.test.php';
require_once __DIR__ . '/public-shares.test.php';

$started = microtime(true);

if (in_array($group, ['replay', 'accounts', 'guards'], true)) {
    $owner = $factory->createAccount('iso-owner');
    $stranger = $factory->createAccount('iso-stranger');
    $context = new IsolationContext($baseUrl, $factory, $owner, $stranger, $admin);
    match ($group) {
        'replay' => runReplayTests($context),
        'accounts' => runAccountTests($context),
        'guards' => runGuardTests($context),
    };
} elseif ($group === 'shares') {
    runPublicShareTests(new PublicShareContext($baseUrl, $admin, $factory->createAccount('iso-sharer')));
} elseif ($group === 'read-only') {
    runReadOnlyMemberTests($baseUrl, $factory);
} else {
    runMemberTests($baseUrl, $factory, $group === 'member-pages');
}

$factory->cleanup();

$label = sprintf('%s (%s), %d s', $group, GROUPS[$group], round(microtime(true) - $started));
if (TestRunner::$failures === []) {
    printf("✅ %s: %d assertions passed\n", $label, TestRunner::$passed);
    exit(0);
}

printf("❌ %s: %d failed, %d passed\n\n", $label, count(TestRunner::$failures), TestRunner::$passed);
foreach (TestRunner::$failures as [$name, $message]) {
    printf("  %s\n      %s\n", $name, $message);
}
exit(1);
