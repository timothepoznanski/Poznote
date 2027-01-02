<?php
require_once __DIR__ . '/../auth.php';
requireAuth();
requireActiveAccountOwner();

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../functions.php';

require_once __DIR__ . '/../db_connect.php';

// Include page initialization
require_once __DIR__ . '/../page_init.php';
require_once __DIR__ . '/../version_helper.php';
require_once __DIR__ . '/../settings_shell.php';

// Initialize search parameters (needed for workspace filter)
$search_params = initializeSearchParams();

// Preserve note parameter if provided (now using ID)
$note_id = isset($_GET['note']) ? intval($_GET['note']) : null;

// Get current user and language settings
$currentLang = getUserLanguage();
$currentUser = getCurrentUser();
$pageWorkspace = trim(getWorkspaceFilter());

// Check if current user is admin (used multiple times in template)
$isAdmin = function_exists('isCurrentUserAdmin') && isCurrentUserAdmin();

// The font families an admin uploaded, offered in both font lists
$customFonts = function_exists('poznoteCustomFonts') ? poznoteCustomFonts() : [];

// ============================================================
// SETTINGS PASSWORD PROTECTION
// ============================================================
if (defined('SETTINGS_PASSWORD') && SETTINGS_PASSWORD !== '') {
    require_once __DIR__ . '/../lib/settings-password.php';
    $settingsPasswordResult = null;

    if (isset($_POST['settings_password'])) {
        $settingsPasswordResult = poznoteTrySettingsPassword($_POST['settings_password'], (int)(getAuthenticatedUserId() ?? 0));
    }

    if (poznoteSettingsPasswordMissing()) {
        if ($settingsPasswordResult === POZNOTE_SETTINGS_PASSWORD_BLOCKED) {
            http_response_code(429);
            header('Retry-After: ' . LOGIN_ATTEMPT_WINDOW_SECONDS);
        }
        $spCacheV = urlencode(poznoteBuildAssetCacheVersion(getAppVersion()));
        $spBackHref = $note_id
            ? 'index.php?note=' . intval($note_id)
            : 'index.php?workspace=' . urlencode($pageWorkspace);
        ?>
        <!doctype html>
        <html lang="<?php echo htmlspecialchars($currentLang, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>">
        <head>
            <meta charset="utf-8">
            <meta name="viewport" content="width=device-width, initial-scale=1">
            <title><?php echo t_h('settings_password.title', [], 'Settings Protected', $currentLang); ?></title>
            <meta name="color-scheme" content="dark light">
            <script src="js/theme-init.js?v=<?php echo $spCacheV; ?>"></script>
            <link rel="stylesheet" href="css/tokens.css?v=<?php echo $spCacheV; ?>">
            <link rel="stylesheet" href="css/public_folder.css?v=<?php echo $spCacheV; ?>">
        </head>
        <body class="password-page-body">
            <div class="password-container">
                <h2><?php echo t_h('settings_password.heading', [], 'Settings Access', $currentLang); ?></h2>
                <p><?php echo t_h('settings_password.description', [], 'A password is required to access the settings page.', $currentLang); ?></p>
                <?php if ($settingsPasswordResult === POZNOTE_SETTINGS_PASSWORD_BLOCKED): ?>
                    <div class="error"><?php echo t_h('settings_password.error_too_many', [], 'Too many wrong passwords were entered. Wait 15 minutes, then try again.', $currentLang); ?></div>
                <?php elseif ($settingsPasswordResult === POZNOTE_SETTINGS_PASSWORD_WRONG): ?>
                    <div class="error"><?php echo t_h('settings_password.error_incorrect', [], 'Incorrect password. Please try again.', $currentLang); ?></div>
                <?php endif; ?>
                <form method="POST" class="password-form">
                    <input type="password" name="settings_password" placeholder="<?php echo t_h('settings_password.placeholder', [], 'Enter settings password', $currentLang); ?>" required autofocus autocomplete="current-password">
                    <button type="submit"><?php echo t_h('settings_password.unlock', [], 'Unlock', $currentLang); ?></button>
                </form>
                <a class="password-back-link" href="<?php echo htmlspecialchars($spBackHref, ENT_QUOTES, 'UTF-8'); ?>">&larr; <?php echo t_h('common.back', [], 'Back', $currentLang); ?></a>
            </div>
        </body>
        </html>
        <?php
        exit;
    }
}

// Get cache version for assets
// Absolute path via getAppVersion(): version.txt lives one level above the
// docroot, so reading it relatively fell back to time() and changed the asset
// URL on every page load.
$cache_v = urlencode(poznoteBuildAssetCacheVersion(getAppVersion()));

$app_version_display = getAppVersion();
$app_version_display = htmlspecialchars($app_version_display, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

$settingsPageConfig = [
    'canUseSettingsApi' => !function_exists('isActiveAccountOwnedByAuthenticatedUser') || isActiveAccountOwnedByAuthenticatedUser(),
    'settings' => [],
    'passwordStatus' => null,
    'profile' => [
        'id' => (int)($currentUser['id'] ?? 0),
        'username' => (string)($currentUser['username'] ?? ''),
        'first_name' => (string)($currentUser['first_name'] ?? ''),
        'last_name' => (string)($currentUser['last_name'] ?? ''),
        'email' => (string)($currentUser['email'] ?? ''),
        'is_admin' => (bool)($currentUser['is_admin'] ?? false),
    ],
    'isOidcSession' => (($_SESSION['auth_method'] ?? '') === 'oidc'),
];

$settingsPageUserKeys = [
    'emoji_icons_enabled',
    'language',
    'tab_follows_note',
    'workspace_color_accent',
    'show_note_created',
    'show_note_icons',
    'note_color_palette',
    'hide_folder_actions',
    'highlight_current_folder_tree',
    'folder_tree_dim_level',
    'notes_without_folders_after_folders',
    'folder_icon_opens_kanban',
    'folder_count_parentheses',
    'sidebar_offline_marks',
    'whats_new_popup',
    'markdown_split_card_view',
    'markdown_split_preview_left',
    'markdown_heading_underline',
    'markdown_editor_word_wrap',
    'markdown_default_view_mode',
    'markdown_new_note_view_mode',
    'markdown_view_cycle',
    // What the two view mode lists show while nothing is chosen
    // (loadMarkdownViewModeValue() in js/settings-page.js)
    'markdown_live_editing',
    'markdown_live_show_syntax',
    'markdown_colored',
    'markdown_colored_custom',
    'code_block_word_wrap',
    'code_block_line_numbers',
    'code_block_collapsed_lines',
    'attachment_previews_in_note',
    'attachments_show_inserted_images',
    'attachments_at_bottom',
    'attachments_single_line',
    'attachment_links_as_cards',
    'backlinks_at_bottom',
    'note_link_preview',
    'note_virtual_space',
    'default_image_border_no_padding',
    'center_note_content',
    'note_age_filter_days',
    'snapshots_keep_count',
    'snapshots_safety_keep_count',
    'tasklist_insert_order',
    'diary_date_format',
    'timezone',
    'workspace_activity_emails',
    'default_workspace',
    'date_time_format',
    'hidden_ui_elements',
    'icon_sidebar_order',
    'settings_pinned_cards',
    'spellcheck_html_notes',
    'note_autocapitalize',
    'slash_menu_trigger',
    'slash_menu_trigger_mobile',
    'format_toolbar_mode',
];

foreach ($settingsPageUserKeys as $settingsPageKey) {
    $settingsPageConfig['settings'][$settingsPageKey] = getSetting($settingsPageKey, '');
}

// When the notes tree follows the open note, resolved as index.php reads it
// (the old on/off sidebar_follow_note counts while no case was ever saved)
$settingsPageConfig['treeFollowCases'] = poznoteTreeFollowCases(getSetting('sidebar_follow_note_cases', ''), getSetting('sidebar_follow_note', ''));

try {
    require_once __DIR__ . '/../users/db_master.php';
    $settingsPageUserId = getCurrentUserId();
    if ($settingsPageUserId && function_exists('hasCustomPassword')) {
        $settingsPageUserProfile = function_exists('getUserProfileById') ? getUserProfileById((int)$settingsPageUserId) : null;
        $settingsPagePasswordChangedAt = is_array($settingsPageUserProfile) ? ($settingsPageUserProfile['password_changed_at'] ?? null) : null;
        if (!empty($settingsPagePasswordChangedAt)) {
            // Stored by SQLite CURRENT_TIMESTAMP (UTC); show it in the user's timezone.
            $settingsPagePasswordChangedAt = convertUtcToUserTimezone($settingsPagePasswordChangedAt, getUserDateTimeFormatPattern() ?: 'Y-m-d H:i');
        }
        $settingsPageConfig['passwordStatus'] = [
            'has_custom_password' => hasCustomPassword((int)$settingsPageUserId),
            // Must mirror the API's password-status payload: this seed is what
            // the badge renders on page load, so omitting it would show
            // "Default" for a profile that has no password at all.
            'password_login_available' => hasCustomPassword((int)$settingsPageUserId)
                || !(is_array($settingsPageUserProfile) && isPasswordLoginDisabled($settingsPageUserProfile)),
            'password_changed_at' => $settingsPagePasswordChangedAt,
        ];
    }
} catch (Exception $e) {
    $settingsPageConfig['passwordStatus'] = null;
}

// App passwords card: seed the badge so the page does not fetch the list
// just to say how many there are.
try {
    require_once __DIR__ . '/../users/app_passwords.php';
    $settingsPageAppPasswordsUserId = (int)(getCurrentUserId() ?? 0);
    $settingsPageConfig['appPasswords'] = [
        'active_count' => $settingsPageAppPasswordsUserId > 0 ? countActiveUserAppPasswords($settingsPageAppPasswordsUserId) : 0,
    ];
} catch (Exception $e) {
    $settingsPageConfig['appPasswords'] = ['active_count' => 0];
}
$settingsAppPasswordsActive = (int)($settingsPageConfig['appPasswords']['active_count'] ?? 0);

// Automatic sign-out card: the list of delays (lib/idle-signout.php)
require_once __DIR__ . '/../lib/idle-signout.php';
require_once __DIR__ . '/../lib/whats-new.php';

// Connected devices card: same idea, the badge says how many sessions are
// open without the page having to fetch the list.
try {
    require_once __DIR__ . '/../lib/session-store.php';
    $settingsPageSessionsUserId = (int)(getCurrentUserId() ?? 0);
    $settingsPageConfig['sessions'] = [
        'count' => $settingsPageSessionsUserId > 0 ? count(poznoteListUserSessions($settingsPageSessionsUserId)) : 0,
        'lifetime_days' => poznoteSessionLifetimeDays(),
    ];
} catch (Throwable $e) {
    $settingsPageConfig['sessions'] = ['count' => 0, 'lifetime_days' => 7];
}
$settingsSessionsCount = (int)($settingsPageConfig['sessions']['count'] ?? 0);
$settingsSessionLifetimeDays = (int)($settingsPageConfig['sessions']['lifetime_days'] ?? 7);

// MCP server card of Admin Tools (GHSA-558f-96pv-cm68): how the
// MCP server last said its endpoint is protected, see lib/mcp-server-status.php.
$mcpServerView = 'never';
$mcpServerStale = false;
$mcpServerReportedAt = null;
if ($isAdmin) {
    require_once __DIR__ . '/../lib/mcp-server-status.php';
    $mcpServerStatus = poznoteReadMcpServerStatus();
    if ($mcpServerStatus !== null) {
        $mcpServerView = $mcpServerStatus['mode'];
        $mcpServerReportedAt = $mcpServerStatus['at'];
        $mcpServerStale = !poznoteMcpServerStatusIsFresh($mcpServerStatus, time());
    }
}
$mcpServerBadges = [
    'never' => ['neutral', t('mcp_server.badge.never', [], 'Not detected')],
    'none' => ['disabled', t('mcp_server.badge.none', [], 'No authentication')],
    'none-loopback' => ['neutral', t('mcp_server.badge.loopback', [], 'This machine only')],
    'token' => ['enabled', t('mcp_server.badge.token', [], 'Token required')],
    'per-caller' => ['enabled', t('mcp_server.badge.per_caller', [], 'Per-account sign-in')],
];
[$mcpServerBadgeClass, $mcpServerBadgeLabel] = $mcpServerBadges[$mcpServerView];
if ($mcpServerStale) {
    // An old report says what was true then, not now: no colour.
    $mcpServerBadgeClass = 'neutral';
}

// Connected apps card: chat apps signed in to the MCP server through the
// OAuth consent page (see src/lib/oauth-server.php). Shown whenever that
// sign-in is configured, so everyone finds the connector address to paste in
// their chat app without asking the administrator, and otherwise only while
// connections exist. The web server reads the MCP settings from the same .env.
try {
    require_once __DIR__ . '/../users/oauth.php';
    $settingsConnectedAppsCount = countOAuthGrantsForUser((int)(getCurrentUserId() ?? 0));
} catch (Exception $e) {
    $settingsConnectedAppsCount = 0;
}
$settingsConnectorUrl = '';
if (strtolower(trim((string)_env('POZNOTE_MCP_AUTH_PROVIDER', ''))) === 'poznote') {
    $settingsMcpPublicUrl = rtrim(trim((string)_env('POZNOTE_MCP_PUBLIC_URL', '')), '/');
    if (preg_match('#^https?://[^\s/]+#i', $settingsMcpPublicUrl)) {
        $settingsConnectorUrl = $settingsMcpPublicUrl . '/mcp';
    }
}
$settingsPageConfig['connectedApps'] = ['connector_url' => $settingsConnectorUrl];
// Administrators also see where the apps are sent to sign in: the instance
// URL, read the way the MCP server reads it (the setting, else the
// environment). An upgraded instance may hold a local address there, and
// the apps then fail with nothing visible but a line in the MCP logs.
if ($settingsConnectorUrl !== '' && function_exists('isCurrentUserAdmin') && isCurrentUserAdmin()) {
    $settingsSignInUrl = rtrim(trim((string)getGlobalSetting('smtp_app_url', '')), '/');
    if ($settingsSignInUrl === '') {
        $settingsSignInUrl = rtrim(trim((string)_env('POZNOTE_APP_URL', _env('APP_URL', ''))), '/');
    }
    $settingsPageConfig['connectedApps']['sign_in_url'] = $settingsSignInUrl;
    $settingsPageConfig['connectedApps']['sign_in_status'] = oauthSignInUrlStatus($settingsSignInUrl);
}

// Two-factor card: seed the badge like the two above.
$settingsTwoFactorEnabled = false;
try {
    require_once __DIR__ . '/../users/totp.php';
    $settingsTwoFactorUserId = (int)(getCurrentUserId() ?? 0);
    $settingsTwoFactorEnabled = $settingsTwoFactorUserId > 0 && isUserTotpEnabled($settingsTwoFactorUserId);
} catch (Throwable $e) {
    $settingsTwoFactorEnabled = false;
}
$settingsPageConfig['twoFactor'] = ['enabled' => $settingsTwoFactorEnabled];

// Whether a local password is of any use to this user. Unusable in two cases:
// the instance is SSO-only, so no password would ever be accepted at login;
// or this profile was provisioned without a credential, so there is no current
// password to authenticate the change with. The card stays visible either way,
// greyed out and explaining itself, so the option does not just vanish.
$settingsChangePasswordDisabledReason = '';
try {
    $oidcPath = __DIR__ . '/oidc.php';
    if (is_file($oidcPath)) {
        require_once $oidcPath;
    }
    $settingsSsoOnly = function_exists('oidc_is_enabled')
        && oidc_is_enabled()
        && defined('OIDC_DISABLE_NORMAL_LOGIN')
        && OIDC_DISABLE_NORMAL_LOGIN;
    $settingsNoLocalCredential = isset($settingsPageConfig['passwordStatus']['password_login_available'])
        && $settingsPageConfig['passwordStatus']['password_login_available'] === false;
    if ($settingsSsoOnly) {
        $settingsChangePasswordDisabledReason = 'sso_only';
    } elseif ($settingsNoLocalCredential) {
        $settingsChangePasswordDisabledReason = 'no_local_password';
    }
} catch (Throwable $e) {
    // Never let this check disable a card that should be usable.
    $settingsChangePasswordDisabledReason = '';
}
$settingsChangePasswordDisabled = $settingsChangePasswordDisabledReason !== '';
// The card shows only the greyed title and its badge; the full explanation
// lives in the help tooltip so the card keeps its compact row layout.
$settingsChangePasswordDisabledHelp = $settingsChangePasswordDisabledReason === 'sso_only'
    ? t_h('settings.card_help.change_password_sso_only', [], 'This instance uses SSO only, so a local password would never be accepted at sign-in. Password changes are disabled.')
    : t_h('settings.card_help.change_password_no_local', [], 'Your account signs in through your identity provider and has no local password, so there is no current password to confirm a change with. An administrator can set one for you from Admin Tools > Users.');

// Shipped defaults still in place on this account. The login page names both
// values, so it stops as soon as either one is changed (it is public and would
// otherwise be handing out live credentials, or lying about them); the reminder
// to finish the job belongs here instead, behind authentication.
require_once __DIR__ . '/../lib/default-credentials.php';
$settingsDefaultCredentials = poznoteDefaultCredentialState((int)(getAuthenticatedUserId() ?? 0));
// poznoteDefaultCredentialState() already drops the password half when no one
// could sign in with it, which is the same ground the greyed-out card covers.
$settingsDefaultPasswordInUse = $settingsDefaultCredentials['password'];
$settingsDefaultUsernameInUse = $settingsDefaultCredentials['username'];
$settingsHasDefaultCredential = $settingsDefaultPasswordInUse || $settingsDefaultUsernameInUse;

if ($isAdmin) {
    try {
        require_once __DIR__ . '/../users/db_master.php';
        $settingsPageGlobalKeys = [
            'hidden_ui_elements_global',
            'login_display_name',
            'custom_css_path',
            'import_max_individual_files',
            'import_max_zip_files',
            'user_max_notes',
            'user_max_storage_mb',
            'user_max_storage_s3_mb',
            'user_max_backups_s3_mb',
            'git_sync_enabled',
            'tenant_isolation',
            'tenant_isolation_features',
            'tenant_isolation_applied_ui_keys',
            'outbound_allowed_hosts',
            'update_badge_level',
            'update_check_interval_days',
            'embed_providers_disabled',
        ];
        foreach ($settingsPageGlobalKeys as $settingsPageKey) {
            $settingsPageConfig['settings'][$settingsPageKey] = getGlobalSetting($settingsPageKey, '');
        }
        // Resolved rather than read raw, so the badge tells the truth on an
        // instance configured through the environment variable.
        $settingsPageConfig['settings']['allow_executable_attachments'] = poznoteExecutableAttachmentsAllowed() ? '1' : '0';
        $settingsPageConfig['settings']['login_disabled'] = getGlobalSetting('login_disabled', '0') === '1' ? '1' : '0';
        // Resolved too: an instance that never saved the list still has the
        // single account of the first version ticked.
        $settingsPageConfig['settings']['login_disabled_user_ids'] = json_encode(getAutoLoginAccountIds());
        $settingsPageConfig['settings']['two_factor_required'] = getGlobalSetting('two_factor_required', '0') === '1' ? '1' : '0';
    } catch (Exception $e) {
        // Keep the page usable if the master database is temporarily unavailable.
        error_log('settings: failed: ' . $e->getMessage());
    }
}

// The Workspaces section: the list and what its scripts read from <body>
require_once __DIR__ . '/../workspaces_section.php';
$workspacesSection = poznoteWorkspacesSectionData($con);

// Count users (for admin)
$users_count = 0;
$smtp_enabled = false;
$smtp_configured = false;
$active_webhooks_count = 0;
if ($isAdmin) {
    try {
        require_once __DIR__ . '/../users/db_master.php';
        $users_count = countUserProfiles() ?? 0;
        $smtp_from_email = trim((string)getGlobalSetting('smtp_from_email', ''));
        $smtp_configured = trim((string)getGlobalSetting('smtp_host', '')) !== ''
            && filter_var($smtp_from_email, FILTER_VALIDATE_EMAIL);
        $smtp_enabled_setting = getGlobalSetting('smtp_enabled', null);
        $smtp_enabled = $smtp_configured
            && ($smtp_enabled_setting === null || $smtp_enabled_setting === '' || filter_var($smtp_enabled_setting, FILTER_VALIDATE_BOOLEAN));
        $active_webhooks_count = count(array_filter(listWebhooks(), static function ($webhook) {
            return !empty($webhook['active']) && isInstanceWebhook($webhook);
        }));
    } catch (Exception $e) {
        $users_count = 0;
        $smtp_enabled = false;
        $smtp_configured = false;
        $active_webhooks_count = 0;
    }
}

// Shared workspace emails (WorkspaceActivityEmailService): offered only when
// the instance sends email at all, and greyed out for an account that has no
// address to send them to.
$workspaceActivityEmailsAvailable = false;
try {
    require_once __DIR__ . '/../ReminderEmailService.php';
    $workspaceActivityEmailsAvailable = !empty((new ReminderEmailService())->getSmtpConfig()['enabled']);
} catch (Throwable $e) {
    error_log('settings: cannot read the SMTP configuration: ' . $e->getMessage());
}
$workspaceActivityEmailsNoAddress = !filter_var(trim((string)($currentUser['email'] ?? '')), FILTER_VALIDATE_EMAIL);

// User webhooks are personal to each account; tenant isolation can block
// them for non-admin users.
$active_user_webhooks_count = 0;
$canUseUserWebhooks = poznoteCanUseUserWebhooks();
if ($canUseUserWebhooks) {
    try {
        require_once __DIR__ . '/../users/db_master.php';
        $active_user_webhooks_count = count(array_filter(listWebhooksForUser((int)(getCurrentUserId() ?? 0)), static function ($webhook) {
            return !empty($webhook['active']);
        }));
    } catch (Exception $e) {
        $active_user_webhooks_count = 0;
    }
}

?>

<!DOCTYPE html>
<html lang="<?php echo htmlspecialchars($currentLang, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>">
<head>
    <meta charset="utf-8"/>
    <meta http-equiv="X-UA-Compatible" content="IE=edge,chrome=1"/>
    <meta name="viewport" content="width=device-width, initial-scale=1, minimum-scale=1, maximum-scale=1"/>
    <title><?php echo getPageTitle(); ?></title>
    <meta name="color-scheme" content="dark light">
    <link rel="manifest" href="<?php echo htmlspecialchars(poznoteManifestHref('pwa/manifest.webmanifest?v=' . $cache_v), ENT_QUOTES); ?>">
    <?php poznoteRenderBrandIcons('', $cache_v); ?>
    <script src="js/theme-init.js?v=<?php echo $cache_v; ?>"></script>
    <script src="js/session-guard.js?v=<?php echo $cache_v; ?>"></script>
    <script<?php echo poznoteScriptNonceAttribute(); ?>>
        // Settings page text size (Font size card): applied before the first
        // paint so the page does not render at the default size and then
        // jump. js/font-size-settings.js re-applies it on load and on save.
        (function () {
            try {
                var store = window.__poznoteUserStorage || window.localStorage;
                var size = parseInt(store.getItem('settings_font_size'), 10);
                if (!(size >= 10 && size <= 32)) {
                    // No stored size: phones start at 13px, desktops at the
                    // 15px reference (same default as font-size-settings.js).
                    var mobile = window.matchMedia
                        ? window.matchMedia('(max-width: 800px)').matches
                        : window.innerWidth <= 800;
                    size = mobile ? 13 : 15;
                }
                if (size !== 15) {
                    document.documentElement.style.setProperty('--settings-font-scale', String(Math.round((size / 15) * 1000) / 1000));
                }
            } catch (_error) {
                // Ignore storage access errors during early paint.
                console.debug('settings: failed:', _error);
            }
        })();
    </script>
    <script src="pwa/pwa.js?v=<?php echo $cache_v; ?>" defer></script>
    <?php poznoteRenderStylesheets('settings'); ?>
    <?php poznoteRenderUiCustomizationBootstrap(); ?>
</head>
<body class="home-page settings-page has-icon-sidebar"
      data-txt-enabled="<?php echo t_h('common.enabled'); ?>"
      data-txt-disabled="<?php echo t_h('common.disabled'); ?>"
      data-txt-not-defined="<?php echo t_h('common.not_defined'); ?>"
      data-txt-saved="<?php echo t_h('common.saved'); ?>"
      data-txt-error="<?php echo t_h('common.error'); ?>"
    data-workspace="<?php echo htmlspecialchars($pageWorkspace, ENT_QUOTES, 'UTF-8'); ?>"<?php echo poznoteWorkspacesSectionBodyAttributes($workspacesSection); ?>>
    <?php $iconSidebarWorkspace = $pageWorkspace; include __DIR__ . '/../icon_sidebar.php'; ?>
    <div class="home-container settings-with-nav settings-shell">

        <?php poznoteRenderSettingsTitle(); ?>

        <!-- Desktop layout (css/settings.css, .settings-shell): the filter and
             the section list on the left (settings_shell.php, shared with the
             pages opened from here), and only the selected section shows, its
             cards as rows (js/settings-page.js). Narrow screens hide the list
             and stack the sections under the filter. -->
        <div class="settings-layout">
        <?php poznoteRenderSettingsSidebar(['page' => true, 'workspace' => $pageWorkspace]); ?>
        <div class="settings-content">

        <?php if ($settingsHasDefaultCredential): ?>
        <!-- DEFAULT CREDENTIALS: sits above the sections, not inside one, so it
             stays visible whichever section the desktop nav has open. Not
             dismissible: it goes away by changing the credential it names. -->
        <div class="alert <?php echo $settingsDefaultPasswordInUse ? 'alert-error' : 'alert-warning'; ?> settings-default-credentials" role="status" id="default-credentials-alert"
             data-password-default="<?php echo $settingsDefaultPasswordInUse ? '1' : '0'; ?>"
             data-username-default="<?php echo $settingsDefaultUsernameInUse ? '1' : '0'; ?>">
            <i class="lucide lucide-shield"></i>
            <div class="settings-default-credentials-body">
                <span class="settings-default-credentials-text"><?php
                    if ($settingsDefaultPasswordInUse && $settingsDefaultUsernameInUse) {
                        echo t_h('settings.default_credentials.both', [], 'This account still uses the username and the password it shipped with. Anyone who can reach this instance can sign in to it.');
                    } elseif ($settingsDefaultPasswordInUse) {
                        echo t_h('settings.default_credentials.password', [], 'This account still uses the password it shipped with. Anyone who can reach this instance can sign in to it.');
                    } else {
                        echo t_h('settings.default_credentials.username', [], 'This account still uses the username it shipped with.');
                    }
                ?></span>
                <span class="settings-default-credentials-actions">
                    <?php if ($settingsDefaultPasswordInUse): ?>
                    <a class="btn btn-primary" id="default-credentials-password-btn" href="settings.php?open=change-password#change-password-card"><?php echo t_h('settings.default_credentials.change_password', [], 'Change password'); ?></a>
                    <?php endif; ?>
                    <?php if ($settingsDefaultUsernameInUse): ?>
                    <button type="button" class="btn btn-secondary" id="default-credentials-username-btn"><?php echo t_h('settings.default_credentials.change_username', [], 'Change username'); ?></button>
                    <?php endif; ?>
                </span>
            </div>
        </div>
        <?php endif; ?>

        <!-- PINNED CARDS (filled by settings-page.js from the per-user pin list) -->
        <h2 class="settings-category-title" id="settings-pinned-section-title" hidden><?php echo t_h('settings.categories.pinned', [], 'Pinned'); ?></h2>
        <div class="home-grid" id="settings-pinned-section-grid" hidden></div>

        <!-- MY ACCOUNT CATEGORY: identity and access for the signed-in
             user (profile, password, API credentials, storage, deletion).
             Kept apart from the sections below, which hold app-wide tools. -->
        <h2 class="settings-category-title" id="settings-account-section-title"><?php echo t_h('settings.categories.account', [], 'My Account'); ?></h2>
        <div class="home-grid settings-grouped" id="settings-account-section-grid">

            <div class="settings-group-title"><?php echo t_h('settings.groups.profile_sign_in', [], 'Profile & sign-in'); ?></div>
            <div class="settings-group">

                <!-- My Profile (username, first/last name) -->
                <div class="home-card" id="my-profile-card">
                    <span class="setting-help" data-tooltip="<?php echo t_h('settings.card_help.my_profile', [], 'View and edit your profile information.'); ?>"><i class="lucide lucide-help-circle"></i></span>
                    <div class="home-card-icon">
                        <i class="lucide lucide-user"></i>
                    </div>
                    <div class="home-card-content">
                        <span class="home-card-title"><?php echo t_h('profile.card', [], 'My Profile'); ?></span>
                        <span id="profile-username-badge" class="setting-status enabled"><?php echo htmlspecialchars((string)($currentUser['username'] ?? ''), ENT_QUOTES, 'UTF-8'); ?></span>
                    </div>
                </div>

                <!-- Change Password (greyed out when sign-in never uses a local password) -->
                <div class="home-card<?php echo $settingsChangePasswordDisabled ? ' home-card-disabled' : ''; ?>" id="change-password-card"<?php echo $settingsChangePasswordDisabled ? ' aria-disabled="true"' : ''; ?>>
                    <span class="setting-help" data-tooltip="<?php echo $settingsChangePasswordDisabled
                        ? $settingsChangePasswordDisabledHelp
                        : t_h('settings.card_help.change_password', [], 'Change the password used to sign in.'); ?>"><i class="lucide lucide-help-circle"></i></span>
                    <div class="home-card-icon">
                        <i class="lucide lucide-key"></i>
                    </div>
                    <div class="home-card-content">
                        <span class="home-card-title"><?php echo t_h('settings.cards.change_password', [], 'Change Password'); ?></span>
                        <span id="password-status-badge" class="setting-status"><?php echo t_h('common.loading'); ?></span>
                    </div>
                </div>

                <!-- Two-factor authentication (greyed out when sign-in never uses a local
                     password, unless it is already on and has to stay manageable) -->
                <?php $settingsTwoFactorDisabled = $settingsChangePasswordDisabled && !$settingsTwoFactorEnabled; ?>
                <div class="home-card<?php echo $settingsTwoFactorDisabled ? ' home-card-disabled' : ''; ?>" id="two-factor-card"<?php echo $settingsTwoFactorDisabled ? ' aria-disabled="true"' : ''; ?>>
                    <span class="setting-help" data-tooltip="<?php echo $settingsTwoFactorDisabled
                        ? t_h('settings.card_help.two_factor_sso', [], 'Two-factor authentication protects password sign-in. Your account signs in through your identity provider, which handles its own second factor.')
                        : t_h('settings.card_help.two_factor', [], 'Ask for a code from an authenticator app after your password when signing in.'); ?>"><i class="lucide lucide-help-circle"></i></span>
                    <div class="home-card-icon">
                        <i class="lucide lucide-smartphone"></i>
                    </div>
                    <div class="home-card-content">
                        <span class="home-card-title"><?php echo t_h('settings.cards.two_factor', [], 'Two-factor authentication'); ?></span>
                        <span id="two-factor-status-badge" class="setting-status <?php echo $settingsTwoFactorEnabled ? 'enabled' : 'disabled'; ?>"><?php
                            echo $settingsTwoFactorEnabled
                                ? t_h('two_factor.status.enabled', [], 'Enabled')
                                : t_h('two_factor.status.disabled', [], 'Disabled');
                        ?></span>
                    </div>
                </div>

                <!-- App passwords: revocable API credentials for clients that cannot sign in through SSO -->
                <div class="home-card" id="app-passwords-card">
                    <span class="setting-help" data-tooltip="<?php echo t_h('settings.card_help.app_passwords', [], 'Create passwords for apps and extensions that connect through the API, such as the browser extension. They work even when you sign in through SSO, cannot open the web interface or change your account, and can be revoked at any time.'); ?>"><i class="lucide lucide-help-circle"></i></span>
                    <div class="home-card-icon">
                        <i class="lucide lucide-plug"></i>
                    </div>
                    <div class="home-card-content">
                        <span class="home-card-title"><?php echo t_h('settings.cards.app_passwords', [], 'App passwords'); ?></span>
                        <span id="app-passwords-status-badge" class="setting-status <?php echo $settingsAppPasswordsActive > 0 ? 'enabled' : 'disabled'; ?>"><?php
                            if ($settingsAppPasswordsActive === 1) {
                                echo t_h('app_passwords.status.count_one', [], '1 active');
                            } elseif ($settingsAppPasswordsActive > 1) {
                                echo t_h('app_passwords.status.count_other', ['count' => $settingsAppPasswordsActive], '{{count}} active');
                            } else {
                                echo t_h('app_passwords.status.none', [], 'None');
                            }
                        ?></span>
                    </div>
                </div>

                <!-- Connected devices: the profile's open sessions, endable one by one -->
                <div class="home-card" id="sessions-card">
                    <span class="setting-help" data-tooltip="<?php echo t_h('settings.card_help.sessions', [], 'See the browsers and devices currently signed in to your account, and sign out the ones you no longer use.'); ?>"><i class="lucide lucide-help-circle"></i></span>
                    <div class="home-card-icon">
                        <i class="lucide lucide-monitor"></i>
                    </div>
                    <div class="home-card-content">
                        <span class="home-card-title"><?php echo t_h('settings.cards.sessions', [], 'Connected devices'); ?></span>
                        <span id="sessions-status-badge" class="setting-status <?php echo $settingsSessionsCount > 1 ? 'enabled' : 'disabled'; ?>"><?php
                            if ($settingsSessionsCount === 1) {
                                echo t_h('sessions.status.count_one', [], '1 session');
                            } else {
                                echo t_h('sessions.status.count_other', ['count' => $settingsSessionsCount], '{{count}} sessions');
                            }
                        ?></span>
                    </div>
                </div>

                <?php if (!isAutoLoginSession()): ?>
                <!-- Automatic sign-out after inactivity (lib/idle-signout.php,
                     js/session-guard.js). Not offered to a session opened
                     without a password: it would open again at once. -->
                <div class="home-card settings-inline-card settings-card-stacks" id="idle-signout-card">
                    <span class="setting-help" data-tooltip="<?php echo t_h('settings.card_help.idle_signout', [], 'Sign out of this account automatically after this many minutes without using Poznote, up to 1440; 0 turns it off. The open note is saved first. The offline copies of your notes stay in the browser and cannot be opened without your password, unless you choose to erase them with the setting below. Only while Poznote is online: the offline version stays open until you sign out yourself.'); ?>"><i class="lucide lucide-help-circle"></i></span>
                    <div class="home-card-icon"><i class="lucide lucide-clock"></i></div>
                    <div class="home-card-content">
                        <label class="home-card-title" for="idle-signout-input"><?php echo t_h('settings.cards.idle_signout', [], 'Automatic sign-out'); ?></label>
                        <input type="number" id="idle-signout-input" class="settings-inline-control settings-inline-number" data-control="idle-signout-input"
                               min="0" max="<?php echo POZNOTE_IDLE_SIGNOUT_MAX; ?>" step="1" inputmode="numeric"
                               aria-describedby="idle-signout-unit">
                        <span class="settings-inline-unit" id="idle-signout-unit"><?php echo t_h('idle_signout.unit', [], 'minutes'); ?></span>
                    </div>
                </div>

                <?php if (poznoteOfflineModeEnabled()): ?>
                <!-- Sub-setting of the card above (settings-subcard): the
                     automatic sign-out keeps the offline copies unless this
                     is on (Logout always erases them). Only while a delay is
                     set: idle-signout-off hides it otherwise, and
                     js/settings-page.js follows the delay list. -->
                <div class="home-card settings-subcard<?php echo poznoteIdleSignoutMinutes(getSetting('idle_signout_minutes', '')) === 0 ? ' idle-signout-off' : ''; ?>" id="idle-signout-erase-offline-card">
                    <span class="setting-help" data-tooltip="<?php echo t_h('settings.card_help.idle_signout_erase_offline', [], 'Also remove the offline copies of your notes from the browser when you are signed out automatically, as the Logout button always does. Off, they are kept, but nobody can open them without your password: the offline version asks for it, and an account that signs in through SSO does not get offline access until it signs in online again.'); ?>"><i class="lucide lucide-help-circle"></i></span>
                    <div class="home-card-icon"><i class="lucide lucide-trash-2"></i></div>
                    <div class="home-card-content">
                        <span class="home-card-title"><?php echo t_h('settings.cards.idle_signout_erase_offline', [], 'Erase offline notes on automatic sign-out'); ?></span>
                        <span id="idle-signout-erase-offline-status" class="setting-status disabled"><?php echo t_h('common.disabled'); ?></span>
                    </div>
                </div>
                <?php endif; ?>
                <?php endif; ?>

                <?php if ($settingsConnectedAppsCount > 0 || $settingsConnectorUrl !== ''): ?>
                <!-- Connected apps: chat apps signed in to the MCP server through Poznote (OAuth) -->
                <div class="home-card" id="connected-apps-card">
                    <span class="setting-help" data-tooltip="<?php echo t_h('settings.card_help.connected_apps', [], 'Connect chat apps such as ChatGPT or Claude to your notes through the MCP server, and disconnect them at any time.'); ?>"><i class="lucide lucide-help-circle"></i></span>
                    <div class="home-card-icon">
                        <i class="lucide lucide-bot"></i>
                    </div>
                    <div class="home-card-content">
                        <span class="home-card-title"><?php echo t_h('settings.cards.connected_apps', [], 'Connected apps'); ?></span>
                        <span id="connected-apps-status-badge" class="setting-status <?php echo $settingsConnectedAppsCount > 0 ? 'enabled' : 'disabled'; ?>"><?php
                            if ($settingsConnectedAppsCount === 1) {
                                echo t_h('connected_apps.status.count_one', [], '1 app');
                            } elseif ($settingsConnectedAppsCount > 1) {
                                echo t_h('connected_apps.status.count_other', ['count' => $settingsConnectedAppsCount], '{{count}} apps');
                            } else {
                                echo t_h('connected_apps.status.none', [], 'None');
                            }
                        ?></span>
                    </div>
                </div>
                <?php endif; ?>

                <?php if (getCurrentUserId() !== 1): // user ID 1 is the permanent super-admin and can never be deleted ?>
                <!-- Delete Account -->
                <div class="home-card home-card-red" id="delete-account-card">
                    <span class="setting-help" data-tooltip="<?php echo t_h('settings.card_help.delete_account', [], 'Permanently delete your account and all its data.'); ?>"><i class="lucide lucide-help-circle"></i></span>
                    <div class="home-card-icon">
                        <i class="lucide lucide-trash-2"></i>
                    </div>
                    <div class="home-card-content">
                        <span class="home-card-title"><?php echo t_h('settings.cards.delete_account', [], 'Delete Account'); ?></span>
                    </div>
                </div>
                <?php endif; ?>
            </div>

            <div class="settings-group-title"><?php echo t_h('settings.groups.language_region', [], 'Language & region'); ?></div>
            <div class="settings-group">

                <!-- Language: a list in the row (settings-inline-card, see
                     initInlineControl() in js/settings-page.js) -->
                <div class="home-card settings-inline-card" id="language-card">
                    <span class="setting-help" data-tooltip="<?php echo t_h('settings.card_help.language', [], 'Change the language of the interface.'); ?>"><i class="lucide lucide-help-circle"></i></span>
                    <div class="home-card-icon">
                        <i class="lucide lucide-flag"></i>
                    </div>
                    <div class="home-card-content">
                        <label class="home-card-title" for="language-select"><?php echo t_h('settings.language.label'); ?></label>
                        <select id="language-select" class="settings-inline-control settings-inline-select" data-control="language-select">
                            <?php foreach ([
                                'ca' => 'settings.language.catalan',
                                'zh-cn' => 'settings.language.chinese_simplified',
                                'nl' => 'settings.language.dutch',
                                'en' => 'settings.language.english',
                                'fr' => 'settings.language.french',
                                'ja' => 'settings.language.japanese',
                                'ko' => 'settings.language.korean',
                                'de' => 'settings.language.german',
                                'de-ch' => 'settings.language.german_swiss',
                                'pt' => 'settings.language.portuguese',
                                'ru' => 'settings.language.russian',
                                'es' => 'settings.language.spanish',
                            ] as $settingsLangCode => $settingsLangKey): ?>
                            <option value="<?php echo $settingsLangCode; ?>"<?php echo $settingsLangCode === $currentLang ? ' selected' : ''; ?>><?php echo t_h($settingsLangKey); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>

                <!-- Timezone -->
                <div class="home-card settings-inline-card" id="timezone-card">
                    <span class="setting-help" data-tooltip="<?php echo t_h('settings.card_help.timezone', [], 'Set the timezone used to display dates and times.'); ?>"><i class="lucide lucide-help-circle"></i></span>
                    <div class="home-card-icon"><i class="lucide lucide-clock"></i></div>
                    <div class="home-card-content">
                        <label class="home-card-title" for="timezone-select"><?php echo t_h('display.cards.timezone', [], 'Timezone'); ?></label>
                        <select id="timezone-select" class="settings-inline-control settings-inline-select" data-control="timezone-select">
    <?php include __DIR__ . '/../timezone_options.php'; ?>
                        </select>
                    </div>
                </div>

                <!-- Date and Time Format -->
                <div class="home-card" id="date-time-format-card">
                    <span class="setting-help" data-tooltip="<?php echo t_h('settings.card_help.date_time_format', [], 'Choose how dates and times are displayed.'); ?>"><i class="lucide lucide-help-circle"></i></span>
                    <div class="home-card-icon"><i class="lucide lucide-calendar"></i></div>
                    <div class="home-card-content">
                        <span class="home-card-title"><?php echo t_h('display.cards.date_time_format', [], 'Date & time format'); ?></span>
                        <span id="date-time-format-badge" class="setting-status"><?php echo t_h('common.loading'); ?></span>
                    </div>
                </div>
            </div>

            <div class="settings-group-title"><?php echo t_h('settings.groups.storage', [], 'Storage'); ?></div>
            <div class="settings-group">
                <!-- Storage used by this account, at the bottom of the section
                     rather than behind a card of its own. Measuring it walks the account's
                     folders (and asks the backup bucket), so the figures load
                     after the page from storage-stats-user.php?fragment=1. The id
                     is the former card's, so its Element visibility entry still
                     hides it. -->
                <div class="settings-storage-summary" id="storage-stats-user-card"
                     data-src="storage-stats-user.php?fragment=1<?php echo $pageWorkspace !== '' ? '&amp;workspace=' . urlencode($pageWorkspace) : ''; ?>"
                     data-error="<?php echo t_h('settings.storage_summary.error', [], 'Storage usage could not be loaded.'); ?>">
                    <div class="settings-storage-summary-loading"><?php echo t_h('common.loading'); ?></div>
                </div>
            </div>
        </div>

        <!-- WORKSPACES CATEGORY: the list of workspaces with its actions
             (workspaces_section.php, formerly the page workspaces.php), then
             the settings that concern them. -->
        <h2 class="settings-category-title" id="settings-workspaces-section-title"><?php echo t_h('settings.categories.workspaces', [], 'Workspaces'); ?></h2>
        <div class="home-grid settings-grouped" id="<?php echo POZNOTE_SETTINGS_WORKSPACES_SECTION; ?>">

            <!-- The list, with no group title of its own: it is the section -->
            <div class="settings-group">
<?php poznoteRenderWorkspacesList($workspacesSection); ?>
            </div>

            <div class="settings-group-title"><?php echo t_h('settings.groups.preferences', [], 'Preferences'); ?></div>
            <div class="settings-group">

                <!-- Default workspace: the one Poznote opens on -->
                <div class="home-card settings-inline-card settings-card-stacks" id="default-workspace-card">
                    <span class="setting-help" data-tooltip="<?php echo t_h('workspaces.default.description_1', [], 'Choose which workspace opens when you start Poznote.'); ?>"><i class="lucide lucide-help-circle"></i></span>
                    <div class="home-card-icon"><i class="lucide lucide-layers"></i></div>
                    <div class="home-card-content">
                        <label class="home-card-title" for="default-workspace-select"><?php echo t_h('workspaces.default.title', [], 'Default Workspace'); ?></label>
                        <select id="default-workspace-select" class="settings-inline-control settings-inline-select" data-control="default-workspace-select">
<?php poznoteRenderDefaultWorkspaceOptions($workspacesSection); ?>
                        </select>
                    </div>
                </div>

                <!-- The colour of the workspace replaces the Poznote blue on the
                     workspace's pages, Light / Dark / Black themes only
                     (lib/workspace-accent.php, discussion 1788) -->
                <div class="home-card" id="workspace-accent-card">
                    <span class="setting-help" data-tooltip="<?php echo t_h('settings.card_help.workspace_color_accent', [], 'Use the color of the workspace you are in instead of the Poznote blue: icons, hover, the line on the active tab, links and buttons. Only with the Light, Dark and Black themes, the other themes keep their own colors. A workspace without a color, and the Settings pages, stay blue. A workspace gets its color from the Color entry of its … menu, above.'); ?>"><i class="lucide lucide-help-circle"></i></span>
                    <div class="home-card-icon"><i class="lucide lucide-palette"></i></div>
                    <div class="home-card-content">
                        <span class="home-card-title"><?php echo t_h('display.cards.workspace_color_accent', [], 'Workspace color as accent'); ?></span>
                        <span id="workspace-accent-status" class="setting-status enabled"><?php echo t_h('common.enabled'); ?></span>
                    </div>
                </div>

                <?php if ($workspaceActivityEmailsAvailable): ?>
                <!-- Shared workspace emails: off, as the changes happen, or a
                     daily or weekly summary (WorkspaceActivityEmailService) -->
                <div class="home-card settings-inline-card settings-card-stacks<?php echo $workspaceActivityEmailsNoAddress ? ' home-card-disabled' : ''; ?>" id="workspace-activity-emails-card"<?php echo $workspaceActivityEmailsNoAddress ? ' aria-disabled="true"' : ''; ?>>
                    <span class="setting-help" data-tooltip="<?php echo $workspaceActivityEmailsNoAddress
                        ? t_h('settings.card_help.workspace_activity_emails_no_address', [], 'Add an email address to your profile to receive these emails.')
                        : t_h('settings.card_help.workspace_activity_emails', [], 'Receive an email when someone else changes a note in a workspace you share, or in one shared with you. It lists the notes created, edited and deleted, never their content, and is sent to the email address of your profile. As changes happen: a few minutes after the last change. Daily summary: at 8:00. Weekly summary: on Monday at 8:00, in your timezone.'); ?>"><i class="lucide lucide-help-circle"></i></span>
                    <div class="home-card-icon"><i class="lucide lucide-mail"></i></div>
                    <div class="home-card-content">
                        <label class="home-card-title" for="workspace-activity-emails-select"><?php echo t_h('display.cards.workspace_activity_emails', [], 'Shared workspace emails'); ?></label>
                        <select id="workspace-activity-emails-select" class="settings-inline-control settings-inline-select" data-control="workspace-activity-emails-select"<?php echo $workspaceActivityEmailsNoAddress ? ' disabled' : ''; ?>>
                            <option value="off"><?php echo t_h('modals.workspace_activity_emails.options.off', [], 'Off'); ?></option>
                            <option value="instant"><?php echo t_h('modals.workspace_activity_emails.options.instant', [], 'As changes happen'); ?></option>
                            <option value="daily"><?php echo t_h('modals.workspace_activity_emails.options.daily', [], 'Daily summary'); ?></option>
                            <option value="weekly"><?php echo t_h('modals.workspace_activity_emails.options.weekly', [], 'Weekly summary'); ?></option>
                        </select>
                    </div>
                </div>
                <?php endif; ?>
            </div>
        </div>

        <!-- The cards of the two sections below each open one part of
             backup_export.php or restore_import.php (?part=), which then
             shows that part alone. With Sync & history, Integrations and
             Apps, they are the sections the former "Actions" section was
             split into. -->
<?php
require_once __DIR__ . '/../S3BackupService.php';
$s3BackupCardVisible = S3BackupService::isEnabled()
    && (isCurrentUserAdmin() || !in_array('user_s3_backups', TENANT_ISOLATION_FEATURES, true))
    && !poznoteIsUiElementHidden('card:s3-user-backup-section');
$s3RestoreCardVisible = S3BackupService::isEnabled()
    && (isCurrentUserAdmin() || !in_array('user_s3_restore', TENANT_ISOLATION_FEATURES, true))
    && !poznoteIsUiElementHidden('card:s3RestoreSection');
require_once __DIR__ . '/../LocalBackupService.php';
$localBackupCardVisible = LocalBackupService::canCurrentUserBackup();
$localRestoreCardVisible = !empty(LocalBackupService::restorePageBackups());
?>

        <!-- BACKUP & RESTORE CATEGORY: the whole account, out and back in -->
        <h2 class="settings-category-title" id="settings-backup-restore-section-title"><?php echo t_h('settings.categories.backup_restore', [], 'Backup & restore'); ?></h2>
        <div class="home-grid settings-grouped" id="settings-backup-restore-section-grid">

            <div class="settings-group-title"><?php echo t_h('settings.groups.backup', [], 'Backup'); ?></div>
            <div class="settings-group">

                <!-- Complete backup -->
                <a href="backup_export.php?workspace=<?php echo urlencode($pageWorkspace); ?>&amp;part=backup" class="home-card" id="backup-export-card" title="<?php echo t_h('backup_export.sections.complete_backup.title', [], 'Backup to a Poznote ZIP file'); ?>">
                    <span class="setting-help" data-tooltip="<?php echo t_h('settings.card_help.backup_export', [], 'Download your notes, attachments and database as a backup.'); ?>"><i class="lucide lucide-help-circle"></i></span>
                    <div class="home-card-icon">
                        <i class="lucide lucide-upload"></i>
                    </div>
                    <div class="home-card-content">
                        <span class="home-card-title"><?php echo t_h('backup_export.sections.complete_backup.title', [], 'Backup to a Poznote ZIP file'); ?></span>
                    </div>
                </a>

                <?php if ($localBackupCardVisible): ?>
                <!-- Local backups of the own account: same rule as the part of the page it opens -->
                <a href="backup_export.php?workspace=<?php echo urlencode($pageWorkspace); ?>&amp;part=local" class="home-card" id="local-backup-user-card" title="<?php echo t_h('backup_export.sections.local_backup.title', [], 'Backup to a folder on the server'); ?>">
                    <span class="setting-help" data-tooltip="<?php echo t_h('backup_export.sections.local_backup.description', [], 'Save a backup archive of your account into the backup folder of this server, and download the archives already stored there.'); ?>"><i class="lucide lucide-help-circle"></i></span>
                    <div class="home-card-icon">
                        <i class="lucide lucide-hard-drive"></i>
                    </div>
                    <div class="home-card-content">
                        <span class="home-card-title"><?php echo t_h('backup_export.sections.local_backup.title', [], 'Backup to a folder on the server'); ?></span>
                    </div>
                </a>
                <?php endif; ?>

                <?php if ($s3BackupCardVisible): ?>
                <!-- S3 backups of the own account: same rule as the part of the page it opens -->
                <a href="backup_export.php?workspace=<?php echo urlencode($pageWorkspace); ?>&amp;part=s3" class="home-card" id="s3-backup-card" title="<?php echo t_h('backup_export.sections.s3_backup.title', [], 'Backup to S3'); ?>">
                    <span class="setting-help" data-tooltip="<?php echo t_h('backup_export.sections.s3_backup.description', [], 'Upload a backup archive of your account to the S3 bucket configured on this instance, and download the archives already stored there.'); ?>"><i class="lucide lucide-help-circle"></i></span>
                    <div class="home-card-icon">
                        <i class="lucide lucide-cloud"></i>
                    </div>
                    <div class="home-card-content">
                        <span class="home-card-title"><?php echo t_h('backup_export.sections.s3_backup.title', [], 'Backup to S3'); ?></span>
                    </div>
                </a>
                <?php endif; ?>
            </div>

            <div class="settings-group-title"><?php echo t_h('settings.groups.restore', [], 'Restore'); ?></div>
            <div class="settings-group">

                <!-- Restore from an uploaded Poznote ZIP backup -->
                <a href="restore_import.php?workspace=<?php echo urlencode($pageWorkspace); ?>&amp;part=restore-standard" class="home-card" id="restore-import-card" title="<?php echo t_h('restore_import.sections.standard_restore.title', [], 'Restore from a Poznote ZIP backup'); ?>">
                    <span class="setting-help" data-tooltip="<?php echo t_h('restore_import.sections.restore_from_backup.description', [], 'Restore your Poznote database from a complete backup'); ?>"><i class="lucide lucide-help-circle"></i></span>
                    <div class="home-card-icon">
                        <i class="lucide lucide-download"></i>
                    </div>
                    <div class="home-card-content">
                        <span class="home-card-title"><?php echo t_h('restore_import.sections.standard_restore.title', [], 'Restore from a Poznote ZIP backup'); ?></span>
                    </div>
                </a>

                <?php if ($localRestoreCardVisible): ?>
                <!-- Restore from the own archives in the local backup folder: same rule as the part it opens -->
                <a href="restore_import.php?workspace=<?php echo urlencode($pageWorkspace); ?>&amp;part=restore-local" class="home-card" id="restore-local-card" title="<?php echo t_h('restore_import.sections.local_restore.title', [], 'Restore from a folder on the server'); ?>">
                    <span class="setting-help" data-tooltip="<?php echo t_h('restore_import.sections.local_restore.description', [], 'Restore your account directly from one of the backup archives saved in the backup folder of this server.'); ?>"><i class="lucide lucide-help-circle"></i></span>
                    <div class="home-card-icon">
                        <i class="lucide lucide-hard-drive"></i>
                    </div>
                    <div class="home-card-content">
                        <span class="home-card-title"><?php echo t_h('restore_import.sections.local_restore.title', [], 'Restore from a folder on the server'); ?></span>
                    </div>
                </a>
                <?php endif; ?>

                <?php if (!poznoteIsUiElementHidden('card:directCopyRestoreCard')): ?>
                <!-- Restore from an archive copied onto the server -->
                <a href="restore_import.php?workspace=<?php echo urlencode($pageWorkspace); ?>&amp;part=restore-direct-copy" class="home-card" id="restore-direct-copy-card" title="<?php echo t_h('settings.cards.restore_direct_copy', [], 'Restore by direct copy'); ?>">
                    <span class="setting-help" data-tooltip="<?php echo t_h('restore_import.sections.direct_copy_restore.title', [], 'Restore by direct copy (if you have SSH access to the server)'); ?>"><i class="lucide lucide-help-circle"></i></span>
                    <div class="home-card-icon">
                        <i class="lucide lucide-terminal"></i>
                    </div>
                    <div class="home-card-content">
                        <span class="home-card-title"><?php echo t_h('settings.cards.restore_direct_copy', [], 'Restore by direct copy'); ?></span>
                    </div>
                </a>
                <?php endif; ?>

                <?php if ($s3RestoreCardVisible): ?>
                <!-- Restore from the S3 backups of the own account: same rule as the part it opens -->
                <a href="restore_import.php?workspace=<?php echo urlencode($pageWorkspace); ?>&amp;part=restore-s3" class="home-card" id="restore-s3-card" title="<?php echo t_h('restore_import.sections.s3_restore.title', [], 'Restore from S3'); ?>">
                    <span class="setting-help" data-tooltip="<?php echo t_h('restore_import.sections.s3_restore.description', [], 'Restore your account directly from one of the backup archives stored in the S3 bucket of this instance.'); ?>"><i class="lucide lucide-help-circle"></i></span>
                    <div class="home-card-icon">
                        <i class="lucide lucide-cloud"></i>
                    </div>
                    <div class="home-card-content">
                        <span class="home-card-title"><?php echo t_h('restore_import.sections.s3_restore.title', [], 'Restore from S3'); ?></span>
                    </div>
                </a>
                <?php endif; ?>
            </div>
        </div>

        <!-- EXPORT & IMPORT CATEGORY: notes and attachments as plain files -->
        <h2 class="settings-category-title" id="settings-export-import-section-title"><?php echo t_h('settings.categories.export_import', [], 'Export & import'); ?></h2>
        <div class="home-grid settings-grouped" id="settings-export-import-section-grid">

            <div class="settings-group-title"><?php echo t_h('settings.groups.export', [], 'Export'); ?></div>
            <div class="settings-group">

                <!-- Structured export -->
                <a href="backup_export.php?workspace=<?php echo urlencode($pageWorkspace); ?>&amp;part=structured-export" class="home-card" id="structured-export-card" title="<?php echo t_h('backup_export.sections.structured_export.title', [], 'Structured Export'); ?>">
                    <span class="setting-help" data-tooltip="<?php echo t_h('settings.card_help.structured_export', [], 'Export your notes as files, organized in folders like in Poznote.'); ?>"><i class="lucide lucide-help-circle"></i></span>
                    <div class="home-card-icon">
                        <i class="lucide lucide-folder-tree"></i>
                    </div>
                    <div class="home-card-content">
                        <span class="home-card-title"><?php echo t_h('backup_export.sections.structured_export.title', [], 'Structured Export'); ?></span>
                    </div>
                </a>

                <!-- Attachments export -->
                <a href="backup_export.php?workspace=<?php echo urlencode($pageWorkspace); ?>&amp;part=attachments-export" class="home-card" id="attachments-export-card" title="<?php echo t_h('backup_export.sections.attachments_export.title', [], 'Attachments Export'); ?>">
                    <span class="setting-help" data-tooltip="<?php echo t_h('backup_export.sections.attachments_export.description', [], 'Download all the attachments of your account in a single ZIP archive.'); ?>"><i class="lucide lucide-help-circle"></i></span>
                    <div class="home-card-icon">
                        <i class="lucide lucide-paperclip"></i>
                    </div>
                    <div class="home-card-content">
                        <span class="home-card-title"><?php echo t_h('backup_export.sections.attachments_export.title', [], 'Attachments Export'); ?></span>
                    </div>
                </a>
            </div>

            <div class="settings-group-title"><?php echo t_h('settings.groups.import', [], 'Import'); ?><span class="settings-group-hint"><?php echo t_h('restore_import.sections.individual_notes.title', [], 'Do you want to import HTML, Markdown, text files or ZIP archives?'); ?></span></div>
            <div class="settings-group">

                <!-- Import of individual notes -->
                <a href="restore_import.php?workspace=<?php echo urlencode($pageWorkspace); ?>&amp;part=import" class="home-card" id="import-notes-card" title="<?php echo t_h('settings.cards.import_notes', [], 'Import notes'); ?>">
                    <span class="setting-help" data-tooltip="<?php echo t_h('restore_import.sections.individual_notes.description', [], 'Import individual notes (HTML, Markdown or ZIP) to a specific workspace and folder'); ?>"><i class="lucide lucide-help-circle"></i></span>
                    <div class="home-card-icon">
                        <i class="lucide lucide-file-plus"></i>
                    </div>
                    <div class="home-card-content">
                        <span class="home-card-title"><?php echo t_h('settings.cards.import_notes', [], 'Import notes'); ?></span>
                    </div>
                </a>
            </div>
        </div>

        <!-- SYNC & HISTORY CATEGORY: the copies kept along the way, with no
             file to download (Git, revisions, the browser's offline copy). -->
        <h2 class="settings-category-title" id="settings-sync-history-section-title"><?php echo t_h('settings.categories.sync_history', [], 'Sync & history'); ?></h2>
        <div class="home-grid" id="settings-sync-history-section-grid">

            <!-- Git Sync (available to all users) -->
            <div class="home-card settings-card-clickable" id="git-sync-card" data-href="git_sync.php">
                <span class="setting-help" data-tooltip="<?php echo t_h('settings.card_help.git_sync', [], 'Back up your notes to a Git repository and view the synchronization history.'); ?>"><i class="lucide lucide-help-circle"></i></span>
                <div class="home-card-icon">
                    <?php
                    require_once __DIR__ . '/../GitSync.php';
                    $gitSyncSettings = new GitSync($con ?? null, $_SESSION['user_id'] ?? null);
                    $settingsGitProvider = $gitSyncSettings->getProvider();
                    $gitSyncIsConfigured = $gitSyncSettings->isConfigured();
                    $gitSyncIsEnabled = GitSync::isEnabled();
                    ?>
                    <i class="<?php echo ($settingsGitProvider === 'forgejo') ? 'lucide lucide-git-branch' : (($settingsGitProvider === 'gitlab') ? 'lucide lucide-gitlab' : 'lucide lucide-github'); ?>"></i>
                </div>
                <div class="home-card-content">
                    <span class="home-card-title"><?php echo t_h('settings.cards.git_sync', [], 'Git Sync'); ?></span>
                    <span id="git-sync-status-badge" class="setting-status <?php echo (!$gitSyncIsEnabled) ? 'disabled' : ($gitSyncIsConfigured ? 'enabled' : 'disabled'); ?>">
                        <?php
                        if (!$gitSyncIsEnabled) {
                            echo t_h('common.disabled', [], 'Disabled');
                        } elseif ($gitSyncIsConfigured) {
                            echo t_h('git_sync.config.token_set', [], 'Configured');
                        } else {
                            echo t_h('git_sync.config.not_configured', [], 'Not configured');
                        }
                        ?>
                    </span>
                </div>
            </div>

            <!-- Snapshots -->
            <div class="home-card" id="snapshots-card">
                <span class="setting-help" data-tooltip="<?php echo t_h('settings.card_help.snapshots', [], 'Choose for how many days one automatic revision per day is kept, and how many safety revisions (taken before an AI or MCP change) are kept per note.'); ?>"><i class="lucide lucide-help-circle"></i></span>
                <div class="home-card-icon"><i class="lucide lucide-history"></i></div>
                <div class="home-card-content">
                    <span class="home-card-title"><?php echo t_h('display.cards.snapshots', [], 'Revisions'); ?></span>
                    <span id="snapshots-badge" class="setting-status"><?php echo t_h('common.loading'); ?></span>
                </div>
            </div>

            <!-- Offline notes: kept in the browser by js/offline-sync.js -->
            <div class="home-card" id="offline-notes-card">
                <span class="setting-help" data-tooltip="<?php echo t_h('offline.settings.help', [], 'Keep the notes you modified recently in your browser, to open and edit them without a network.'); ?>"><i class="lucide lucide-help-circle"></i></span>
                <div class="home-card-icon"><i class="lucide lucide-wifi-off"></i></div>
                <div class="home-card-content">
                    <span class="home-card-title"><?php echo t_h('offline.settings.card', [], 'Offline notes'); ?></span>
                    <span id="offline-notes-badge" class="setting-status"><?php echo t_h('common.loading'); ?></span>
                </div>
            </div>
        </div>

        <!-- INTEGRATIONS CATEGORY: the outside services this account talks
             to (webhooks, AI provider, transcription server). -->
        <h2 class="settings-category-title" id="settings-integrations-section-title"><?php echo t_h('settings.categories.integrations', [], 'Integrations'); ?></h2>
        <div class="home-grid" id="settings-integrations-section-grid">

            <!-- User Webhooks (per account; tenant isolation can block non-admins) -->
            <?php if ($canUseUserWebhooks): ?>
            <div class="home-card settings-card-clickable" id="user-webhooks-card" data-href="user-webhooks.php">
                <span class="setting-help" data-tooltip="<?php echo t_h('webhooks_user.card_help', [], 'Send events about your own notes (reminder triggered, note created or shared) to external services such as ntfy or n8n via webhooks.'); ?>"><i class="lucide lucide-help-circle"></i></span>
                <div class="home-card-icon">
                    <i class="lucide lucide-webhook"></i>
                </div>
                <div class="home-card-content">
                    <span class="home-card-title"><?php echo t_h('webhooks_user.card', [], 'User Webhooks'); ?></span>
                    <span class="setting-status <?php echo $active_user_webhooks_count > 0 ? 'enabled' : 'disabled'; ?>">
                        <?php echo $active_user_webhooks_count > 0 ? $active_user_webhooks_count : t_h('webhooks_admin.status.none', [], 'None'); ?>
                    </span>
                </div>
            </div>
            <?php endif; ?>

            <!-- My AI Assistant (personal provider and API key) -->
            <div class="home-card settings-card-clickable" id="ai-assistant-user-card" data-href="ai_settings_user.php">
                <span class="setting-help" data-tooltip="<?php echo t_h('ai_settings_user.card_help', [], 'Use the AI assistant with your own provider and API key.'); ?>"><i class="lucide lucide-help-circle"></i></span>
                <div class="home-card-icon">
                    <i class="lucide lucide-bot"></i>
                </div>
                <div class="home-card-content">
                    <span class="home-card-title"><?php echo t_h('ai_settings_user.card', [], 'My AI Assistant'); ?></span>
                    <?php
                    require_once __DIR__ . '/../ai_config.php';
                    $aiUserKeysAllowedCard = poznoteAiUserKeysAllowed();
                    $aiUserConfigCard = poznoteAiUserConfig($con);
                    $aiUserHasConfigCard = $aiUserConfigCard['url'] !== '' && $aiUserConfigCard['model'] !== '';
                    $aiUserActiveCard = $aiUserKeysAllowedCard && poznoteAiConfigUsable($aiUserConfigCard);
                    ?>
                    <span class="setting-status <?php echo $aiUserActiveCard ? 'enabled' : 'disabled'; ?>">
                        <?php
                        if ($aiUserActiveCard) {
                            echo t_h('common.enabled', [], 'Enabled');
                        } elseif ($aiUserKeysAllowedCard && !$aiUserHasConfigCard) {
                            echo t_h('git_sync.config.not_configured', [], 'Not configured');
                        } else {
                            echo t_h('common.disabled', [], 'Disabled');
                        }
                        ?>
                    </span>
                </div>
            </div>

            <!-- My transcription server (personal speech-to-text server) -->
            <div class="home-card settings-card-clickable" id="stt-user-card" data-href="stt_settings_user.php">
                <span class="setting-help" data-tooltip="<?php echo t_h('stt_settings_user.card_help', [], 'Send your dictation to your own speech-to-text server.'); ?>"><i class="lucide lucide-help-circle"></i></span>
                <div class="home-card-icon">
                    <i class="lucide lucide-mic"></i>
                </div>
                <div class="home-card-content">
                    <span class="home-card-title"><?php echo t_h('stt_settings_user.card', [], 'My transcription server'); ?></span>
                    <?php
                    require_once __DIR__ . '/../stt_config.php';
                    $sttUserKeysAllowedCard = poznoteSttUserKeysAllowed();
                    $sttUserConfigCard = poznoteSttUserConfig($con);
                    $sttUserHasConfigCard = $sttUserConfigCard['url'] !== '' && $sttUserConfigCard['model'] !== '';
                    $sttUserActiveCard = $sttUserKeysAllowedCard && poznoteSttConfigUsable($sttUserConfigCard);
                    ?>
                    <span class="setting-status <?php echo $sttUserActiveCard ? 'enabled' : 'disabled'; ?>">
                        <?php
                        if ($sttUserActiveCard) {
                            echo t_h('common.enabled', [], 'Enabled');
                        } elseif ($sttUserKeysAllowedCard && !$sttUserHasConfigCard) {
                            echo t_h('git_sync.config.not_configured', [], 'Not configured');
                        } else {
                            echo t_h('common.disabled', [], 'Disabled');
                        }
                        ?>
                    </span>
                </div>
            </div>
        </div>

        <!-- APPS CATEGORY: Poznote outside the browser tab (extension, PWA). -->
        <h2 class="settings-category-title" id="settings-apps-section-title"><?php echo t_h('settings.categories.apps', [], 'Apps'); ?></h2>
        <div class="home-grid" id="settings-apps-section-grid">

            <!-- Browser Extension -->
            <a href="https://chromewebstore.google.com/detail/poznote-url-saver/bmjclfamahegmgillaghhmnbkjebipbh" target="_blank" rel="noopener noreferrer" class="home-card" id="extension-card">
                <span class="setting-help" data-tooltip="<?php echo t_h('settings.card_help.extension', [], 'Install the browser extension to save web pages into Poznote.'); ?>"><i class="lucide lucide-help-circle"></i></span>
                <div class="home-card-icon">
                    <i class="lucide lucide-chrome"></i>
                </div>
                <div class="home-card-content">
                    <span class="home-card-title"><?php echo t_h('settings.cards.install_extension', [], 'Install extension'); ?></span>
                </div>
            </a>

            <!-- Install App -->
            <div class="home-card" id="install-app-card">
                <span class="setting-help" data-tooltip="<?php echo t_h('settings.card_help.install_app', [], 'Install Poznote as an application on your device (PWA).'); ?>"><i class="lucide lucide-help-circle"></i></span>
                <div class="home-card-icon">
                    <i class="lucide lucide-smartphone"></i>
                </div>
                <div class="home-card-content">
                    <span class="home-card-title"><?php echo t_h('settings.cards.install_app', [], 'Install application (PWA)'); ?></span>
                    <span id="install-app-status" class="setting-status disabled"><?php echo t_h('settings.install_app.status.unavailable', [], 'Unavailable'); ?></span>
                </div>
            </div>
        </div>

        <!-- DISPLAY CATEGORY -->
        <h2 class="settings-category-title" id="display"><?php echo t_h('settings.categories.display', [], 'Display'); ?></h2>
        <div class="home-grid" id="settings-display-section-grid">

            <!-- Show Note Created / Show Note Icons / Show Folder Counts: moved to
                 the "Element visibility" modal (panel:note-created-date,
                 panel:note-icons, panel:folder-note-count). Task lists and
                 notes always get their own default icon
                 (lib/icons.php defaultNoteIconForType). -->

            <!-- The browser tab takes the title and the icon of the open note
                 (js/tab-follows-note.js) -->
            <div class="home-card" id="tab-follows-note-card">
                <span class="setting-help" data-tooltip="<?php echo t_h('settings.card_help.tab_follows_note', [], 'Name the browser tab after the note open in it, with that note\'s icon, instead of the name and icon of this instance. Several tabs open on several notes can then be told apart.'); ?>"><i class="lucide lucide-help-circle"></i></span>
                <div class="home-card-icon"><i class="lucide lucide-app-window"></i></div>
                <div class="home-card-content">
                    <span class="home-card-title"><?php echo t_h('display.cards.tab_follows_note', [], 'Tab follows the open note'); ?></span>
                    <span id="tab-follows-note-status" class="setting-status disabled"><?php echo t_h('common.disabled'); ?></span>
                </div>
            </div>

            <?php if ($isAdmin): ?>
            <!-- Login Display: a text field in the row, saved when it loses
                 the focus or on Enter -->
            <div class="home-card settings-inline-card" id="login-display-card">
                <span class="setting-help" data-tooltip="<?php echo t_h('settings.card_help.login_display', [], 'Customize the title displayed on the login page.'); ?>"><i class="lucide lucide-help-circle"></i></span>
                <div class="home-card-icon">
                    <i class="lucide lucide-user"></i>
                </div>
                <div class="home-card-content">
                    <label class="home-card-title" for="login-display-input"><?php echo t_h('display.cards.login_display', [], 'Login page title'); ?></label>
                    <input type="text" id="login-display-input" class="settings-inline-control settings-inline-text" data-control="login-display-input" maxlength="255" autocomplete="off"
                           placeholder="<?php echo t_h('modals.login_display.placeholder'); ?>">
                </div>
            </div>
            <?php endif; ?>

            <!-- App Font -->
            <div class="home-card settings-inline-card" id="main-font-card">
                <span class="setting-help" data-tooltip="<?php echo t_h('settings.card_help.main_font', [], 'Choose the font used throughout the application.'); ?> <?php echo t_h('modals.main_font.description', [], 'Fonts other than Inter use the fonts installed on your device.'); ?>"><i class="lucide lucide-help-circle"></i></span>
                <div class="home-card-icon">
                    <i class="lucide lucide-type"></i>
                </div>
                <div class="home-card-content">
                    <label class="home-card-title" for="main-font-select"><?php echo t_h('display.cards.main_font', [], 'App font'); ?></label>
                    <select id="main-font-select" class="settings-inline-control settings-inline-select" data-control="main-font-select">
                        <option value="inter" style="font-family: 'Inter', sans-serif;"><?php echo t_h('modals.main_font.options.inter', [], 'Inter (default)'); ?></option>
                        <option value="system" style="font-family: 'Segoe UI', Roboto, 'Helvetica Neue', Arial, sans-serif;"><?php echo t_h('modals.main_font.options.system', [], 'System'); ?></option>
                        <option value="arial" style="font-family: Arial, Helvetica, sans-serif;">Arial</option>
                        <option value="verdana" style="font-family: Verdana, sans-serif;">Verdana</option>
                        <option value="trebuchet" style="font-family: 'Trebuchet MS', sans-serif;">Trebuchet MS</option>
                        <option value="georgia" style="font-family: Georgia, serif;">Georgia</option>
                        <option value="times" style="font-family: 'Times New Roman', serif;">Times New Roman</option>
                        <?php if ($customFonts !== []): ?>
                        <optgroup label="<?php echo t_h('settings.cards.custom_fonts', [], 'Custom fonts'); ?>">
                            <?php foreach ($customFonts as $customFont): ?>
                            <option value="<?php echo htmlspecialchars($customFont['id'], ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars($customFont['name'], ENT_QUOTES, 'UTF-8'); ?></option>
                            <?php endforeach; ?>
                        </optgroup>
                        <?php endif; ?>
                    </select>
                </div>
            </div>

            <!-- Font Size: ten sizes, so a dialog; each badge names what its
                 value sizes when hovered (data-tooltip, css/home/cards.css) -->
            <div class="home-card settings-card-stacks" id="font-size-card">
                <span class="setting-help" data-tooltip="<?php echo t_h('settings.card_help.font_size', [], 'Adjust the font size of notes, sidebar, menus, code blocks, the folder path, tags, attachments and backlinks rows, the outline and the settings page.'); ?>"><i class="lucide lucide-help-circle"></i></span>
                <div class="home-card-icon">
                    <i class="lucide lucide-type-height"></i>
                </div>
                <div class="home-card-content">
                    <span class="home-card-title"><?php echo t_h('display.cards.note_font_size', [], 'Font size'); ?></span>
                    <div class="font-size-badges">
                        <span id="font-size-badge" class="setting-status" data-tooltip="<?php echo t_h('settings.value_help.font_size_notes', [], 'Note content'); ?>"><?php echo t_h('common.loading'); ?></span>
                        <span id="sidebar-font-size-badge" class="setting-status" data-tooltip="<?php echo t_h('settings.value_help.font_size_sidebar', [], 'Sidebar'); ?>"><?php echo t_h('common.loading'); ?></span>
                        <span id="menus-font-size-badge" class="setting-status" data-tooltip="<?php echo t_h('settings.value_help.font_size_menus', [], 'Menus'); ?>"><?php echo t_h('common.loading'); ?></span>
                        <span id="code-block-font-size-badge" class="setting-status" data-tooltip="<?php echo t_h('settings.value_help.font_size_code_blocks', [], 'Code blocks'); ?>"><?php echo t_h('common.loading'); ?></span>
                        <span id="folder-path-font-size-badge" class="setting-status" data-tooltip="<?php echo t_h('settings.value_help.font_size_folder_path', [], 'Folder path'); ?>"><?php echo t_h('common.loading'); ?></span>
                        <span id="tags-font-size-badge" class="setting-status" data-tooltip="<?php echo t_h('settings.value_help.font_size_tags', [], 'Tags'); ?>"><?php echo t_h('common.loading'); ?></span>
                        <span id="attachments-font-size-badge" class="setting-status" data-tooltip="<?php echo t_h('settings.value_help.font_size_attachments', [], 'Attachments'); ?>"><?php echo t_h('common.loading'); ?></span>
                        <span id="backlinks-font-size-badge" class="setting-status" data-tooltip="<?php echo t_h('settings.value_help.font_size_backlinks', [], 'Backlinks'); ?>"><?php echo t_h('common.loading'); ?></span>
                        <span id="outline-font-size-badge" class="setting-status" data-tooltip="<?php echo t_h('settings.value_help.font_size_outline', [], 'Outline'); ?>"><?php echo t_h('common.loading'); ?></span>
                        <span id="settings-font-size-badge" class="setting-status" data-tooltip="<?php echo t_h('settings.value_help.font_size_settings', [], 'Settings page'); ?>"><?php echo t_h('common.loading'); ?></span>
                    </div>
                </div>
            </div>

            <!-- Index Icon Scale: a slider in the row -->
            <div class="home-card settings-inline-card settings-card-stacks" id="index-icon-scale-card">
                <span class="setting-help" data-tooltip="<?php echo t_h('settings.card_help.index_icon_scale', [], 'Adjust the size of the icons in the note list.'); ?>"><i class="lucide lucide-help-circle"></i></span>
                <div class="home-card-icon">
                    <i class="lucide lucide-maximize-2"></i>
                </div>
                <div class="home-card-content">
                    <label class="home-card-title" for="index-icon-scale-range"><?php echo t_h('display.cards.index_icon_scale', [], 'Index icon scaling'); ?></label>
                    <span class="settings-inline-range">
                        <input type="range" id="index-icon-scale-range" class="settings-inline-control" data-control="index-icon-scale-range" min="0.5" max="2.0" step="0.1" value="1.0">
                        <output class="settings-inline-value" for="index-icon-scale-range">1.0x</output>
                    </span>
                </div>
            </div>

            <!-- Icon sidebar icon scale: the same slider for the rail on the far left -->
            <div class="home-card settings-inline-card settings-card-stacks" id="icon-rail-scale-card">
                <span class="setting-help" data-tooltip="<?php echo t_h('settings.card_help.icon_rail_scale', [], 'Adjust the size of the icons in the icon sidebar.'); ?>"><i class="lucide lucide-help-circle"></i></span>
                <div class="home-card-icon">
                    <i class="lucide lucide-maximize-2"></i>
                </div>
                <div class="home-card-content">
                    <label class="home-card-title" for="icon-rail-scale-range"><?php echo t_h('display.cards.icon_rail_scale', [], 'Icon sidebar icon scaling'); ?></label>
                    <span class="settings-inline-range">
                        <input type="range" id="icon-rail-scale-range" class="settings-inline-control" data-control="icon-rail-scale-range" min="0.5" max="2.0" step="0.1" value="1.0">
                        <output class="settings-inline-value" for="icon-rail-scale-range">1.0x</output>
                    </span>
                </div>
            </div>

            <!-- Display profiles: the font sizes, icon sizes and fonts above,
                 saved under a name and applied in one go (js/display-profiles.js
                 builds the dialog). Kept in this browser like what they hold. -->
            <div class="home-card" id="display-profiles-card">
                <span class="setting-help" data-tooltip="<?php echo t_h('settings.card_help.display_profiles', [], 'Save the font sizes, icon sizes and fonts of this browser under a name: one profile per screen (laptop, large screen) or for a presentation. Switch between them in one click with the monitor button of the icon sidebar, on any page.'); ?>"><i class="lucide lucide-help-circle"></i></span>
                <div class="home-card-icon"><i class="lucide lucide-monitor"></i></div>
                <div class="home-card-content">
                    <span class="home-card-title"><?php echo t_h('display.cards.display_profiles', [], 'Display profiles'); ?></span>
                    <span id="display-profiles-status" class="setting-status disabled"><?php echo t_h('common.loading'); ?></span>
                </div>
            </div>

            <!-- Note Color Palette -->
            <div class="home-card" id="note-color-palette-card">
                <span class="setting-help" data-tooltip="<?php echo t_h('settings.card_help.note_color_palette', [], 'Customize the color palette available for notes.'); ?>"><i class="lucide lucide-help-circle"></i></span>
                <div class="home-card-icon"><i class="lucide lucide-palette"></i></div>
                <div class="home-card-content">
                    <span class="home-card-title"><?php echo t_h('display.cards.note_color_palette', [], 'Note colors'); ?></span>
                    <span id="note-color-palette-badge" class="setting-status"><?php echo t_h('common.loading'); ?></span>
                </div>
            </div>

        </div>

        <!-- ELEMENT VISIBILITY CATEGORY: the checklist used to live in a modal
             opened from a Display card; it is a section of its own now, see
             ui_customization_settings.php -->
        <h2 class="settings-category-title" id="ui-customization"><?php echo t_h('settings.categories.ui_customization', [], 'Element visibility'); ?></h2>
        <div class="home-grid settings-section-inline" id="settings-ui-customization-section-grid">
            <?php include __DIR__ . '/../ui_customization_settings.php'; ?>
        </div>

        <!-- SIDEBAR CATEGORY -->
        <h2 class="settings-category-title" id="sidebar"><?php echo t_h('settings.categories.sidebar', [], 'Sidebar'); ?></h2>
        <div class="home-grid" id="settings-sidebar-section-grid">

            <!-- Highlight Current Folder Tree -->
            <div class="home-card" id="folder-tree-highlight-card">
                <span class="setting-help" data-tooltip="<?php echo t_h('settings.card_help.highlight_current_folder_tree', [], 'Dim the notes and folders that sit outside the folder hierarchy you are working in, as much or as little as you like.'); ?>"><i class="lucide lucide-help-circle"></i></span>
                <div class="home-card-icon"><i class="lucide lucide-folder-tree"></i></div>
                <div class="home-card-content">
                    <span class="home-card-title"><?php echo t_h('display.cards.highlight_current_folder_tree', [], 'Highlight current folder tree'); ?></span>
                    <span id="folder-tree-highlight-status" class="setting-status"><?php echo t_h('common.loading'); ?></span>
                </div>
            </div>

            <!-- When the tree follows the open note (sidebar_follow_note_cases,
                 lib/tree-follow.php): the card opens #treeFollowModal, also
                 reached from the tree's view options menu (?open=tree-follow) -->
            <div class="home-card" id="tree-follow-note-card">
                <span class="setting-help" data-tooltip="<?php echo t_h('settings.card_help.tree_follow', [], 'Choose when the notes list opens the folders of the note you open and scrolls to it: a click in Favorites or Recent notes, a followed link, the quick switcher, and any other way.'); ?>"><i class="lucide lucide-help-circle"></i></span>
                <div class="home-card-icon"><i class="lucide lucide-crosshair"></i></div>
                <div class="home-card-content">
                    <span class="home-card-title"><?php echo t_h('sidebar.follow_note', [], 'Follow the open note'); ?></span>
                    <span id="tree-follow-note-badge" class="setting-status"><?php echo t_h('common.loading'); ?></span>
                </div>
            </div>

            <!-- Icon Sidebar Order -->
            <div class="home-card" id="icon-sidebar-order-card">
                <span class="setting-help" data-tooltip="<?php echo t_h('settings.card_help.icon_sidebar_order', [], 'Change the order and the color of the buttons in the icon sidebar and place separators between them.'); ?>"><i class="lucide lucide-help-circle"></i></span>
                <div class="home-card-icon"><i class="lucide lucide-arrow-up-down"></i></div>
                <div class="home-card-content">
                    <span class="home-card-title"><?php echo t_h('display.cards.icon_sidebar_order', [], 'Icon sidebar layout'); ?></span>
                    <span id="icon-sidebar-order-badge" class="setting-status enabled"><?php echo t_h('display.badges.icon_sidebar_order_configure', [], 'Configure'); ?></span>
                </div>
            </div>

            <!-- Note Age Filter -->
            <div class="home-card" id="note-age-filter-card">
                <span class="setting-help" data-tooltip="<?php echo t_h('settings.card_help.note_age_filter', [], 'Only show notes updated within the chosen number of days.'); ?>"><i class="lucide lucide-help-circle"></i></span>
                <div class="home-card-icon"><i class="lucide lucide-filter"></i></div>
                <div class="home-card-content">
                    <span class="home-card-title"><?php echo t_h('display.cards.note_age_filter', [], 'Note age filter'); ?></span>
                    <span id="note-age-filter-badge" class="setting-status"><?php echo t_h('common.loading'); ?></span>
                </div>
            </div>

            <!-- Notes Without Folders Position -->
            <div class="home-card" id="notes-without-folders-card">
                <span class="setting-help" data-tooltip="<?php echo t_h('settings.card_help.notes_without_folders', [], 'Show notes without a folder after the folder list instead of before.'); ?>"><i class="lucide lucide-help-circle"></i></span>
                <div class="home-card-icon"><i class="lucide lucide-folder-tree"></i></div>
                <div class="home-card-content">
                    <span class="home-card-title"><?php echo t_h('display.cards.notes_without_folders_after', [], 'Show notes after folders'); ?></span>
                    <span id="notes-without-folders-status" class="setting-status disabled"><?php echo t_h('common.disabled'); ?></span>
                </div>
            </div>

            <!-- Folder icon click opens the Kanban view (issue 1566) -->
            <div class="home-card" id="folder-icon-kanban-card">
                <span class="setting-help" data-tooltip="<?php echo t_h('settings.card_help.folder_icon_opens_kanban', [], 'A click on a folder icon in the notes list opens the folder\'s Kanban view instead of the icon picker. The icon can still be changed from the folder menu or from the Kanban view.'); ?>"><i class="lucide lucide-help-circle"></i></span>
                <div class="home-card-icon"><i class="lucide lucide-columns-2"></i></div>
                <div class="home-card-content">
                    <span class="home-card-title"><?php echo t_h('display.cards.folder_icon_opens_kanban', [], 'Folder icon opens Kanban'); ?></span>
                    <span id="folder-icon-kanban-status" class="setting-status disabled"><?php echo t_h('common.disabled'); ?></span>
                </div>
            </div>

            <!-- Folder counts of the tree: a pill by default, "(12)" when on -->
            <div class="home-card" id="folder-count-parentheses-card">
                <span class="setting-help" data-tooltip="<?php echo t_h('settings.card_help.folder_count_parentheses', [], 'Show the number of notes of a folder in parentheses, like (12), instead of a small pill.'); ?>"><i class="lucide lucide-help-circle"></i></span>
                <div class="home-card-icon"><i class="lucide lucide-hash"></i></div>
                <div class="home-card-content">
                    <span class="home-card-title"><?php echo t_h('display.cards.folder_count_parentheses', [], 'Folder counts in parentheses'); ?></span>
                    <span id="folder-count-parentheses-status" class="setting-status disabled"><?php echo t_h('common.disabled'); ?></span>
                </div>
            </div>

            <?php if (poznoteOfflineModeEnabled()): ?>
            <!-- Offline notes marked in the tree (js/offline-marks.js) -->
            <div class="home-card" id="sidebar-offline-marks-card">
                <span class="setting-help" data-tooltip="<?php echo t_h('settings.card_help.sidebar_offline_marks', [], 'Show a small dot next to the notes available offline in this browser.'); ?>"><i class="lucide lucide-help-circle"></i></span>
                <div class="home-card-icon"><i class="lucide lucide-circle-dot"></i></div>
                <div class="home-card-content">
                    <span class="home-card-title"><?php echo t_h('display.cards.sidebar_offline_marks', [], 'Show offline dot'); ?></span>
                    <span id="sidebar-offline-marks-status" class="setting-status enabled"><?php echo t_h('common.enabled'); ?></span>
                </div>
            </div>
            <?php endif; ?>

        </div>

        <!-- NOTE CONTENT CATEGORY -->
        <h2 class="settings-category-title" id="note-content"><?php echo t_h('settings.categories.note_content', [], 'Note content'); ?></h2>
        <div class="home-grid settings-grouped" id="settings-note-content-section-grid">

            <!-- Show Folder Counts: moved to the "Element visibility" modal
                 (panel:folder-note-count). -->

            <div class="settings-group-title"><?php echo t_h('settings.groups.layout', [], 'Layout'); ?></div>
            <div class="settings-group">

                <!-- Note Width: a slider in the row, as a percentage of the note
                     column; the far right end is full width -->
                <div class="home-card settings-inline-card desktop-only" id="note-width-card">
                    <span class="setting-help" data-tooltip="<?php echo t_h('settings.card_help.note_width', [], 'Adjust the maximum width of the note content.'); ?>"><i class="lucide lucide-help-circle"></i></span>
                    <div class="home-card-icon"><i class="lucide lucide-move-horizontal"></i></div>
                    <div class="home-card-content">
                        <label class="home-card-title" for="note-width-range"><?php echo t_h('display.cards.note_content_width', [], 'Note Content Width'); ?></label>
                        <span class="settings-inline-range">
                            <input type="range" id="note-width-range" class="settings-inline-control" data-control="note-width-range" min="10" max="100" step="1" value="100">
                            <output class="settings-inline-value" for="note-width-range"><?php echo t_h('modals.note_width.full_width', [], 'Full Width'); ?></output>
                        </span>
                    </div>
                </div>

                <!-- Space below the note (discussion 1564) -->
                <div class="home-card" id="note-virtual-space-card">
                    <span class="setting-help" data-tooltip="<?php echo t_h('settings.card_help.note_virtual_space', [], 'Leave empty room under the last line of a note, so the end of the text can be scrolled up to the middle of the screen instead of staying at the very bottom.'); ?>"><i class="lucide lucide-help-circle"></i></span>
                    <div class="home-card-icon"><i class="lucide lucide-move-vertical"></i></div>
                    <div class="home-card-content">
                        <span class="home-card-title"><?php echo t_h('display.cards.note_virtual_space', [], 'Space below the note'); ?></span>
                        <span id="note-virtual-space-status" class="setting-status enabled"><?php echo t_h('common.enabled'); ?></span>
                    </div>
                </div>

                <!-- Default Image Border (No Padding) -->
                <div class="home-card" id="default-image-border-card">
                    <span class="setting-help" data-tooltip="<?php echo t_h('settings.card_help.default_image_border', [], 'Display images in notes with a border and no padding by default.'); ?>"><i class="lucide lucide-help-circle"></i></span>
                    <div class="home-card-icon"><i class="lucide lucide-image"></i></div>
                    <div class="home-card-content">
                        <span class="home-card-title"><?php echo t_h('display.cards.default_image_border_no_padding', [], 'Default image border (no padding)'); ?></span>
                        <span id="default-image-border-status" class="setting-status disabled"><?php echo t_h('common.disabled'); ?></span>
                    </div>
                </div>
            </div>

            <!-- Links: how links between notes show (backlinks row, preview of a
                 linked note on hover). -->
            <div class="settings-group-title"><?php echo t_h('settings.groups.links', [], 'Links'); ?></div>
            <div class="settings-group">

                <!-- Backlinks at Bottom -->
                <div class="home-card" id="backlinks-at-bottom-card">
                    <span class="setting-help" data-tooltip="<?php echo t_h('settings.card_help.backlinks_at_bottom', [], 'Show the backlinks section at the bottom of notes instead of the top.'); ?>"><i class="lucide lucide-help-circle"></i></span>
                    <div class="home-card-icon"><i class="lucide lucide-link"></i></div>
                    <div class="home-card-content">
                        <span class="home-card-title"><?php echo t_h('display.cards.backlinks_at_bottom', [], 'Backlinks at bottom'); ?></span>
                        <span id="backlinks-at-bottom-status" class="setting-status disabled"><?php echo t_h('common.disabled'); ?></span>
                    </div>
                </div>

                <!-- Preview of a linked note on hover (js/note-link-preview.js) -->
                <div class="home-card" id="note-link-preview-card">
                    <span class="setting-help" data-tooltip="<?php echo t_h('settings.card_help.note_link_preview', [], 'Hovering a link to another note shows that note in a small window, read only, without leaving the note you are in. Not on touch screens.'); ?>"><i class="lucide lucide-help-circle"></i></span>
                    <div class="home-card-icon"><i class="lucide lucide-eye"></i></div>
                    <div class="home-card-content">
                        <span class="home-card-title"><?php echo t_h('display.cards.note_link_preview', [], 'Note preview on link hover'); ?></span>
                        <span id="note-link-preview-status" class="setting-status enabled"><?php echo t_h('common.enabled'); ?></span>
                    </div>
                </div>
            </div>

            <!-- Editing: how typing in a note behaves. The command menu shortcut
                 came from the former "Other" section. -->
            <div class="settings-group-title"><?php echo t_h('settings.groups.editing', [], 'Editing'); ?></div>
            <div class="settings-group">

                <!-- Spellcheck in notes (the setting keeps its spellcheck_html_notes key) -->
                <div class="home-card" id="spellcheck-html-notes-card">
                    <span class="setting-help" data-tooltip="<?php echo t_h('settings.card_help.spellcheck_html_notes', [], 'Enable the browser spell checker in notes.'); ?>"><i class="lucide lucide-help-circle"></i></span>
                    <div class="home-card-icon"><i class="lucide lucide-list-check"></i></div>
                    <div class="home-card-content">
                        <span class="home-card-title"><?php echo t_h('display.cards.spellcheck_html_notes', [], 'Spell check'); ?></span>
                        <span id="spellcheck-html-notes-status" class="setting-status disabled"><?php echo t_h('common.disabled'); ?></span>
                    </div>
                </div>

                <!-- Auto-capitalisation (discussion 1793): a phone keyboard puts a
                     capital after ". " and at a new line in the notes and the task
                     fields. On by default (note_autocapitalize, only "0" turns it
                     off), read by index.php. Shown on a mobile screen only (up to
                     800px), a computer keyboard has nothing to do with it -->
                <div class="home-card mobile-only" id="note-autocapitalize-card">
                    <span class="setting-help" data-tooltip="<?php echo t_h('settings.card_help.note_autocapitalize', [], 'On a phone, the keyboard starts each sentence and each new line with a capital letter in notes and tasks. Your keyboard can also turn this off for every app.'); ?>"><i class="lucide lucide-help-circle"></i></span>
                    <div class="home-card-icon"><i class="lucide lucide-a-large-small"></i></div>
                    <div class="home-card-content">
                        <span class="home-card-title"><?php echo t_h('display.cards.note_autocapitalize', [], 'Auto-capitalisation'); ?></span>
                        <span id="note-autocapitalize-status" class="setting-status enabled"><?php echo t_h('common.enabled'); ?></span>
                    </div>
                </div>

                <!-- Slash menu trigger: the key that opens the command menu, on a
                     computer (slash_menu_trigger) and on a mobile screen up to
                     800px wide (slash_menu_trigger_mobile), read by
                     js/slash-command.js. Both rows show on every device so
                     either can be set from the other. -->
                <div class="home-card settings-inline-card settings-card-stacks" id="slash-menu-trigger-card">
                    <span class="setting-help" data-tooltip="<?php echo t_h('settings.card_help.slash_menu_trigger', [], 'On a computer, choose whether the command menu opens by typing /, with Alt + /, or not from the keyboard at all. A right-click in a note opens it whatever this is set to.'); ?>"><i class="lucide lucide-help-circle"></i></span>
                    <div class="home-card-icon"><i class="lucide lucide-monitor"></i></div>
                    <div class="home-card-content">
                        <label class="home-card-title" for="slash-menu-trigger-select"><?php echo t_h('display.cards.slash_menu_trigger', [], 'Command menu shortcut (computer)'); ?></label>
                        <select id="slash-menu-trigger-select" class="settings-inline-control settings-inline-select" data-control="slash-menu-trigger-select">
                            <option value="slash"><?php echo t_h('display.badges.slash_menu_slash', [], '/'); ?></option>
                            <option value="alt-slash"><?php echo t_h('display.badges.slash_menu_alt_slash', [], 'Alt + /'); ?></option>
                            <option value="disabled"><?php echo t_h('common.disabled', [], 'Disabled'); ?></option>
                        </select>
                    </div>
                </div>

                <!-- The help icon is hidden on touch screens, so the mobile row
                     says under its title that the + button of the mobile
                     editor bar opens the same menu. -->
                <div class="home-card settings-inline-card settings-card-stacks settings-card-with-note" id="slash-menu-trigger-mobile-card">
                    <span class="setting-help" data-tooltip="<?php echo t_h('settings.card_help.slash_menu_trigger_mobile', [], 'On mobile, choose whether the command menu opens by typing /, with Alt + / from a hardware keyboard, or not from the keyboard at all.'); ?>"><i class="lucide lucide-help-circle"></i></span>
                    <div class="home-card-icon"><i class="lucide lucide-smartphone"></i></div>
                    <div class="home-card-content">
                        <label class="home-card-title" for="slash-menu-trigger-mobile-select"><?php echo t_h('display.cards.slash_menu_trigger_mobile', [], 'Command menu shortcut (mobile)'); ?></label>
                        <select id="slash-menu-trigger-mobile-select" class="settings-inline-control settings-inline-select" data-control="slash-menu-trigger-mobile-select">
                            <option value="slash"><?php echo t_h('display.badges.slash_menu_slash', [], '/'); ?></option>
                            <option value="alt-slash"><?php echo t_h('display.badges.slash_menu_alt_slash', [], 'Alt + /'); ?></option>
                            <option value="disabled"><?php echo t_h('common.disabled', [], 'Disabled'); ?></option>
                        </select>
                        <span class="settings-card-note"><?php echo t_h('settings.card_notes.slash_menu_trigger_mobile', [], 'On mobile, the toolbar above the keyboard has a + button that opens the same menu, whatever this is set to.'); ?></span>
                    </div>
                </div>

                <!-- Formatting toolbar (format_toolbar_mode): where the formatting
                     buttons show when text is selected in a note on a computer,
                     in the note toolbar in place of the note actions ('toolbar')
                     or in a menu floating above the selection ('floating', the
                     default), read by js/events-text-selection.js. Mobile keeps
                     its own bar. -->
                <div class="home-card settings-inline-card settings-card-stacks" id="format-toolbar-mode-card">
                    <span class="setting-help" data-tooltip="<?php echo t_h('settings.card_help.format_toolbar_mode', [], 'On a computer, choose where the formatting buttons show when you select text in a note: in the note toolbar, in place of the note actions, or in a menu floating above the selection, which leaves the note toolbar as it is.'); ?>"><i class="lucide lucide-help-circle"></i></span>
                    <div class="home-card-icon"><i class="lucide lucide-bold"></i></div>
                    <div class="home-card-content">
                        <label class="home-card-title" for="format-toolbar-mode-select"><?php echo t_h('display.cards.format_toolbar_mode', [], 'Formatting toolbar'); ?></label>
                        <select id="format-toolbar-mode-select" class="settings-inline-control settings-inline-select" data-control="format-toolbar-mode-select">
                            <option value="floating"><?php echo t_h('display.badges.format_toolbar_mode_floating', [], 'Floating above the selection'); ?></option>
                            <option value="toolbar"><?php echo t_h('display.badges.format_toolbar_mode_toolbar', [], 'In the note toolbar'); ?></option>
                        </select>
                    </div>
                </div>

            </div>

            <!-- Task lists: settings that only apply to task list notes. -->
            <div class="settings-group-title"><?php echo t_h('settings.groups.task_lists', [], 'Task lists'); ?></div>
            <div class="settings-group">

                <!-- Tasklist Insert Order -->
                <div class="home-card settings-inline-card" id="tasklist-insert-order-card">
                    <span class="setting-help" data-tooltip="<?php echo t_h('settings.card_help.tasklist_insert_order', [], 'Choose whether new tasks are added to the top or the bottom of task lists.'); ?>"><i class="lucide lucide-help-circle"></i></span>
                    <div class="home-card-icon"><i class="lucide lucide-arrow-down"></i></div>
                    <div class="home-card-content">
                        <label class="home-card-title" for="tasklist-insert-order-select"><?php echo t_h('display.cards.tasklist_insert_order', [], 'Task list insert order'); ?></label>
                        <select id="tasklist-insert-order-select" class="settings-inline-control settings-inline-select" data-control="tasklist-insert-order-select">
                            <option value="top"><?php echo t_h('tasklist.insert_order_top', [], 'Top'); ?></option>
                            <option value="bottom" selected><?php echo t_h('tasklist.insert_order_bottom', [], 'Bottom'); ?></option>
                        </select>
                    </div>
                </div>
            </div>

            <div class="settings-group-title"><?php echo t_h('settings.groups.attachments', [], 'Attachments'); ?></div>
            <div class="settings-group">

                <!-- Attachments at Bottom -->
                <div class="home-card" id="attachments-at-bottom-card">
                    <span class="setting-help" data-tooltip="<?php echo t_h('settings.card_help.attachments_at_bottom', [], 'Show the attachments section at the bottom of notes instead of the top.'); ?>"><i class="lucide lucide-help-circle"></i></span>
                    <div class="home-card-icon"><i class="lucide lucide-paperclip"></i></div>
                    <div class="home-card-content">
                        <span class="home-card-title"><?php echo t_h('display.cards.attachments_at_bottom', [], 'Attachments at bottom'); ?></span>
                        <span id="attachments-at-bottom-status" class="setting-status disabled"><?php echo t_h('common.disabled'); ?></span>
                    </div>
                </div>

                <!-- The note's attachments on one line that slides sideways -->
                <div class="home-card" id="attachments-single-line-card">
                    <span class="setting-help" data-tooltip="<?php echo t_h('settings.card_help.attachments_single_line', [], 'Show the note\'s attachments on a single line instead of wrapping them onto several lines. Slide the line with a finger or the mouse; when it is cut, it ends with "…".'); ?>"><i class="lucide lucide-help-circle"></i></span>
                    <div class="home-card-icon"><i class="lucide lucide-move-horizontal"></i></div>
                    <div class="home-card-content">
                        <span class="home-card-title"><?php echo t_h('display.cards.attachments_single_line', [], 'Attachments on one line'); ?></span>
                        <span id="attachments-single-line-status" class="setting-status disabled"><?php echo t_h('common.disabled'); ?></span>
                    </div>
                </div>

                <!-- "Link to attachment" inserts a card instead of a plain link -->
                <div class="home-card" id="attachment-links-as-cards-card">
                    <span class="setting-help" data-tooltip="<?php echo t_h('settings.card_help.attachment_links_as_cards', [], 'Show attachment links that are alone on their line as cards; in a sentence they get a small paperclip. Notes are not changed.'); ?>"><i class="lucide lucide-help-circle"></i></span>
                    <div class="home-card-icon"><i class="lucide lucide-file-text"></i></div>
                    <div class="home-card-content">
                        <span class="home-card-title"><?php echo t_h('display.cards.attachment_links_as_cards', [], 'Attachment links as cards'); ?></span>
                        <span id="attachment-links-as-cards-status" class="setting-status disabled"><?php echo t_h('common.disabled'); ?></span>
                    </div>
                </div>

                <!-- Attachment Previews in Notes -->
                <div class="home-card" id="attachment-previews-card">
                    <span class="setting-help" data-tooltip="<?php echo t_h('settings.card_help.attachment_previews', [], 'Show previews of attachments inside notes.'); ?>"><i class="lucide lucide-help-circle"></i></span>
                    <div class="home-card-icon"><i class="lucide lucide-file-image"></i></div>
                    <div class="home-card-content">
                        <span class="home-card-title"><?php echo t_h('display.cards.attachment_previews_in_note', [], 'Attachment previews'); ?></span>
                        <span id="attachment-previews-status" class="setting-status disabled"><?php echo t_h('common.disabled'); ?></span>
                    </div>
                </div>

                <!-- Images inserted in the note, listed with the other attachments -->
                <div class="home-card" id="attachments-inserted-images-card">
                    <span class="setting-help" data-tooltip="<?php echo t_h('settings.card_help.attachments_show_inserted_images', [], 'Images pasted or inserted in a note are stored as attachments. They are hidden from the attachment lists so that they do not bury the other files. Enable this to list them too.'); ?>"><i class="lucide lucide-help-circle"></i></span>
                    <div class="home-card-icon"><i class="lucide lucide-image"></i></div>
                    <div class="home-card-content">
                        <span class="home-card-title"><?php echo t_h('display.cards.attachments_show_inserted_images', [], 'Inserted images in attachments'); ?></span>
                        <span id="attachments-inserted-images-status" class="setting-status disabled"><?php echo t_h('common.disabled'); ?></span>
                    </div>
                </div>
            </div>

            <div class="settings-group-title"><?php echo t_h('settings.groups.code', [], 'Code'); ?></div>
            <div class="settings-group">

                <!-- Code Block Word Wrap -->
                <div class="home-card" id="code-wrap-card">
                    <span class="setting-help" data-tooltip="<?php echo t_h('settings.card_help.code_wrap', [], 'Wrap long lines in code blocks instead of scrolling horizontally.'); ?>"><i class="lucide lucide-help-circle"></i></span>
                    <div class="home-card-icon"><i class="lucide lucide-code"></i></div>
                    <div class="home-card-content">
                        <span class="home-card-title"><?php echo t_h('display.cards.code_block_word_wrap', [], 'Code block word wrap'); ?></span>
                        <span id="code-wrap-status" class="setting-status enabled"><?php echo t_h('common.enabled'); ?></span>
                    </div>
                </div>

                <!-- Code Block Line Numbers -->
                <div class="home-card" id="code-line-numbers-card">
                    <span class="setting-help" data-tooltip="<?php echo t_h('settings.card_help.code_line_numbers', [], 'Show line numbers in code blocks in the markdown preview.'); ?>"><i class="lucide lucide-help-circle"></i></span>
                    <div class="home-card-icon"><i class="lucide lucide-list-ordered"></i></div>
                    <div class="home-card-content">
                        <span class="home-card-title"><?php echo t_h('display.cards.code_block_line_numbers', [], 'Code block line numbers'); ?></span>
                        <span id="code-line-numbers-status" class="setting-status disabled"><?php echo t_h('common.disabled'); ?></span>
                    </div>
                </div>

                <!-- How much of its listing a folded code block keeps on screen
                     (lib/code-block-fold.php, css/components/code-block-fold.css) -->
                <div class="home-card settings-inline-card settings-card-stacks" id="code-collapsed-lines-card">
                    <span class="setting-help" data-tooltip="<?php echo t_h('settings.card_help.code_block_collapsed_lines', [], 'How much of a code block stays on screen once it is folded. A block with no more lines than this is not offered the fold chevron, folding it would hide nothing.'); ?>"><i class="lucide lucide-help-circle"></i></span>
                    <div class="home-card-icon"><i class="lucide lucide-chevrons-down-up"></i></div>
                    <div class="home-card-content">
                        <label class="home-card-title" for="code-collapsed-lines-input"><?php echo t_h('display.cards.code_block_collapsed_lines', [], 'Folded code blocks'); ?></label>
                        <input type="number" id="code-collapsed-lines-input" class="settings-inline-control settings-inline-number" data-control="code-collapsed-lines-input"
                               min="<?php echo POZNOTE_CODE_COLLAPSED_LINES_MIN; ?>" max="<?php echo POZNOTE_CODE_COLLAPSED_LINES_MAX; ?>" step="1" inputmode="numeric"
                               aria-describedby="code-collapsed-lines-unit">
                        <span class="settings-inline-unit" id="code-collapsed-lines-unit"><?php echo t_h('modals.code_block_collapsed_lines.unit', [], 'lines'); ?></span>
                    </div>
                </div>
            </div>
        </div>

        <!-- MARKDOWN CATEGORY -->
        <h2 class="settings-category-title" id="markdown"><?php echo t_h('settings.categories.markdown', [], 'Markdown'); ?></h2>
        <div class="home-grid" id="settings-markdown-section-grid">

            <!-- Default View Mode (split, the default / preview / edit / live preview / rich text / last used) -->
            <div class="home-card settings-inline-card settings-card-stacks" id="markdown-default-view-mode-card">
                <span class="setting-help" data-tooltip="<?php echo t_h('settings.card_help.markdown_default_view_mode', [], 'Choose whether notes open in preview, edit, live preview, rich text or split mode.'); ?> <?php echo t_h('modals.markdown_default_view_mode.hint', [], 'A note you switch to another mode opens again in the default mode next time.'); ?>"><i class="lucide lucide-help-circle"></i></span>
                <div class="home-card-icon"><i class="lucide lucide-book-open"></i></div>
                <div class="home-card-content">
                    <label class="home-card-title" for="markdown-default-view-mode-select"><?php echo t_h('display.cards.markdown_default_view_mode', [], 'Default view mode'); ?></label>
                    <select id="markdown-default-view-mode-select" class="settings-inline-control settings-inline-select" data-icon-select data-control="markdown-default-view-mode-select">
                        <option value="rich" data-icon="lucide lucide-type"><?php echo t_h('modals.markdown_default_view_mode.options.rich', [], 'Rich text'); ?></option>
                        <option value="split" data-icon="lucide lucide-columns-2"><?php echo t_h('modals.markdown_default_view_mode.options.split_short', [], 'Split'); ?></option>
                        <option value="preview" data-icon="lucide lucide-file-text"><?php echo t_h('modals.markdown_default_view_mode.options.preview', [], 'Preview'); ?></option>
                        <option value="edit" data-icon="lucide lucide-pencil"><?php echo t_h('modals.markdown_default_view_mode.options.edit', [], 'Edit'); ?></option>
                        <option value="live" data-icon="devicon-markdown"><?php echo t_h('modals.markdown_default_view_mode.options.live', [], 'Live preview'); ?></option>
                        <option value="last" data-icon="lucide lucide-history"><?php echo t_h('modals.markdown_default_view_mode.options.last', [], 'Last used mode'); ?></option>
                    </select>
                </div>
            </div>

            <!-- View mode of a new, empty note (split / edit / live preview / rich text) -->
            <div class="home-card settings-inline-card settings-card-stacks" id="markdown-new-note-view-mode-card">
                <span class="setting-help" data-tooltip="<?php echo t_h('settings.card_help.markdown_new_note_view_mode', [], 'Choose whether a new note opens in split, edit, live preview or rich text mode. With live preview or rich text, the other notes switch to that view too. On a phone a new note never opens in split mode.'); ?>"><i class="lucide lucide-help-circle"></i></span>
                <div class="home-card-icon"><i class="lucide lucide-file-plus"></i></div>
                <div class="home-card-content">
                    <label class="home-card-title" for="markdown-new-note-view-mode-select"><?php echo t_h('display.cards.markdown_new_note_view_mode', [], 'New note view mode'); ?></label>
                    <select id="markdown-new-note-view-mode-select" class="settings-inline-control settings-inline-select" data-icon-select data-control="markdown-new-note-view-mode-select">
                        <option value="rich" data-icon="lucide lucide-type"><?php echo t_h('modals.markdown_default_view_mode.options.rich', [], 'Rich text'); ?></option>
                        <option value="split" data-icon="lucide lucide-columns-2"><?php echo t_h('modals.markdown_default_view_mode.options.split_short', [], 'Split'); ?></option>
                        <option value="edit" data-icon="lucide lucide-pencil"><?php echo t_h('modals.markdown_default_view_mode.options.edit', [], 'Edit'); ?></option>
                        <option value="live" data-icon="devicon-markdown"><?php echo t_h('modals.markdown_default_view_mode.options.live', [], 'Live preview'); ?></option>
                    </select>
                </div>
            </div>

            <!-- Views the view menu offers besides the classic one (discussion 1677) -->
            <div class="home-card settings-inline-card settings-card-stacks" id="markdown-view-cycle-card">
                <span class="setting-help" data-tooltip="<?php echo t_h('settings.card_help.markdown_view_cycle', [], 'Choose the views the view menu of a note offers besides the classic view (preview, with the pencil to edit). The views left out are not listed. With none chosen, the button is hidden. On a phone the menu never offers split mode.'); ?>"><i class="lucide lucide-help-circle"></i></span>
                <div class="home-card-icon"><i class="lucide lucide-list"></i></div>
                <div class="home-card-content">
                    <span class="home-card-title" id="markdown-view-cycle-title"><?php echo t_h('display.cards.markdown_view_cycle', [], 'View menu'); ?></span>
                    <div class="settings-inline-control settings-inline-checks" id="markdown-view-cycle-checks" role="group" aria-labelledby="markdown-view-cycle-title">
                        <label><input type="checkbox" value="live" checked><span><?php echo t_h('modals.markdown_default_view_mode.options.live', [], 'Live preview'); ?></span></label>
                        <label><input type="checkbox" value="rich" checked><span><?php echo t_h('modals.markdown_default_view_mode.options.rich', [], 'Rich text'); ?></span></label>
                        <label><input type="checkbox" value="split" checked><span><?php echo t_h('modals.markdown_default_view_mode.options.split_short', [], 'Split'); ?></span></label>
                    </div>
                </div>
            </div>

            <!-- Markdown Editor Font -->
            <div class="home-card settings-inline-card" id="markdown-font-card">
                <span class="setting-help" data-tooltip="<?php echo t_h('modals.markdown_font.description', [], 'Font used while editing a note. The rendered preview keeps the app font. Fonts use those installed on your device.'); ?>"><i class="lucide lucide-help-circle"></i></span>
                <div class="home-card-icon">
                    <i class="lucide lucide-file-code"></i>
                </div>
                <div class="home-card-content">
                    <label class="home-card-title" for="markdown-font-select"><?php echo t_h('display.cards.markdown_font', [], 'Markdown editor font'); ?></label>
                    <select id="markdown-font-select" class="settings-inline-control settings-inline-select" data-control="markdown-font-select">
                        <option value="inherit" style="font-family: 'Inter', sans-serif;"><?php echo t_h('modals.markdown_font.options.inherit', [], 'App font (default)'); ?></option>
                        <option value="monospace" style="font-family: monospace;"><?php echo t_h('modals.markdown_font.options.monospace', [], 'System monospace'); ?></option>
                        <option value="courier" style="font-family: 'Courier New', Courier, monospace;">Courier New</option>
                        <option value="consolas" style="font-family: Consolas, monospace;">Consolas</option>
                        <option value="menlo" style="font-family: Menlo, monospace;">Menlo</option>
                        <option value="monaco" style="font-family: Monaco, monospace;">Monaco</option>
                        <option value="jetbrains" style="font-family: 'JetBrains Mono', monospace;">JetBrains Mono</option>
                        <option value="cascadia" style="font-family: 'Cascadia Code', monospace;">Cascadia Code</option>
                        <option value="fira" style="font-family: 'Fira Code', monospace;">Fira Code</option>
                        <option value="sourcecodepro" style="font-family: 'Source Code Pro', monospace;">Source Code Pro</option>
                        <option value="ubuntumono" style="font-family: 'Ubuntu Mono', monospace;">Ubuntu Mono</option>
                        <?php if ($customFonts !== []): ?>
                        <optgroup label="<?php echo t_h('settings.cards.custom_fonts', [], 'Custom fonts'); ?>">
                            <?php foreach ($customFonts as $customFont): ?>
                            <option value="<?php echo htmlspecialchars($customFont['id'], ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars($customFont['name'], ENT_QUOTES, 'UTF-8'); ?></option>
                            <?php endforeach; ?>
                        </optgroup>
                        <?php endif; ?>
                    </select>
                </div>
            </div>

            <!-- Markdown Split Card View -->
            <div class="home-card" id="markdown-split-card-view-card">
                <span class="setting-help" data-tooltip="<?php echo t_h('settings.card_help.markdown_split_card_view', [], 'Display notes in a framed split view with editor and preview.'); ?>"><i class="lucide lucide-help-circle"></i></span>
                <div class="home-card-icon"><i class="lucide lucide-columns-2"></i></div>
                <div class="home-card-content">
                    <span class="home-card-title"><?php echo t_h('display.cards.markdown_split_card_view', [], 'Framed markdown'); ?></span>
                    <span id="markdown-split-card-view-status" class="setting-status disabled"><?php echo t_h('common.disabled'); ?></span>
                </div>
            </div>

            <!-- Markdown Split: preview on the left (discussion 1502) -->
            <div class="home-card" id="markdown-split-preview-left-card">
                <span class="setting-help" data-tooltip="<?php echo t_h('settings.card_help.markdown_split_preview_left', [], 'In split mode, show the preview on the left and the editor on the right.'); ?>"><i class="lucide lucide-help-circle"></i></span>
                <div class="home-card-icon"><i class="lucide lucide-flip-horizontal"></i></div>
                <div class="home-card-content">
                    <span class="home-card-title"><?php echo t_h('display.cards.markdown_split_preview_left', [], 'Preview on the left'); ?></span>
                    <span id="markdown-split-preview-left-status" class="setting-status disabled"><?php echo t_h('common.disabled'); ?></span>
                </div>
            </div>

            <!-- Line under the H1 and H2 headings (discussion 1589) -->
            <div class="home-card" id="markdown-heading-underline-card">
                <span class="setting-help" data-tooltip="<?php echo t_h('settings.card_help.markdown_heading_underline', [], 'Draw a line under the level 1 and level 2 headings of notes.'); ?>"><i class="lucide lucide-help-circle"></i></span>
                <div class="home-card-icon"><i class="lucide lucide-underline"></i></div>
                <div class="home-card-content">
                    <span class="home-card-title"><?php echo t_h('display.cards.markdown_heading_underline', [], 'Heading underline'); ?></span>
                    <span id="markdown-heading-underline-status" class="setting-status enabled"><?php echo t_h('common.enabled'); ?></span>
                </div>
            </div>

            <!-- Word wrap in the Markdown editor (discussion 1623) -->
            <div class="home-card" id="markdown-editor-wrap-card">
                <span class="setting-help" data-tooltip="<?php echo t_h('settings.card_help.markdown_editor_word_wrap', [], 'Wrap long lines in the markdown editor and the live preview instead of scrolling horizontally. The note itself is not changed. Rich text always wraps.'); ?>"><i class="lucide lucide-help-circle"></i></span>
                <div class="home-card-icon"><i class="lucide lucide-corner-down-left"></i></div>
                <div class="home-card-content">
                    <span class="home-card-title"><?php echo t_h('display.cards.markdown_editor_word_wrap', [], 'Editor word wrap'); ?></span>
                    <span id="markdown-editor-wrap-status" class="setting-status enabled"><?php echo t_h('common.enabled'); ?></span>
                </div>
            </div>

            <!-- Colored Markdown -->
            <div class="home-card" id="markdown-colored-card">
                <span class="setting-help" data-tooltip="<?php echo t_h('settings.card_help.markdown_colored', [], 'Color notes: pick a color for each heading level, inline code, code block background, quotes, table headers and separators.'); ?>"><i class="lucide lucide-help-circle"></i></span>
                <div class="home-card-icon"><i class="lucide lucide-palette"></i></div>
                <div class="home-card-content">
                    <span class="home-card-title"><?php echo t_h('display.cards.markdown_colored', [], 'Colored markdown'); ?></span>
                    <span id="markdown-colored-status" class="setting-status disabled"><?php echo t_h('common.disabled'); ?></span>
                </div>
            </div>

        </div>

        <!-- DIARY CATEGORY -->
        <h2 class="settings-category-title" id="diary"><?php echo t_h('settings.categories.diary', [], 'Diary'); ?></h2>
        <div class="home-grid" id="settings-diary-section-grid">

            <!-- Diary Entry Date Format -->
            <div class="home-card" id="diary-date-format-card">
                <span class="setting-help" data-tooltip="<?php echo t_h('settings.card_help.diary_date_format', [], 'Choose the date format used to title new diary entries.'); ?>"><i class="lucide lucide-help-circle"></i></span>
                <div class="home-card-icon"><i class="lucide lucide-calendar-alt"></i></div>
                <div class="home-card-content">
                    <span class="home-card-title"><?php echo t_h('display.cards.diary_date_format', [], 'Diary entry date format'); ?></span>
                    <span id="diary-date-format-badge" class="setting-status"><?php echo t_h('common.loading'); ?></span>
                </div>
            </div>

        </div>

        <?php if ($isAdmin): ?>
        <!-- ADMIN TOOLS CATEGORY: each group of cards is a panel of its own
             under its title (.settings-grouped, css/settings.css), rather than
             one panel ruled into parts. -->
        <h2 class="settings-category-title" id="admin-tools"><?php echo t_h('settings.categories.admin_tools', [], 'Admin Tools'); ?></h2>
        <div class="home-grid settings-grouped" id="admin-tools-grid">

            <div class="settings-group-title" data-group="users-access"><?php echo t_h('settings.groups.users_access', [], 'Users & access'); ?></div>
            <div class="settings-group">

                <!-- User Management (Admin only) -->
                <div class="home-card settings-card-clickable" id="users-admin-card" data-href="admin/users.php">
                    <span class="setting-help" data-tooltip="<?php echo t_h('settings.card_help.users_admin', [], 'Create, edit and manage user accounts.'); ?>"><i class="lucide lucide-help-circle"></i></span>
                    <div class="home-card-icon">
                        <i class="lucide lucide-users-cog"></i>
                    </div>
                    <div class="home-card-content">
                        <span class="home-card-title"><?php echo t_h('settings.cards.user_management', [], 'User Management'); ?></span>
                        <span class="setting-status enabled"><?php echo $users_count; ?></span>
                    </div>
                </div>

                <!-- OIDC Configuration -->
                <div class="home-card settings-card-clickable" id="oidc-config-card" data-href="admin/oidc.php">
                    <span class="setting-help" data-tooltip="<?php echo t_h('settings.card_help.oidc_config', [], 'Configure single sign-on with an OpenID Connect provider.'); ?>"><i class="lucide lucide-help-circle"></i></span>
                    <div class="home-card-icon">
                        <i class="lucide lucide-shield"></i>
                    </div>
                    <div class="home-card-content">
                        <span class="home-card-title"><?php echo t_h('settings.cards.oidc_config', [], 'OIDC / SSO'); ?></span>
                        <span class="setting-status <?php echo (defined('OIDC_ENABLED') && OIDC_ENABLED) ? 'enabled' : 'disabled'; ?>">
                            <?php echo (defined('OIDC_ENABLED') && OIDC_ENABLED) ? t_h('common.enabled', [], 'Enabled') : t_h('common.disabled', [], 'Disabled'); ?>
                        </span>
                    </div>
                </div>

                <!-- Require two-factor (instance-wide, see isTwoFactorRequiredByAdmin()) -->
                <div class="home-card" id="two-factor-required-card">
                    <span class="setting-help" data-tooltip="<?php echo t_h('settings.card_help.two_factor_required', [], 'Every account that signs in with a password must use two-factor authentication. An account without it sets it up at its next sign-in, and sessions opened without it end. Its account password stops working through the API: apps use an app password instead. SSO sign-ins are not concerned, the identity provider handles their second factor.'); ?>"><i class="lucide lucide-help-circle"></i></span>
                    <div class="home-card-icon">
                        <i class="lucide lucide-smartphone"></i>
                    </div>
                    <div class="home-card-content">
                        <span class="home-card-title"><?php echo t_h('settings.cards.two_factor_required', [], 'Require two-factor'); ?></span>
                        <span id="two-factor-required-status" class="setting-status"><?php echo t_h('common.loading'); ?></span>
                    </div>
                </div>

                <!-- How long a "Remember me" cookie lasts (instance-wide) -->
                <div class="home-card settings-inline-card settings-card-stacks" id="remember-me-days-card">
                    <span class="setting-help" data-tooltip="<?php echo t_h('settings.card_help.remember_me_days', [], 'How long ticking "Remember me" on the login page keeps someone signed in. It only applies to password sign-ins. An SSO sign-in lasts as long as the Session lifetime shown in Settings > About, which is set in the .env file. Changing a password, or signing a device out from Connected devices, signs it out right away, whatever the duration set here.'); ?>"><i class="lucide lucide-help-circle"></i></span>
                    <div class="home-card-icon"><i class="lucide lucide-clock"></i></div>
                    <div class="home-card-content">
                        <label class="home-card-title" for="remember-me-days-input"><?php echo t_h('settings.cards.remember_me_days', [], 'Remember me duration'); ?></label>
                        <input type="number" id="remember-me-days-input" class="settings-inline-control settings-inline-number" data-control="remember-me-days-input"
                               min="<?php echo POZNOTE_REMEMBER_ME_DAYS_MIN; ?>" max="<?php echo POZNOTE_REMEMBER_ME_DAYS_MAX; ?>" step="1" inputmode="numeric"
                               aria-describedby="remember-me-days-unit">
                        <span class="settings-inline-unit" id="remember-me-days-unit"><?php echo t_h('modals.remember_me_days.unit', [], 'days'); ?></span>
                    </div>
                </div>

                <!-- Open without login (instance-wide) -->
                <div class="home-card" id="login-disabled-card">
                    <span class="setting-help" data-tooltip="<?php echo t_h('settings.card_help.login_disabled', [], 'Choose the accounts that open without a password. The login page lists them under the password form, and anyone who reaches this instance can open them. When the only account of the instance is chosen, there is no login page at all. The API keeps asking for credentials.'); ?>"><i class="lucide lucide-help-circle"></i></span>
                    <div class="home-card-icon">
                        <i class="lucide lucide-lock-open"></i>
                    </div>
                    <div class="home-card-content">
                        <span class="home-card-title"><?php echo t_h('settings.cards.login_disabled', [], 'Open without login'); ?></span>
                        <span id="login-disabled-status" class="setting-status"><?php echo t_h('common.loading'); ?></span>
                    </div>
                </div>

                <!-- Tenant isolation (SaaS mode) -->
                <div class="home-card" id="tenant-isolation-card">
                    <span class="setting-help" data-tooltip="<?php echo t_h('settings.card_help.tenant_isolation', [], 'SaaS mode: choose which capabilities are blocked for non-admin users, such as discovering the other accounts of the instance or registering personal webhooks. Leave everything unchecked for a family or team instance.'); ?>"><i class="lucide lucide-help-circle"></i></span>
                    <div class="home-card-icon">
                        <i class="lucide lucide-shield"></i>
                    </div>
                    <div class="home-card-content">
                        <span class="home-card-title"><?php echo t_h('settings.cards.tenant_isolation', [], 'Tenant isolation'); ?></span>
                        <span id="tenant-isolation-status" class="setting-status"><?php echo t_h('common.loading'); ?></span>
                    </div>
                </div>
            </div>

            <div class="settings-group-title" data-group="integrations"><?php echo t_h('settings.groups.integrations', [], 'Integrations'); ?></div>
            <div class="settings-group">

                <!-- SMTP Configuration -->
                <div class="home-card settings-card-clickable" id="smtp-config-card" data-href="admin/smtp.php">
                    <span class="setting-help" data-tooltip="<?php echo t_h('settings.card_help.smtp_config', [], 'Configure the SMTP server used to send emails such as reminders.'); ?>"><i class="lucide lucide-help-circle"></i></span>
                    <div class="home-card-icon">
                        <i class="lucide lucide-mail"></i>
                    </div>
                    <div class="home-card-content">
                        <span class="home-card-title"><?php echo t_h('settings.cards.smtp_config', [], 'SMTP / Email'); ?></span>
                        <span class="setting-status <?php echo ($smtp_enabled && $smtp_configured) ? 'enabled' : 'disabled'; ?>">
                            <?php
                            if ($smtp_enabled && $smtp_configured) {
                                echo t_h('common.enabled', [], 'Enabled');
                            } elseif ($smtp_configured) {
                                echo t_h('common.disabled', [], 'Disabled');
                            } else {
                                echo t_h('smtp_admin.status.not_configured', [], 'Not configured');
                            }
                            ?>
                        </span>
                    </div>
                </div>

                <!-- Outgoing Webhooks -->
                <div class="home-card settings-card-clickable" id="webhooks-card" data-href="admin/webhooks.php">
                    <span class="setting-help" data-tooltip="<?php echo t_h('settings.card_help.webhooks', [], 'Send instance events to external services via webhooks.'); ?>"><i class="lucide lucide-help-circle"></i></span>
                    <div class="home-card-icon">
                        <i class="lucide lucide-webhook"></i>
                    </div>
                    <div class="home-card-content">
                        <span class="home-card-title"><?php echo t_h('settings.cards.webhooks', [], 'Admin Webhooks'); ?></span>
                        <span class="setting-status <?php echo $active_webhooks_count > 0 ? 'enabled' : 'disabled'; ?>">
                            <?php echo $active_webhooks_count > 0 ? $active_webhooks_count : t_h('webhooks_admin.status.none', [], 'None'); ?>
                        </span>
                    </div>
                </div>

                <!-- AI Assistant (instance-wide configuration) -->
                <div class="home-card settings-card-clickable" id="ai-assistant-card" data-href="ai_settings.php">
                    <span class="setting-help" data-tooltip="<?php echo t_h('settings.card_help.ai_assistant', [], 'Configure the AI assistant used to chat with your notes.'); ?>"><i class="lucide lucide-help-circle"></i></span>
                    <div class="home-card-icon">
                        <i class="lucide lucide-bot"></i>
                    </div>
                    <div class="home-card-content">
                        <span class="home-card-title"><?php echo t_h('settings.cards.ai_assistant', [], 'AI Assistant'); ?></span>
                        <?php
                        require_once __DIR__ . '/../ai_config.php';
                        // Three states, like the SMTP card: a switched-on assistant
                        // with no server or no model is not "disabled", it is
                        // waiting for the rest of its configuration.
                        $aiInstanceCard = poznoteAiInstanceConfig();
                        $aiInstanceCompleteCard = $aiInstanceCard['url'] !== '' && $aiInstanceCard['model'] !== '';
                        $aiChatEnabledCard = $aiInstanceCard['enabled'] && $aiInstanceCompleteCard;
                        ?>
                        <span class="setting-status <?php echo $aiChatEnabledCard ? 'enabled' : 'disabled'; ?>">
                            <?php
                            if ($aiChatEnabledCard) {
                                echo t_h('common.enabled', [], 'Enabled');
                            } elseif (!$aiInstanceCompleteCard) {
                                echo t_h('git_sync.config.not_configured', [], 'Not configured');
                            } else {
                                echo t_h('common.disabled', [], 'Disabled');
                            }
                            ?>
                        </span>
                    </div>
                </div>

                <!-- Transcription (instance-wide speech-to-text server) -->
                <div class="home-card settings-card-clickable" id="stt-card" data-href="stt_settings.php">
                    <span class="setting-help" data-tooltip="<?php echo t_h('settings.card_help.stt', [], 'Configure the speech-to-text server used to dictate notes and transcribe audio attachments.'); ?>"><i class="lucide lucide-help-circle"></i></span>
                    <div class="home-card-icon">
                        <i class="lucide lucide-mic"></i>
                    </div>
                    <div class="home-card-content">
                        <span class="home-card-title"><?php echo t_h('settings.cards.stt', [], 'Transcription'); ?></span>
                        <?php
                        require_once __DIR__ . '/../stt_config.php';
                        // Three states, like the AI Assistant card above: switched on
                        // with no server or no model is not "disabled", it is waiting
                        // for the rest of its configuration.
                        $sttInstanceCard = poznoteSttInstanceConfig();
                        $sttInstanceCompleteCard = $sttInstanceCard['url'] !== '' && $sttInstanceCard['model'] !== '';
                        $sttEnabledCard = $sttInstanceCard['enabled'] && $sttInstanceCompleteCard;
                        ?>
                        <span class="setting-status <?php echo $sttEnabledCard ? 'enabled' : 'disabled'; ?>">
                            <?php
                            if ($sttEnabledCard) {
                                echo t_h('common.enabled', [], 'Enabled');
                            } elseif (!$sttInstanceCompleteCard) {
                                echo t_h('git_sync.config.not_configured', [], 'Not configured');
                            } else {
                                echo t_h('common.disabled', [], 'Disabled');
                            }
                            ?>
                        </span>
                    </div>
                </div>

                <!-- Git Sync Global Toggle -->
                <div class="home-card" id="git-sync-enabled-card">
                    <span class="setting-help" data-tooltip="<?php echo t_h('settings.card_help.git_sync_enabled', [], 'Enable or disable Git synchronization on this instance.'); ?>"><i class="lucide lucide-help-circle"></i></span>
                    <div class="home-card-icon">
                        <i class="lucide lucide-git-branch"></i>
                    </div>
                    <div class="home-card-content">
                        <span class="home-card-title"><?php echo t_h('settings.cards.git_sync_toggle', [], 'Git Sync'); ?></span>
                        <span id="git-sync-enabled-status" class="setting-status"><?php echo t_h('common.loading'); ?></span>
                    </div>
                </div>

                <!-- Statistics API: read-only token for dashboards (js/statistics-token.js) -->
                <?php
                require_once __DIR__ . '/../InstanceStatistics.php';
                $statisticsTokenStatus = InstanceStatistics::tokenStatus();
                $statisticsTokenEnabled = $statisticsTokenStatus['enabled'] || $statisticsTokenStatus['public'];
                ?>
                <div class="home-card" id="statistics-token-card" role="button" tabindex="0">
                    <span class="setting-help" data-tooltip="<?php echo t_h('settings.card_help.statistics_api', [], 'Let a dashboard such as Homepage read the statistics of this instance (users, notes, storage, backups, updates) with a read-only token.'); ?>"><i class="lucide lucide-help-circle"></i></span>
                    <div class="home-card-icon">
                        <i class="lucide lucide-bar-chart"></i>
                    </div>
                    <div class="home-card-content">
                        <span class="home-card-title"><?php echo t_h('settings.cards.statistics_api', [], 'Statistics API'); ?></span>
                        <span id="statistics-token-status" class="setting-status <?php echo $statisticsTokenEnabled ? 'enabled' : 'disabled'; ?>"><?php
                            if ($statisticsTokenStatus['public']) {
                                echo t_h('statistics_api.status.public', [], 'Public');
                            } else {
                                echo $statisticsTokenEnabled ? t_h('common.enabled', [], 'Enabled') : t_h('common.disabled', [], 'Disabled');
                            }
                        ?></span>
                    </div>
                </div>

                <!-- Local network access for non-admin users (GHSA-mr2c-9992-59wx): what
                     the integrations of other accounts may reach -->
                <div class="home-card" id="outbound-hosts-card">
                    <span class="setting-help" data-tooltip="<?php echo t_h('settings.card_help.outbound_hosts', [], 'Non-admin users can only connect webhooks, Git Sync and their own AI, transcription or MCP servers to public internet hosts. List here the local hosts or networks they may use, such as an Ollama or n8n server. Administrators are not limited.'); ?>"><i class="lucide lucide-help-circle"></i></span>
                    <div class="home-card-icon">
                        <i class="lucide lucide-network"></i>
                    </div>
                    <div class="home-card-content">
                        <span class="home-card-title"><?php echo t_h('settings.cards.outbound_hosts', [], 'Local network access'); ?></span>
                        <span id="outbound-hosts-status" class="setting-status"><?php echo t_h('common.loading'); ?></span>
                    </div>
                </div>

                <!-- Which embed providers a note may frame (lib/embed-providers.php).
                     The card can only switch off what the version ships: no host can
                     be added here, see issue #1742 -->
                <div class="home-card" id="embeds-card">
                    <span class="setting-help" data-tooltip="<?php echo t_h('settings.card_help.embeds', [], 'Notes can embed content from these sites, such as a YouTube video or a GeoGebra applet. Switch off the ones your instance should never load. No other site can be framed, and no site can be added here.'); ?>"><i class="lucide lucide-help-circle"></i></span>
                    <div class="home-card-icon">
                        <i class="lucide lucide-app-window"></i>
                    </div>
                    <div class="home-card-content">
                        <span class="home-card-title"><?php echo t_h('settings.cards.embeds', [], 'Embeds'); ?></span>
                        <span id="embeds-status" class="setting-status"><?php echo t_h('common.loading'); ?></span>
                    </div>
                </div>
                <!-- How the MCP server protects its endpoint, as it reports it
                     (lib/mcp-server-status.php, GHSA-558f-96pv-cm68) -->
                <div class="home-card" id="mcp-server-card">
                    <span class="setting-help" data-tooltip="<?php echo t_h('settings.card_help.mcp_server', [], 'Shows how the MCP server used by AI assistants is protected, as it last reported it to this instance, and how to require a token.'); ?>"><i class="lucide lucide-help-circle"></i></span>
                    <div class="home-card-icon">
                        <i class="lucide lucide-bot"></i>
                    </div>
                    <div class="home-card-content">
                        <span class="home-card-title"><?php echo t_h('mcp_server.title', [], 'MCP server'); ?></span>
                        <span class="setting-status <?php echo htmlspecialchars($mcpServerBadgeClass, ENT_QUOTES); ?>"><?php echo htmlspecialchars($mcpServerBadgeLabel, ENT_QUOTES); ?></span>
                    </div>
                </div>
            </div>

            <div class="settings-group-title" data-group="storage-limits"><?php echo t_h('settings.groups.storage_limits', [], 'Storage & limits'); ?></div>
            <div class="settings-group">

                <!-- S3 Attachment Storage (instance-wide configuration) -->
                <div class="home-card settings-card-clickable" id="s3-storage-card" data-href="s3_settings.php">
                    <span class="setting-help" data-tooltip="<?php echo t_h('settings.card_help.s3_storage', [], 'Store note attachments in an S3-compatible object storage instead of the local disk.'); ?>"><i class="lucide lucide-help-circle"></i></span>
                    <div class="home-card-icon">
                        <i class="lucide lucide-cloud"></i>
                    </div>
                    <div class="home-card-content">
                        <span class="home-card-title"><?php echo t_h('settings.cards.s3_storage', [], 'S3 Attachments'); ?></span>
                        <?php
                        require_once __DIR__ . '/../storage/AttachmentStorage.php';
                        $s3StorageEnabledCard = AttachmentStorage::isEnabled();
                        ?>
                        <span class="setting-status <?php echo $s3StorageEnabledCard ? 'enabled' : 'disabled'; ?>">
                            <?php echo $s3StorageEnabledCard ? t_h('common.enabled', [], 'Enabled') : t_h('common.disabled', [], 'Disabled'); ?>
                        </span>
                    </div>
                </div>

                <!-- S3 Backups (instance-wide configuration) -->
                <div class="home-card settings-card-clickable" id="s3-backup-card" data-href="s3_backup_settings.php">
                    <span class="setting-help" data-tooltip="<?php echo t_h('settings.card_help.s3_backup', [], 'Upload complete backup archives to an S3-compatible bucket, manually or on a schedule.'); ?>"><i class="lucide lucide-help-circle"></i></span>
                    <div class="home-card-icon">
                        <i class="lucide lucide-archive"></i>
                    </div>
                    <div class="home-card-content">
                        <span class="home-card-title"><?php echo t_h('settings.cards.s3_backup', [], 'S3 Backups'); ?></span>
                        <?php
                        require_once __DIR__ . '/../S3BackupService.php';
                        $s3BackupEnabledCard = S3BackupService::isEnabled();
                        ?>
                        <span class="setting-status <?php echo $s3BackupEnabledCard ? 'enabled' : 'disabled'; ?>">
                            <?php echo $s3BackupEnabledCard ? t_h('common.enabled', [], 'Enabled') : t_h('common.disabled', [], 'Disabled'); ?>
                        </span>
                    </div>
                </div>

                <!-- Local scheduled backups (instance-wide configuration) -->
                <div class="home-card settings-card-clickable" id="local-backup-card" data-href="local_backup_settings.php">
                    <span class="setting-help" data-tooltip="<?php echo t_h('settings.card_help.local_backup', [], 'Save complete backup archives into a folder of the server, manually or on a schedule, and keep only the most recent ones.'); ?>"><i class="lucide lucide-help-circle"></i></span>
                    <div class="home-card-icon">
                        <i class="lucide lucide-hard-drive"></i>
                    </div>
                    <div class="home-card-content">
                        <span class="home-card-title"><?php echo t_h('settings.cards.local_backup', [], 'Server Backups'); ?></span>
                        <?php
                        require_once __DIR__ . '/../LocalBackupService.php';
                        $localBackupEnabledCard = LocalBackupService::getConfig()['auto_enabled'];
                        ?>
                        <span class="setting-status <?php echo $localBackupEnabledCard ? 'enabled' : 'disabled'; ?>">
                            <?php echo $localBackupEnabledCard ? t_h('common.enabled', [], 'Enabled') : t_h('common.disabled', [], 'Disabled'); ?>
                        </span>
                    </div>
                </div>

                <!-- Script and executable attachments (instance-wide) -->
                <div class="home-card" id="executable-attachments-card">
                    <span class="setting-help" data-tooltip="<?php echo t_h('settings.card_help.allow_executable_attachments', [], 'Allow scripts and executables (.sh, .ps1, .bat, .exe, .py, ...) to be attached to notes, for every account on this instance. Poznote never runs them, it only stores and serves them. File types a web server could execute, such as .php, stay blocked.'); ?>"><i class="lucide lucide-help-circle"></i></span>
                    <div class="home-card-icon">
                        <i class="lucide lucide-file-code"></i>
                    </div>
                    <div class="home-card-content">
                        <span class="home-card-title"><?php echo t_h('settings.cards.allow_executable_attachments', [], 'Script and executable attachments'); ?></span>
                        <span id="executable-attachments-status" class="setting-status"><?php echo t_h('common.loading'); ?></span>
                    </div>
                </div>

                <!-- Import Limits -->
                <div class="home-card" id="import-limits-card">
                    <span class="setting-help" data-tooltip="<?php echo t_h('settings.card_help.import_limits', [], 'Set the maximum number of files allowed per import.'); ?>"><i class="lucide lucide-help-circle"></i></span>
                    <div class="home-card-icon">
                        <i class="lucide lucide-upload"></i>
                    </div>
                    <div class="home-card-content">
                        <span class="home-card-title"><?php echo t_h('settings.cards.import_limits', [], 'Import Limits'); ?></span>
                        <div>
                            <span id="import-limits-individual-badge" class="setting-status" data-tooltip="<?php echo t_h('modals.import_limits.max_individual_files', [], 'Max individual files'); ?>"><?php echo t_h('common.loading'); ?></span>
                            <span id="import-limits-zip-badge" class="setting-status" data-tooltip="<?php echo t_h('modals.import_limits.max_zip_files', [], 'Max files in ZIP'); ?>"><?php echo t_h('common.loading'); ?></span>
                        </div>
                    </div>
                </div>

                <!-- Per-user quotas -->
                <div class="home-card" id="user-quotas-card">
                    <span class="setting-help" data-tooltip="<?php echo t_h('settings.card_help.user_quotas', [], 'Limit the number of notes and the storage available per user.'); ?>"><i class="lucide lucide-help-circle"></i></span>
                    <div class="home-card-icon">
                        <i class="lucide lucide-gauge"></i>
                    </div>
                    <div class="home-card-content">
                        <span class="home-card-title"><?php echo t_h('settings.cards.user_quotas', [], 'User quotas'); ?></span>
                        <div>
                            <?php
                            // The badge lists one value per quota the instance
                            // actually has; the data-* flags tell the script which
                            // optional pools are in play.
                            require_once __DIR__ . '/../storage/AttachmentStorage.php';
                            ?>
                            <?php // data-label-* name each value in the hover text, the
                                  // labels of the quotas dialog. ?>
                            <span id="user-quotas-badge" class="setting-status"
                                data-label-notes="<?php echo t_h('modals.user_quotas.max_notes', [], 'Max notes per user'); ?>"
                                data-label-storage="<?php echo t_h('modals.user_quotas.max_storage', [], 'Max local storage per user (MB)'); ?>"
                                data-label-storage-s3="<?php echo t_h('modals.user_quotas.max_storage_s3', [], 'Max S3 attachments storage per user (MB)'); ?>"
                                data-label-backups-s3="<?php echo t_h('modals.user_quotas.max_backups_s3', [], 'Max S3 backups storage per user (MB)'); ?>"
                                <?php echo AttachmentStorage::isEnabled() ? 'data-s3-attachments="1"' : ''; ?>
                                <?php echo poznoteS3BackupConfigured() ? 'data-s3-backups="1"' : ''; ?>><?php echo t_h('common.loading'); ?></span>
                        </div>
                    </div>
                </div>

                <!-- Storage Statistics -->
                <div class="home-card settings-card-clickable" id="storage-stats-card" data-href="admin/storage-stats.php">
                    <span class="setting-help" data-tooltip="<?php echo t_h('settings.card_help.storage_stats', [], 'See storage usage across all users of this instance.'); ?>"><i class="lucide lucide-help-circle"></i></span>
                    <div class="home-card-icon">
                        <i class="lucide lucide-pie-chart"></i>
                    </div>
                    <div class="home-card-content">
                        <span class="home-card-title"><?php echo t_h('settings.cards.storage_stats', [], 'Admin storage statistics'); ?></span>
                    </div>
                </div>
            </div>

            <div class="settings-group-title" data-group="appearance"><?php echo t_h('settings.groups.appearance', [], 'Appearance'); ?></div>
            <div class="settings-group">

                <!-- Logo: the instance logo (lib/branding.php), set from #customLogoModal.
                     While Poznote's logo is in place, #customLogoNoticeModal comes first
                     and says what the logo does for Poznote (discussion 1336),
                     js/custom-logo.js -->
                <div class="home-card" id="custom-logo-card" data-custom-logo="<?php echo poznoteHasCustomLogo() ? '1' : '0'; ?>">
                    <span class="setting-help" data-tooltip="<?php echo t_h('settings.card_help.custom_logo', [], 'Replace the Poznote logo with your own, for every user: in the browser tab, on the login page, in the icon rail and as the icon of the installed app.'); ?>"><i class="lucide lucide-help-circle"></i></span>
                    <div class="home-card-icon">
                        <i class="lucide lucide-image"></i>
                    </div>
                    <div class="home-card-content">
                        <span class="home-card-title"><?php echo t_h('settings.cards.custom_logo', [], 'Logo'); ?></span>
                        <span id="custom-logo-badge" class="setting-status <?php echo poznoteHasCustomLogo() ? 'enabled' : 'neutral'; ?>"
                              data-label-default="<?php echo t_h('settings.custom_logo.status_default', [], 'Poznote'); ?>"
                              data-label-custom="<?php echo t_h('settings.custom_logo.status_custom', [], 'Custom'); ?>"><?php echo poznoteHasCustomLogo()
                            ? t_h('settings.custom_logo.status_custom', [], 'Custom')
                            : t_h('settings.custom_logo.status_default', [], 'Poznote'); ?></span>
                    </div>
                </div>

                <!-- Custom CSS Path -->
                <div class="home-card" id="custom-css-card">
                    <span class="setting-help" data-tooltip="<?php echo t_h('settings.card_help.custom_css', [], 'Apply your own CSS to customize the appearance of Poznote.'); ?>"><i class="lucide lucide-help-circle"></i></span>
                    <div class="home-card-icon">
                        <i class="lucide lucide-palette"></i>
                    </div>
                    <div class="home-card-content">
                        <span class="home-card-title"><?php echo t_h('settings.cards.custom_css', [], 'Custom CSS path'); ?></span>
                        <span id="custom-css-badge" class="setting-status"><?php echo t_h('common.loading'); ?></span>
                    </div>
                </div>

                <!-- Custom fonts: the families offered in the two font lists -->
                <div class="home-card" id="custom-fonts-card">
                    <span class="setting-help" data-tooltip="<?php echo t_h('settings.card_help.custom_fonts', [], 'Upload font files to offer them to every user in the App font and Markdown editor font lists.'); ?>"><i class="lucide lucide-help-circle"></i></span>
                    <div class="home-card-icon">
                        <i class="lucide lucide-type"></i>
                    </div>
                    <div class="home-card-content">
                        <span class="home-card-title"><?php echo t_h('settings.cards.custom_fonts', [], 'Custom fonts'); ?></span>
                        <span id="custom-fonts-badge" class="setting-status"><?php echo t_h('common.loading'); ?></span>
                    </div>
                </div>

                <!-- Theme list: what the rail's theme button walks through -->
                <div class="home-card" id="theme-list-card">
                    <span class="setting-help" data-tooltip="<?php echo t_h('settings.card_help.theme_list', [], 'Choose which themes the theme button offers, and in which order.'); ?>"><i class="lucide lucide-help-circle"></i></span>
                    <div class="home-card-icon">
                        <i class="lucide lucide-sun-moon"></i>
                    </div>
                    <div class="home-card-content">
                        <span class="home-card-title"><?php echo t_h('settings.cards.theme_list', [], 'Theme list'); ?></span>
                        <span id="theme-list-badge" class="setting-status"><?php echo t_h('common.loading'); ?></span>
                    </div>
                </div>
            </div>

            <div class="settings-group-title" data-group="maintenance"><?php echo t_h('settings.groups.maintenance', [], 'Maintenance'); ?></div>
            <div class="settings-group">

                <!-- Disaster Recovery: one button, so a dialog (#disasterRecoveryModal)
                     rather than a page of its own -->
                <div class="home-card" id="disaster-recovery-card">
                    <span class="setting-help" data-tooltip="<?php echo t_h('settings.card_help.disaster_recovery', [], 'Restore the instance from a backup in case of data loss.'); ?>"><i class="lucide lucide-help-circle"></i></span>
                    <div class="home-card-icon">
                        <i class="lucide lucide-database"></i>
                    </div>
                    <div class="home-card-content">
                        <span class="home-card-title"><?php echo t_h('multiuser.admin.maintenance.title', [], 'Disaster Recovery'); ?></span>
                    </div>
                </div>

                <!-- Orphan Scanner: scan and clean up from a dialog (#orphanScannerModal) -->
                <div class="home-card" id="orphan-scanner-card">
                    <span class="setting-help" data-tooltip="<?php echo t_h('settings.card_help.orphan_scanner', [], 'Find and clean up attachment files that no longer belong to any note.'); ?>"><i class="lucide lucide-help-circle"></i></span>
                    <div class="home-card-icon">
                        <i class="lucide lucide-scan"></i>
                    </div>
                    <div class="home-card-content">
                        <span class="home-card-title"><?php echo t_h('settings.cards.orphan_scanner', [], 'Orphan attachments scanner'); ?></span>
                    </div>
                </div>

                <!-- 7.0 conversion: per account, the notes converted and the
                     backup folder it left, to delete (#pre7ConversionModal) -->
                <div class="home-card" id="pre7-conversion-card">
                    <span class="setting-help" data-tooltip="<?php echo t_h('settings.card_help.pre7_conversion', [], 'See, for each account, how many rich-text notes the update to 7.0 converted to Markdown, and delete the backup kept from before the conversion.'); ?>"><i class="lucide lucide-help-circle"></i></span>
                    <div class="home-card-icon">
                        <i class="lucide lucide-archive"></i>
                    </div>
                    <div class="home-card-content">
                        <span class="home-card-title"><?php echo t_h('settings.cards.pre7_conversion', [], 'Conversion to 7.0'); ?></span>
                    </div>
                </div>

                <!-- Activity Log -->
                <div class="home-card settings-card-clickable" id="activity-log-card" data-href="admin/activity-log.php">
                    <span class="setting-help" data-tooltip="<?php echo t_h('settings.card_help.activity_log', [], 'Review sensitive operations: account deletions, backups, restores, trash emptying and workspace deletions.'); ?>"><i class="lucide lucide-help-circle"></i></span>
                    <div class="home-card-icon">
                        <i class="lucide lucide-clipboard-list"></i>
                    </div>
                    <div class="home-card-content">
                        <span class="home-card-title"><?php echo t_h('settings.cards.activity_log', [], 'Activity log'); ?></span>
                    </div>
                </div>
            </div>
        </div>
        <?php endif; ?>

        <!-- ABOUT CATEGORY (grid id kept as -documentation- so saved collapse
             state and pinned cards survive the rename) -->
        <h2 class="settings-category-title" id="settings-documentation-section-title"><?php echo t_h('settings.categories.documentation', [], 'About'); ?><span class="update-badge update-badge-inline update-badge-hidden"></span></h2>
        <div class="home-grid" id="settings-documentation-section-grid">

            <!-- Version: the former "Check for Updates" card of the Actions
                 section, kept under its own id so saved pins and the
                 "Element visibility" entry keep working. Visible to every
                 user: the /system/updates endpoint is not admin-only. -->
            <div class="home-card" id="check-updates-card">
                <span class="setting-help" data-tooltip="<?php echo t_h('settings.card_help.check_updates', [], 'Check whether a newer version of Poznote is available.'); ?>"><i class="lucide lucide-help-circle"></i></span>
                <div class="home-card-icon">
                    <i class="lucide lucide-refresh-cw-alt"></i>
                    <span class="update-badge update-badge-hidden"></span>
                </div>
                <div class="home-card-content">
                    <span class="home-card-title"><?php echo t_h('settings.cards.version', [], 'Version'); ?></span>
                    <span class="setting-status enabled"><?php echo $app_version_display; ?></span>
                </div>
            </div>

            <?php if ($isAdmin): ?>
            <!-- Which releases light the dot up on the Settings entries -->
            <div class="home-card settings-inline-card settings-card-stacks" id="update-badge-level-card">
                <span class="setting-help" data-tooltip="<?php echo t_h('settings.card_help.update_badge_level', [], 'Choose which releases put the red dot on the Settings entries. Whatever you pick, the new version is still announced on this page, so nothing is hidden.'); ?>"><i class="lucide lucide-help-circle"></i></span>
                <div class="home-card-icon"><i class="lucide lucide-circle-dot"></i></div>
                <div class="home-card-content">
                    <label class="home-card-title" for="update-badge-level-select"><?php echo t_h('display.cards.update_badge_level', [], 'Update dot'); ?></label>
                    <select id="update-badge-level-select" class="settings-inline-control settings-inline-select" data-control="update-badge-level-select">
                        <option value="all"><?php echo t_h('modals.update_badge_level.options.all', [], 'Major, minor and patch releases'); ?></option>
                        <option value="minor"><?php echo t_h('modals.update_badge_level.options.minor', [], 'Major and minor releases only'); ?></option>
                    </select>
                </div>
            </div>

            <!-- How often the background check runs. A day is what Poznote
                 always did and stays the default; the list offers longer
                 intervals, and a value set through the API that is not in the
                 list is kept as an extra entry by js/settings-page.js. -->
            <div class="home-card settings-inline-card settings-card-stacks" id="update-check-interval-card">
                <span class="setting-help" data-tooltip="<?php echo t_h('settings.card_help.update_check_interval', [], 'How often Poznote checks in the background whether a newer version is available. The dot can only appear after a check, so a longer interval delays it. The Version card above still checks right away whenever you click it.'); ?>"><i class="lucide lucide-help-circle"></i></span>
                <div class="home-card-icon"><i class="lucide lucide-clock"></i></div>
                <div class="home-card-content">
                    <label class="home-card-title" for="update-check-interval-select"><?php echo t_h('display.cards.update_check_interval', [], 'Update check'); ?></label>
                    <select id="update-check-interval-select" class="settings-inline-control settings-inline-select" data-control="update-check-interval-select">
                        <option value="1"><?php echo t_h('modals.update_check_interval.options.1', [], 'Every day'); ?></option>
                        <option value="2"><?php echo t_h('modals.update_check_interval.options.2', [], 'Every 2 days'); ?></option>
                        <option value="3"><?php echo t_h('modals.update_check_interval.options.3', [], 'Every 3 days'); ?></option>
                        <option value="7"><?php echo t_h('modals.update_check_interval.options.7', [], 'Every 7 days'); ?></option>
                        <option value="14"><?php echo t_h('modals.update_check_interval.options.14', [], 'Every 14 days'); ?></option>
                        <option value="30"><?php echo t_h('modals.update_check_interval.options.30', [], 'Every 30 days'); ?></option>
                    </select>
                </div>
            </div>
            <?php endif; ?>

            <!-- "What's new" popup after an update (js/whats-new.js) -->
            <!-- settings-card-stacks: on a phone the Show button would leave
                 the title too little room, so the title keeps the first line
                 and the button and the badge go under it. -->
            <div class="home-card settings-card-stacks" id="whats-new-card">
                <span class="setting-help" data-tooltip="<?php echo t_h('settings.card_help.whats_new', [], 'After an update, show the release notes of the new version once when you open your notes.'); ?>"><i class="lucide lucide-help-circle"></i></span>
                <div class="home-card-icon"><i class="lucide lucide-star"></i></div>
                <div class="home-card-content">
                    <span class="home-card-title"><?php echo t_h('settings.cards.whats_new', [], "What's new after updates"); ?></span>
                    <!-- Shows the notes of the latest versions right away,
                         whatever this account has already seen. Inside a
                         toggle row, so its click must not reach the card. -->
                    <button type="button" class="settings-inline-control settings-inline-button" id="whats-new-show-btn"><?php echo t_h('settings.cards.whats_new_show_action', ['count' => POZNOTE_WHATS_NEW_MAX_RELEASES], 'Show the last {{count}}'); ?></button>
                    <span id="whats-new-status" class="setting-status enabled"><?php echo t_h('common.enabled'); ?></span>
                </div>
            </div>

            <!-- Every version's notes, on GitHub. The Show button of the card
                 above opens the notes of the latest ones in the app. -->
            <a href="https://github.com/timothepoznanski/poznote/releases" target="_blank" rel="noopener noreferrer" class="home-card" id="release-notes-card">
                <span class="setting-help" data-tooltip="<?php echo t_h('settings.card_help.release_notes', [], 'Open the notes of every Poznote release on GitHub.'); ?>"><i class="lucide lucide-help-circle"></i></span>
                <div class="home-card-icon"><i class="lucide lucide-sparkles"></i></div>
                <div class="home-card-content">
                    <span class="home-card-title"><?php echo t_h('settings.cards.release_notes', [], 'Release notes'); ?></span>
                </div>
            </a>

            <!-- GitHub discussions and Discord: links every user sees,
                 pointing to the Poznote project unless the global setting
                 says otherwise (see poznoteAboutLink()). -->
            <?php
            $aboutLinks = [];
            foreach (array_keys(poznoteAboutLinkDefaults()) as $aboutLinkKey) {
                $aboutLinks[$aboutLinkKey] = poznoteAboutLink($aboutLinkKey);
            }
            ?>

            <!-- GitHub documentation -->
            <a href="https://github.com/timothepoznanski/poznote" target="_blank" rel="noopener noreferrer" class="home-card" id="github-card">
                <span class="setting-help" data-tooltip="<?php echo t_h('settings.card_help.github', [], 'Open the Poznote source code on GitHub.'); ?>"><i class="lucide lucide-help-circle"></i></span>
                <div class="home-card-icon">
                    <i class="lucide lucide-github"></i>
                </div>
                <div class="home-card-content">
                    <span class="home-card-title"><?php echo t_h('settings.cards.documentation', [], 'Documentation GitHub'); ?></span>
                </div>
            </a>

            <a href="<?php echo htmlspecialchars($aboutLinks['discussions_url'], ENT_QUOTES); ?>" target="_blank" rel="noopener noreferrer" class="home-card" id="discussions-card">
                <span class="setting-help" data-tooltip="<?php echo t_h('settings.card_help.discussions', [], 'Ask a question or share an idea in the GitHub discussions.'); ?>"><i class="lucide lucide-help-circle"></i></span>
                <div class="home-card-icon">
                    <i class="lucide lucide-message-circle"></i>
                </div>
                <div class="home-card-content">
                    <span class="home-card-title"><?php echo t_h('settings.cards.discussions', [], 'GitHub discussions'); ?></span>
                </div>
            </a>

            <?php if ($isAdmin): ?>
            <!-- API REST -->
            <div class="home-card" id="api-rest-card" role="button" tabindex="0">
                <span class="setting-help" data-tooltip="<?php echo t_h('settings.card_help.api_rest', [], 'Show information about the Poznote REST API.'); ?>"><i class="lucide lucide-help-circle"></i></span>
                <div class="home-card-icon">
                    <i class="lucide lucide-code"></i>
                </div>
                <div class="home-card-content">
                    <span class="home-card-title"><?php echo t_h('settings.cards.api_rest', [], 'API REST'); ?></span>
                </div>
            </div>
            <?php endif; ?>

            <!-- Session lifetime: read only, it is set with POZNOTE_SESSION_LIFETIME_DAYS in .env -->
            <div class="home-card" id="session-lifetime-card">
                <span class="setting-help" data-tooltip="<?php echo t_h('settings.card_help.session_lifetime', [], 'How long a sign-in lasts without activity. Set with POZNOTE_SESSION_LIFETIME_DAYS in the .env file, so it is shown here but cannot be changed from this page. Signing in with "Remember me" lasts longer; signing in through SSO does not.'); ?>"><i class="lucide lucide-help-circle"></i></span>
                <div class="home-card-icon">
                    <i class="lucide lucide-clock"></i>
                </div>
                <div class="home-card-content">
                    <span class="home-card-title"><?php echo t_h('settings.cards.session_lifetime', [], 'Session lifetime'); ?></span>
                    <span class="setting-status enabled"><?php
                        echo $settingsSessionLifetimeDays === 1
                            ? t_h('sessions.lifetime.day_one', [], '1 day')
                            : t_h('sessions.lifetime.day_other', ['count' => $settingsSessionLifetimeDays], '{{count}} days');
                    ?></span>
                </div>
            </div>

            <!-- Poznote Website -->
            <a href="https://poznote.com" target="_blank" rel="noopener noreferrer" class="home-card" id="website-card">
                <span class="setting-help" data-tooltip="<?php echo t_h('settings.card_help.website', [], 'Open the official Poznote website.'); ?>"><i class="lucide lucide-help-circle"></i></span>
                <div class="home-card-icon">
                    <i class="lucide lucide-globe"></i>
                </div>
                <div class="home-card-content">
                    <span class="home-card-title"><?php echo t_h('settings.cards.website', [], 'Poznote Website'); ?></span>
                </div>
            </a>

            <!-- Tips -->
            <a href="https://poznote.com/tips.html" target="_blank" rel="noopener noreferrer" class="home-card" id="tips-card">
                <span class="setting-help" data-tooltip="<?php echo t_h('settings.card_help.tips', [], 'Discover tips and tricks to get the most out of Poznote.'); ?>"><i class="lucide lucide-help-circle"></i></span>
                <div class="home-card-icon">
                    <i class="lucide lucide-lightbulb"></i>
                </div>
                <div class="home-card-content">
                    <span class="home-card-title"><?php echo t_h('settings.cards.tips', [], 'Tips'); ?></span>
                </div>
            </a>

            <a href="<?php echo htmlspecialchars($aboutLinks['discord_url'], ENT_QUOTES); ?>" target="_blank" rel="noopener noreferrer" class="home-card" id="discord-card">
                <span class="setting-help" data-tooltip="<?php echo t_h('settings.card_help.discord', [], 'Join the Poznote community on Discord.'); ?>"><i class="lucide lucide-help-circle"></i></span>
                <div class="home-card-icon">
                    <i class="lucide pz-icon-discord"></i>
                </div>
                <div class="home-card-content">
                    <span class="home-card-title"><?php echo t_h('settings.cards.discord', [], 'Discord'); ?></span>
                </div>
            </a>

            <!-- Support -->
            <a href="https://ko-fi.com/timothepoznanski" target="_blank" rel="noopener noreferrer" class="home-card" id="support-card">
                <span class="setting-help" data-tooltip="<?php echo t_h('settings.card_help.support', [], 'Support the development of Poznote with a donation.'); ?>"><i class="lucide lucide-help-circle"></i></span>
                <div class="home-card-icon">
                    <i class="lucide lucide-heart"></i>
                </div>
                <div class="home-card-content">
                    <span class="home-card-title"><?php echo t_h('settings.cards.support', [], 'Support Poznote'); ?></span>
                </div>
            </a>

        </div>

        </div><!-- /.settings-content -->
        </div><!-- /.settings-layout -->

    </div>

    <!-- When the notes tree follows the open note (discussion 1865,
         sidebar_follow_note_cases, lib/tree-follow.php): one box per case -->
    <div id="treeFollowModal" class="modal modal-fit-window">
        <div class="modal-content">
            <h3><?php echo t_h('sidebar.follow_note', [], 'Follow the open note'); ?></h3>
            <div class="modal-body">
                <p><?php echo t_h('sidebar.follow_note_description', [], 'When a note is opened in one of the ways ticked below, the list opens its folders and scrolls to it. Folders opened this way are not kept open for the next time.'); ?></p>
                <div class="tree-follow-cases">
                    <?php
                    $treeFollowCaseLabels = [
                        'favorites' => ['Click in Favorites', 'A note clicked in the Favorites section of the list.'],
                        'recent' => ['Click in Recent notes', 'A note clicked in the Recent notes section of the list.'],
                        'links' => ['Link followed from a note', 'A link to a note, a folder or a diary entry.'],
                        'quick_open' => ['Quick switcher', 'A note or a folder picked with Ctrl+O.'],
                        'mobile_landing' => ['Note shown when the app opens, on a phone', 'The note behind the list when the app loads or when you switch workspace.'],
                        'other' => ['Any other way', 'A tab, Alt+Up/Down, Back and Forward, the note shown when the page loads.'],
                    ];
                    foreach (POZNOTE_TREE_FOLLOW_CASES as $treeFollowCase):
                        [$treeFollowLabel, $treeFollowHelp] = $treeFollowCaseLabels[$treeFollowCase];
                    ?>
                    <label class="tree-follow-case">
                        <input type="checkbox" data-tree-follow-case="<?php echo htmlspecialchars($treeFollowCase, ENT_QUOTES, 'UTF-8'); ?>">
                        <span class="tree-follow-case-text">
                            <span class="tree-follow-case-title"><?php echo t_h('sidebar.follow_note_cases.' . $treeFollowCase, [], $treeFollowLabel); ?></span>
                            <span class="tree-follow-case-help"><?php echo t_h('sidebar.follow_note_cases.' . $treeFollowCase . '_help', [], $treeFollowHelp); ?></span>
                        </span>
                    </label>
                    <?php endforeach; ?>
                </div>
            </div>
            <div class="modal-buttons">
                <button type="button" class="btn-cancel" data-action="close-modal" data-modal="treeFollowModal"><?php echo t_h('common.cancel'); ?></button>
                <button type="button" class="btn-primary" id="saveTreeFollowBtn"><?php echo t_h('common.save'); ?></button>
            </div>
        </div>
    </div>

    <?php if ($isAdmin): ?>
    <div id="apiRestModal" class="modal">
        <div class="modal-content">
            <h3><?php echo t_h('modals.api_rest.title', [], 'API REST'); ?></h3>
            <div class="modal-buttons" style="flex-wrap: nowrap; justify-content: space-between;">
                <button type="button" class="btn-primary" id="openGithubApiDocsBtn" style="flex: 1 1 0;"><?php echo t_h('modals.api_rest.github_option', [], 'GitHub'); ?></button>
                <button type="button" class="btn-primary" id="openSwaggerApiBtn" style="flex: 1 1 0;"><?php echo t_h('modals.api_rest.swagger_option', [], 'Swagger'); ?></button>
                <button type="button" class="btn-cancel" id="closeApiRestModalBtn" style="flex: 1 1 0;"><?php echo t_h('common.cancel'); ?></button>
            </div>
        </div>
    </div>

    <!-- Before the logo dialog, every time Poznote's logo is about to be
         replaced (discussion 1336): the logo is about the only thing that still
         says Poznote on someone else's screen.
         Change and the coffee button both lead on, a donation is never a condition;
         Cancel just closes it. -->
    <div id="customLogoNoticeModal" class="modal" role="dialog" aria-modal="true" aria-labelledby="customLogoNoticeTitle">
        <div class="modal-content">
            <h3 id="customLogoNoticeTitle"><?php echo t_h('modals.custom_logo_notice.title', [], 'A word before you change the logo'); ?></h3>
            <p><?php echo t_h('modals.custom_logo_notice.visibility', [], 'Poznote is free, with no ads and no store. It spreads when someone sees it on a screen and asks what it is. The logo is what answers.'); ?></p>
            <p><?php echo t_h('modals.custom_logo_notice.donation', [], 'You can of course replace it. If you do, a small donation is another way to help Poznote grow. Thank you ❤️, Tim'); ?></p>
            <div class="modal-buttons">
                <button type="button" class="btn-cancel" data-action="close-modal" data-modal="customLogoNoticeModal"><?php echo t_h('common.cancel', [], 'Cancel'); ?></button>
                <button type="button" class="custom-logo-continue" id="customLogoNoticeContinueBtn"><?php echo t_h('modals.custom_logo_notice.continue', [], 'Change'); ?></button>
                <button type="button" class="btn-primary" id="customLogoNoticeDonateBtn" data-url="https://ko-fi.com/timothepoznanski"><?php echo t_h('modals.custom_logo_notice.donate', [], 'Buy me a coffee and change'); ?></button>
            </div>
        </div>
    </div>

    <!-- The instance logo (lib/branding.php, api_branding.php). The image is
         drawn at 512 and 192 px in the browser, js/custom-logo.js. -->
    <div id="customLogoModal" class="modal" role="dialog" aria-modal="true" aria-labelledby="customLogoTitle">
        <div class="modal-content">
            <h3 id="customLogoTitle"><?php echo t_h('modals.custom_logo.title', [], 'Logo'); ?></h3>
            <p><?php echo t_h('modals.custom_logo.description', [], 'Choose an image, square if possible: it is fitted into a square and stored in your data volume. It replaces the logo for every user, in the browser tab, on the login page, in the icon rail and as the icon of the installed app.'); ?></p>
            <div class="custom-logo-preview">
                <?php echo poznoteLogoMark('custom-logo-preview-mark', t('modals.custom_logo.preview', [], 'Current logo')); ?>
                <button type="button" class="custom-logo-reset" id="customLogoResetBtn"<?php echo poznoteHasCustomLogo() ? '' : ' hidden'; ?>><?php echo t_h('modals.custom_logo.reset', [], 'Back to the Poznote logo'); ?></button>
            </div>
            <p class="custom-logo-hint"><?php echo t_h('modals.custom_logo.name_kept', [], 'The name stays Poznote under the icon of the installed app, and the login page says it is powered by Poznote. An app already installed may keep its former icon until it is installed again.'); ?></p>
            <input type="file" id="customLogoFileInput" accept="image/png,image/jpeg,image/webp,image/gif,image/svg+xml" hidden>
            <div class="modal-buttons">
                <button type="button" class="btn-cancel" data-action="close-modal" data-modal="customLogoModal"><?php echo t_h('common.close', [], 'Close'); ?></button>
                <button type="button" class="btn-primary" id="customLogoUploadBtn"><?php echo t_h('modals.custom_logo.upload', [], 'Choose an image'); ?></button>
            </div>
        </div>
    </div>

    <!-- Rebuild the master database (Disaster Recovery card): one button, so a
         dialog instead of a page of its own. POST /api/v1/admin/repair; the
         outcome replaces the description (initMaintenanceModals() in
         js/settings-page.js). -->
    <div id="disasterRecoveryModal" class="modal">
        <div class="modal-content">
            <h3><?php echo t_h('multiuser.admin.maintenance.title', [], 'Rebuild Master Database'); ?></h3>
            <p><?php echo t_h('multiuser.admin.maintenance.description', [], 'The main database (master.db) stores user information, their public links, and Poznote\'s global settings. If this file is lost or corrupted, or if some public links stop working after a restore, this tool scans your \'data/users\' folders to automatically re-register accounts, recover their real names from their personal databases, and restore all public sharing links.'); ?></p>
            <p id="disasterRecoveryResult" class="maintenance-result" hidden></p>
            <div class="modal-buttons">
                <button type="button" class="btn-cancel" data-action="close-modal" data-modal="disasterRecoveryModal"><?php echo t_h('common.close', [], 'Close'); ?></button>
                <button type="button" class="btn-primary" id="disasterRecoveryRunBtn"><?php echo t_h('multiuser.admin.maintenance.repair_registry', [], 'Rebuild'); ?></button>
            </div>
        </div>
    </div>

    <!-- Open without login: the accounts opened without a password
         (lib/auto-login.php). Saved as login_disabled_user_ids by
         js/settings-page.js; ticking nobody turns the option off. -->
    <div id="loginDisabledModal" class="modal">
        <div class="modal-content">
            <h3><?php echo t_h('settings.cards.login_disabled', [], 'Open without login'); ?></h3>
            <p><?php echo t_h('modals.login_disabled.description', [], 'Ticked accounts open without a password, from a list on the login page. The others keep their password. If the only account of this instance is ticked, there is no login page at all.'); ?></p>
            <div class="login-disabled-accounts">
                <?php foreach (getAllUserProfiles() as $loginDisabledProfile): ?>
                <label class="login-disabled-account">
                    <input type="checkbox" data-login-disabled-account="<?php echo (int)$loginDisabledProfile['id']; ?>">
                    <span class="login-disabled-account-name"><?php echo htmlspecialchars((string)$loginDisabledProfile['username'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?></span>
                    <?php if (!empty($loginDisabledProfile['is_admin'])): ?>
                    <span class="login-disabled-account-badge"><?php echo t_h('ai_settings.users_admin', [], 'Administrator'); ?></span>
                    <?php endif; ?>
                </label>
                <?php endforeach; ?>
            </div>
            <p class="login-disabled-warning"><?php echo t_h('modals.login_disabled.warning', [], 'Anyone who can reach this instance can open these accounts, with no password and no two-factor code. Only tick accounts if the instance cannot be reached from the internet, or if a reverse proxy in front of it handles authentication. A ticked administrator account gives administrator rights to anyone.'); ?></p>
            <div class="modal-buttons">
                <button type="button" class="btn-cancel" data-action="close-modal" data-modal="loginDisabledModal"><?php echo t_h('common.cancel'); ?></button>
                <button type="button" class="btn-primary" id="saveLoginDisabledBtn"><?php echo t_h('common.save'); ?></button>
            </div>
        </div>
    </div>

    <!-- Orphan attachments scanner: scan, then delete what was found, from a
         dialog. GET / DELETE /api/v1/admin/orphan-attachments. -->
    <div id="orphanScannerModal" class="modal">
        <div class="modal-content">
            <h3><?php echo t_h('admin_tools.orphan_scanner.title', [], 'Orphan attachments scanner'); ?></h3>
            <p><?php echo t_h('admin_tools.orphan_scanner.description', [], 'This tool scans your attachment folders and identifies files that are no longer referenced in any of your notes.'); ?></p>
            <div id="orphanScannerResults" class="orphan-scanner-results" hidden>
                <table class="orphan-scanner-table">
                    <thead>
                        <tr>
                            <th><?php echo t_h('admin_tools.orphan_scanner.table_user_id_short', [], 'User'); ?></th>
                            <th><?php echo t_h('admin_tools.orphan_scanner.table_total_files', [], 'Total Files'); ?></th>
                            <th><?php echo t_h('admin_tools.orphan_scanner.table_orphans_found_short', [], 'Orphans'); ?></th>
                            <th><?php echo t_h('admin_tools.orphan_scanner.table_details', [], 'Files'); ?></th>
                        </tr>
                    </thead>
                    <tbody></tbody>
                </table>
            </div>
            <p id="orphanScannerStatus" class="maintenance-result" hidden></p>
            <div class="modal-buttons">
                <button type="button" class="btn-cancel" data-action="close-modal" data-modal="orphanScannerModal"><?php echo t_h('common.close', [], 'Close'); ?></button>
                <button type="button" class="btn-danger" id="orphanScannerDeleteBtn" hidden><?php echo t_h('admin_tools.orphan_scanner.delete_button', [], 'Delete orphans'); ?></button>
                <button type="button" class="btn-primary" id="orphanScannerScanBtn"><?php echo t_h('admin_tools.orphan_scanner.scan_button', [], 'Scan for orphans'); ?></button>
            </div>
        </div>
    </div>

    <!-- Conversion to 7.0: per account, the notes converted and the
         pre-7.0-html folder (backup before the conversion, original HTML of
         each note). Scanned on opening; GET / DELETE
         /api/v1/admin/pre7-conversion. -->
    <div id="pre7ConversionModal" class="modal">
        <div class="modal-content">
            <h3><?php echo t_h('admin_tools.pre7_conversion.title', [], 'Conversion to 7.0'); ?></h3>
            <p><?php echo t_h('admin_tools.pre7_conversion.description', [], 'Poznote 7.0 converted rich-text notes to Markdown and kept a copy of each account from before. Once you have checked the result, you can delete it to free disk space.'); ?></p>
            <dl class="pre7-conversion-where">
                <dt><?php echo t_h('admin_tools.pre7_conversion.where_folder', [], 'Folder'); ?></dt>
                <dd><code>data/users/&lt;id&gt;/pre-7.0-html/</code> <span><?php echo t_h('admin_tools.pre7_conversion.where_folder_hint', [], 'in the data folder of the installation'); ?></span></dd>
                <dt><?php echo t_h('admin_tools.pre7_conversion.where_backup', [], 'Backup'); ?></dt>
                <dd><code>poznote_backup_before_7.0.zip</code> <span><?php echo t_h('admin_tools.pre7_conversion.where_zip', [], 'the whole account before the conversion, can be restored into Poznote 6'); ?></span></dd>
                <dt><?php echo t_h('admin_tools.pre7_conversion.where_originals', [], 'Original notes'); ?></dt>
                <dd><code>&lt;id&gt;.html</code> <span><?php echo t_h('admin_tools.pre7_conversion.where_html', [], 'the HTML of each converted note'); ?></span></dd>
                <dt><?php echo t_h('admin_tools.pre7_conversion.where_report', [], 'Report'); ?></dt>
                <dd><code>report.json</code> <span><?php echo t_h('admin_tools.pre7_conversion.where_report_text', [], 'what Markdown could not keep, note by note'); ?></span></dd>
            </dl>
            <div id="pre7ConversionResults" class="orphan-scanner-results" hidden>
                <table class="orphan-scanner-table pre7-conversion-table">
                    <thead>
                        <tr>
                            <th><?php echo t_h('admin_tools.orphan_scanner.table_user_id_short', [], 'User'); ?></th>
                            <th><?php echo t_h('admin_tools.pre7_conversion.table_converted', [], 'Converted notes'); ?></th>
                            <th><?php echo t_h('admin_tools.pre7_conversion.table_backup', [], 'Backup before 7.0'); ?></th>
                            <th><?php echo t_h('admin_tools.pre7_conversion.table_folder', [], 'Folder'); ?></th>
                            <th></th>
                        </tr>
                    </thead>
                    <tbody></tbody>
                </table>
            </div>
            <p id="pre7ConversionStatus" class="maintenance-result" hidden></p>
            <div class="modal-buttons">
                <button type="button" class="btn-cancel" data-action="close-modal" data-modal="pre7ConversionModal"><?php echo t_h('common.close', [], 'Close'); ?></button>
                <button type="button" class="btn-danger" id="pre7ConversionDeleteAllBtn" hidden><?php echo t_h('admin_tools.pre7_conversion.delete_all', [], 'Delete all backups'); ?></button>
            </div>
        </div>
    </div>
    <?php endif; ?>

    <?php
    // Contextual UI Customization: floating button at the bottom-right + docked
    // column listing the hideable elements of this page (the settings cards and
    // the icon rail), see ui_customization_panel.php. The card above opens the
    // same checklist in a modal, with the instance-wide column for admins.
    $uiCustomizationPanelPage = 'settings';
    include __DIR__ . '/../ui_customization_panel.php';
    ?>

    <?php include __DIR__ . '/../modals.php'; ?>
    <?php poznoteRenderWorkspaceInfoModal(); ?>
    <?php poznoteRenderWorkspaceDiaryTemplateModal(); ?>
    <script type="application/json" id="page-config-data"><?php
        echo json_encode($settingsPageConfig, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP);
    ?></script>
    <script src="<?php echo poznoteAsset('js/request-errors.js'); ?>"></script>
    <script src="<?php echo poznoteAsset('js/modal-alerts.js'); ?>"></script>
    <script src="<?php echo poznoteAsset('js/icon-sidebar-toggle.js'); ?>"></script>
    <script src="js/theme-manager.js?v=<?php echo $cache_v; ?>"></script>
    <script src="js/globals.js?v=<?php echo $cache_v; ?>"></script>
    <script src="<?php echo poznoteAsset('js/ui.js'); ?>"></script>
    <script src="<?php echo poznoteAsset('js/utils-note-create.js'); ?>"></script>
    <script src="<?php echo poznoteAsset('js/utils-folders.js'); ?>"></script>
    <script src="<?php echo poznoteAsset('js/utils-updates.js'); ?>"></script>
    <script src="<?php echo poznoteAsset('js/utils-move-folder.js'); ?>"></script>
    <script src="<?php echo poznoteAsset('js/utils-folder-tree.js'); ?>"></script>
    <script src="<?php echo poznoteAsset('js/utils-move-note.js'); ?>"></script>
    <script src="<?php echo poznoteAsset('js/utils-export-create.js'); ?>"></script>
    <script src="<?php echo poznoteAsset('js/utils-menus.js'); ?>"></script>
    <script src="<?php echo poznoteAsset('js/utils-note-rename.js'); ?>"></script>
    <script src="<?php echo poznoteAsset('js/utils-kanban.js'); ?>"></script>
    <script src="<?php echo poznoteAsset('js/font-size-settings.js'); ?>"></script>
    <script src="<?php echo poznoteAsset('js/background-settings.js'); ?>"></script>
    <script src="<?php echo poznoteAsset('js/copy-code-on-focus.js'); ?>"></script>
    <script src="<?php echo poznoteAsset('js/modals-events.js'); ?>"></script>
    <!-- The Workspaces section (workspaces_section.php): its menus, its
         dialogs and the creation dialog -->
    <script src="<?php echo poznoteAsset('js/navigation.js'); ?>"></script>
    <script src="<?php echo poznoteAsset('js/workspaces-core.js'); ?>"></script>
    <script src="<?php echo poznoteAsset('js/workspaces-create.js'); ?>"></script>
    <script src="<?php echo poznoteAsset('js/workspaces-share.js'); ?>"></script>
    <script src="<?php echo poznoteAsset('js/workspaces-actions.js'); ?>"></script>
    <script src="<?php echo poznoteAsset('js/workspaces-page.js'); ?>"></script>
    <script src="<?php echo poznoteAsset('js/workspace-background.js'); ?>"></script>
    <script<?php echo poznoteScriptNonceAttribute(); ?>>
    // Factory palette, used by the "Reset to defaults" action in the editor.
    window.NOTE_COLOR_DEFAULT_PALETTE = <?php echo json_encode(getDefaultNoteColorPalette(), JSON_UNESCAPED_UNICODE); ?>;
    // id => localized name, and id => every shipped name for that color, so the
    // editor can translate built-in entries the user never renamed.
    window.NOTE_COLOR_LOCALIZED_NAMES = <?php echo json_encode(getLocalizedNoteColorNames(), JSON_UNESCAPED_UNICODE); ?>;
    window.NOTE_COLOR_KNOWN_NAMES = <?php echo json_encode(getKnownNoteColorNames(), JSON_UNESCAPED_UNICODE); ?>;
    </script>
    <script src="<?php echo poznoteAsset('js/offline-store.js'); ?>"></script>
    <script src="<?php echo poznoteAsset('js/settings-icon-select.js'); ?>"></script>
    <script src="js/settings-page.js?v=<?php echo $cache_v; ?>&m=<?php echo @filemtime('js/settings-page.js') ?: time(); ?>"></script>
    <script src="<?php echo poznoteAsset('js/ui-customization.js'); ?>"></script>
    <!-- Contextual UI Customization panel (see ui_customization_panel.php);
         js/panel-back.js lets the device Back button close it on a phone. -->
    <script src="<?php echo poznoteAsset('js/panel-back.js'); ?>"></script>
    <script src="<?php echo poznoteAsset('js/ui-customization-panel.js'); ?>"></script>
    <script src="<?php echo poznoteAsset('js/hide-element-menu.js'); ?>"></script>
    <script src="js/change-password.js?v=<?php echo $cache_v; ?>&m=<?php echo @filemtime('js/change-password.js') ?: time(); ?>"></script>
    <script src="js/two-factor.js?v=<?php echo $cache_v; ?>&m=<?php echo @filemtime('js/two-factor.js') ?: time(); ?>"></script>
    <script src="js/app-passwords.js?v=<?php echo $cache_v; ?>&m=<?php echo @filemtime('js/app-passwords.js') ?: time(); ?>"></script>
    <script src="js/user-sessions.js?v=<?php echo $cache_v; ?>&m=<?php echo @filemtime('js/user-sessions.js') ?: time(); ?>"></script>
    <script src="js/connected-apps.js?v=<?php echo $cache_v; ?>&m=<?php echo @filemtime('js/connected-apps.js') ?: time(); ?>"></script>
    <?php if ($isAdmin): ?>
    <script src="js/statistics-token.js?v=<?php echo $cache_v; ?>&m=<?php echo @filemtime('js/statistics-token.js') ?: time(); ?>"></script>
    <script src="<?php echo poznoteAsset('js/custom-logo.js'); ?>"></script>
    <?php endif; ?>
    <!-- js/profile.js (My Profile card and modal) is loaded by icon_sidebar.php,
         which every page carrying the rail includes. -->
    <script src="js/delete-account.js?v=<?php echo $cache_v; ?>&m=<?php echo @filemtime('js/delete-account.js') ?: time(); ?>"></script>
    <!-- "What's new" popup, reopened by the Release notes card of the About
         section. Same markup and same script as index.php. -->
    <?php include __DIR__ . '/../modals/whats_new_modal.php'; ?>
    <?php if ($isAdmin) { include __DIR__ . '/../modals/mcp_server_modal.php'; } ?>
    <script src="<?php echo poznoteAsset('js/whats-new.js'); ?>"></script>
</body>
</html>
