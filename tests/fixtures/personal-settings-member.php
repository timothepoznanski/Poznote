<?php
/**
 * Run by tests/personal-settings.test.php in a process of its own: the real
 * settings readers, on a data directory made for the occasion.
 *
 * bob (1, an administrator) has his own AI and transcription servers, tools
 * and prompts. alice (2) has some too, carol (3) has none, dave (4) has never
 * opened his account. Each is asked what they would use, with bob's account
 * open. Prints the answers as JSON.
 */

$data = (string)($_SERVER['argv'][1] ?? '');
$_ENV['SQLITE_DATABASE'] = $data . '/database/poznote.db';
$_ENV['POZNOTE_MASTER_DATABASE'] = $data . '/master.db';
putenv('SQLITE_DATABASE=' . $_ENV['SQLITE_DATABASE']);

$src = dirname(__DIR__, 2) . '/src';
require_once $src . '/auth.php';
require_once $src . '/config.php';
require_once $src . '/functions.php';
require_once $src . '/users/db_master.php';
require_once $src . '/users/UserDataManager.php';
require_once $src . '/ai_config.php';
require_once $src . '/stt_config.php';
require_once $src . '/lib/outbound-url.php';

$master = getMasterConnection();
$master->exec('DELETE FROM users');
foreach ([1 => 'bob', 2 => 'alice', 3 => 'carol', 4 => 'dave'] as $id => $name) {
    $master->prepare('INSERT INTO users (id, username, active, is_admin) VALUES (?, ?, 1, ?)')->execute([$id, $name, $id === 1 ? 1 : 0]);
}
foreach (['ai_chat_user_keys_enabled', 'ai_chat_mcp_enabled', 'ai_chat_mcp_user_servers_enabled', 'stt_user_keys_enabled'] as $switch) {
    setGlobalSetting($switch, '1');
}

function personalDatabase(int $id, string $name, bool $filled): PDO
{
    $path = (new UserDataManager($id))->getUserDatabasePath();
    mkdir(dirname($path), 0777, true);
    $pdo = new PDO('sqlite:' . $path);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->exec('CREATE TABLE settings (key TEXT PRIMARY KEY, value TEXT)');
    if ($filled) {
        poznoteSaveAiUserConfig($pdo, ['enabled' => '1', 'provider' => 'custom', 'url' => "https://$name.example", 'model' => 'm', 'api_key' => "key-$name"]);
        poznoteSaveSttUserConfig($pdo, ['enabled' => '1', 'provider' => 'custom', 'url' => "https://$name.example", 'model' => 'm', 'api_key' => "stt-$name"]);
        poznoteSaveAiCustomInstructions($pdo, "instructions-$name");
        poznoteSaveAiSavedPrompts($pdo, [['title' => "prompt-$name", 'prompt' => 'x']]);
        poznoteSaveAiDisabledTools($pdo, ["tool-$name"]);
        poznoteSaveAiMcpUserServers($pdo, [['id' => 'a1b2c3d4e5f6', 'name' => "server-$name", 'url' => "https://$name.example/mcp", 'api_key' => "mcp-$name",
            'headers' => [], 'enabled' => true, 'tools' => [['name' => 'search', 'description' => '', 'schema' => [], 'enabled' => true]]]]);
    }
    return $pdo;
}

$con = personalDatabase(1, 'bob', true);
personalDatabase(2, 'alice', true);
personalDatabase(3, 'carol', false);

$answers = [];
foreach ([1, 2, 3, 4] as $signedIn) {
    $_SESSION = ['authenticated' => true, 'login_user_id' => $signedIn, 'user_id' => 1];
    $servers = poznoteAiMcpServersForChat($signedIn);
    $answers[$signedIn] = [
        'ai' => poznoteResolveAiChatConfig($signedIn)['api_key'],
        'stt' => poznoteResolveSttConfig($signedIn)['api_key'],
        'mcp' => array_column($servers, 'api_key'),
        'restricted' => array_column($servers, 'restricted'),
        'instructions' => poznoteAiCustomInstructions(),
        'prompts' => array_column(poznoteAiSavedPrompts(), 'title'),
        'disabled' => poznoteAiDisabledTools(),
    ];
}
echo "\nANSWERS:", json_encode($answers);
