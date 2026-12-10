<?php
/**
 * "MCP server" window of Settings > Admin Tools (GHSA-558f-96pv-cm68): how
 * the MCP server says its endpoint is protected (lib/mcp-server-status.php),
 * what that means, and how to require a token.
 *
 * Included by settings.php for administrators, which sets $mcpServerView
 * ('never', 'none', 'none-loopback', 'token' or 'per-caller'),
 * $mcpServerStale and $mcpServerReportedAt (a timestamp or null).
 */

// Defaults keep the window readable if it is ever included without them.
$mcpServerView = $mcpServerView ?? 'never';
$mcpServerStale = $mcpServerStale ?? false;
$mcpServerReportedAt = $mcpServerReportedAt ?? null;
$mcpServerBadgeClass = $mcpServerBadgeClass ?? '';
$mcpServerBadgeLabel = $mcpServerBadgeLabel ?? '';

$mcpServerReportedLabel = $mcpServerReportedAt ? formatDateTime($mcpServerReportedAt) : '';
$mcpServerOpen = in_array($mcpServerView, ['none', 'none-loopback'], true);
// The token section of the documentation while the endpoint is open, its
// security section otherwise.
$mcpServerDocsUrl = 'https://github.com/timothepoznanski/poznote/blob/main/docs/MCP-SERVER.md'
    . ($mcpServerOpen ? '#inbound-authentication-token' : '#security');
?>
<div id="mcpServerModal" class="modal" role="dialog" aria-modal="true" aria-labelledby="mcpServerModalTitle">
    <div class="modal-content mcp-server-content">
        <h3 id="mcpServerModalTitle"><?php echo t_h('mcp_server.title', [], 'MCP server'); ?></h3>

        <!-- The text scrolls between the title and the Close button, so the
             window never grows past the screen -->
        <div class="mcp-server-body">

        <div class="mcp-server-status-row">
            <span class="setting-status <?php echo htmlspecialchars($mcpServerBadgeClass, ENT_QUOTES); ?>"><?php echo htmlspecialchars($mcpServerBadgeLabel, ENT_QUOTES); ?></span>
            <?php if ($mcpServerReportedLabel !== ''): ?>
            <span class="mcp-server-reported"><?php echo t_h('mcp_server.last_report', ['date' => $mcpServerReportedLabel], 'Last report: {{date}}'); ?></span>
            <?php endif; ?>
        </div>

        <p>
            <?php echo t_h('mcp_server.intro', [], 'The MCP server lets AI assistants such as Claude, ChatGPT or VS Code Copilot read and change notes.'); ?>
            <?php if ($mcpServerView !== 'per-caller'): // with per-caller sign-in, a client only reaches its own account ?>
            <?php echo t_h('mcp_server.intro_reach', [], 'It can act on every account of this instance, so anyone who can use it has the same reach as an administrator.'); ?>
            <?php endif; ?>
        </p>

        <?php if ($mcpServerStale): ?>
        <p class="mcp-server-note"><?php echo t_h('mcp_server.stale', [], 'It has not reported for more than a day, so it may have been stopped or set up differently. What follows is what it last reported.'); ?></p>
        <?php endif; ?>

        <?php if ($mcpServerView === 'never'): ?>
        <p><?php echo t_h('mcp_server.never', [], 'No MCP server has reported to this instance. If you do not use one, there is nothing to do. A running MCP server reports here a few seconds after it starts; one from an older Poznote version does not report.'); ?></p>

        <?php elseif ($mcpServerView === 'none'): ?>
        <h4 class="mcp-server-heading"><?php echo t_h('mcp_server.situation', [], 'Current situation'); ?></h4>
        <p><?php echo t_h('mcp_server.none.accepts', [], 'It accepts every connection without asking for a token.'); ?></p>
        <p class="mcp-server-callout"><?php echo t_h('mcp_server.none.default', [], 'By default this is safe. With the default docker-compose.yml, its port only listens on this server (127.0.0.1), so other computers cannot reach it, only the programs and users of this server and the other containers on the same Docker network.'); ?></p>
        <p><?php echo t_h('mcp_server.none.ok', [], 'If you are the only one using this server and you have not opened the port wider, there is nothing to do.'); ?></p>
        <p><?php echo t_h('mcp_server.none.risk', [], 'Require a token if other people or services use this server, or as soon as the port can be reached from elsewhere, for example when it is published on all network interfaces, placed behind a reverse proxy or reached through a tunnel.'); ?></p>

        <?php elseif ($mcpServerView === 'none-loopback'): ?>
        <h4 class="mcp-server-heading"><?php echo t_h('mcp_server.situation', [], 'Current situation'); ?></h4>
        <p class="mcp-server-callout"><?php echo t_h('mcp_server.loopback.accepts', [], 'It accepts every connection without asking for a token, but it only listens on this machine (127.0.0.1), so other computers cannot reach it. Programs and users on this machine can.'); ?></p>

        <?php elseif ($mcpServerView === 'token'): ?>
        <h4 class="mcp-server-heading"><?php echo t_h('mcp_server.situation', [], 'Current situation'); ?></h4>
        <p><?php echo t_h('mcp_server.token.accepts', [], 'AI assistants must send the token set in POZNOTE_MCP_AUTH_TOKEN. Connections without it are refused.'); ?></p>
        <p><?php echo t_h('mcp_server.token.keep_private', [], 'Whoever has this token can act on every account. Keep it private, and replace it if it leaks.'); ?></p>
        <p><?php echo t_h('mcp_server.token.per_account', [], 'To give each person access to their own account only, use sign-in from chat apps or per-caller authentication, described in the documentation.'); ?></p>

        <?php elseif ($mcpServerView === 'per-caller'): ?>
        <h4 class="mcp-server-heading"><?php echo t_h('mcp_server.situation', [], 'Current situation'); ?></h4>
        <p><?php echo t_h('mcp_server.per_caller.accepts', [], 'Each AI assistant signs in with its own account and only reaches the notes of that account, at the access level it was given.'); ?></p>
        <?php endif; ?>

        <?php if ($mcpServerOpen): ?>
        <h4 class="mcp-server-heading"><?php echo t_h('mcp_server.steps.title', [], 'Require a token'); ?></h4>
        <ol class="mcp-server-steps">
            <li>
                <span><?php echo t_h('mcp_server.steps.generate', [], 'Generate a long random value, for example with this command:'); ?></span>
                <code>openssl rand -hex 32</code>
            </li>
            <li>
                <span><?php echo t_h('mcp_server.steps.env', [], 'Add it to the .env file:'); ?></span>
                <code>POZNOTE_MCP_AUTH_TOKEN=&lt;value&gt;</code>
            </li>
            <li>
                <span><?php echo t_h('mcp_server.steps.restart', [], 'Restart the MCP server:'); ?></span>
                <code>docker compose up -d --force-recreate mcp-server</code>
            </li>
            <li>
                <span><?php echo t_h('mcp_server.steps.client', [], 'In each AI assistant, add this header to the settings of the Poznote MCP server:'); ?></span>
                <code>Authorization: Bearer &lt;value&gt;</code>
            </li>
        </ol>
        <p><?php echo t_h('mcp_server.steps.after', [], 'From then on, an assistant that does not send the token is refused. Reload this page after the restart to see the new status.'); ?></p>
        <?php endif; ?>

        <?php if ($mcpServerView !== 'never'): ?>
        <p class="mcp-server-docs"><a href="<?php echo htmlspecialchars($mcpServerDocsUrl, ENT_QUOTES); ?>" target="_blank" rel="noopener noreferrer"><?php echo t_h('mcp_server.docs', [], 'MCP server documentation'); ?></a></p>
        <?php endif; ?>

        </div>

        <div class="modal-buttons">
            <button type="button" class="btn-cancel" data-action="close-modal" data-modal="mcpServerModal"><?php echo t_h('common.close'); ?></button>
        </div>
    </div>
</div>
