<?php
/**
 * How the MCP server protects its endpoint, as it reports it (GHSA-558f-96pv-cm68).
 *
 * The MCP server sends X-Poznote-MCP-Auth on its calls to the API (and once at
 * startup, then every few hours, so an idle one reports too). Poznote reads it
 * only from a request that carries the service token, which only that server
 * holds, keeps the last report in the global setting below, and shows it to
 * administrators in Settings > Admin Tools > MCP server. Without this, an
 * endpoint left open was only visible in the MCP container's startup log.
 *
 * The report is information, never a decision: nothing in Poznote allows or
 * refuses anything on it.
 */

const POZNOTE_MCP_STATUS_SETTING = 'mcp_server_status';

/** The values the MCP server sends (client.INBOUND_AUTH_MODES on its side). */
const POZNOTE_MCP_AUTH_MODES = ['none', 'none-loopback', 'token', 'per-caller'];

/** A report older than this is shown as stale (the server reports every 6 h). */
const POZNOTE_MCP_STATUS_FRESH_SECONDS = 86400;

/** Same mode reported again: the stored time is refreshed at most this often. */
const POZNOTE_MCP_STATUS_WRITE_INTERVAL = 600;

/** The header value as a known mode, or null for anything else. */
function poznoteNormalizeMcpAuthMode($value): ?string
{
    if (!is_string($value)) {
        return null;
    }
    $mode = strtolower(trim($value));
    return in_array($mode, POZNOTE_MCP_AUTH_MODES, true) ? $mode : null;
}

/**
 * The stored report as ['mode' => string, 'at' => int], or null when there is
 * none or it cannot be read.
 */
function poznoteDecodeMcpServerStatus($raw): ?array
{
    if (!is_string($raw) || $raw === '') {
        return null;
    }
    $data = json_decode($raw, true);
    if (!is_array($data)) {
        return null;
    }
    $mode = poznoteNormalizeMcpAuthMode($data['mode'] ?? null);
    $at = $data['at'] ?? null;
    if ($mode === null || !is_int($at) || $at <= 0) {
        return null;
    }
    return ['mode' => $mode, 'at' => $at];
}

/**
 * Whether a report needs writing: a new mode always does, the same mode only
 * once the stored time is old enough, so a busy MCP server does not write to
 * master.db on every call.
 */
function poznoteMcpStatusNeedsWrite(?array $stored, string $mode, int $now): bool
{
    if ($stored === null || $stored['mode'] !== $mode) {
        return true;
    }
    return ($now - $stored['at']) >= POZNOTE_MCP_STATUS_WRITE_INTERVAL;
}

function poznoteMcpServerStatusIsFresh(array $status, int $now): bool
{
    return ($now - $status['at']) < POZNOTE_MCP_STATUS_FRESH_SECONDS;
}

/** The last report, or null when no MCP server has reported yet. */
function poznoteReadMcpServerStatus(): ?array
{
    if (!function_exists('getGlobalSetting')) {
        return null;
    }
    return poznoteDecodeMcpServerStatus(getGlobalSetting(POZNOTE_MCP_STATUS_SETTING, ''));
}

/**
 * Record the mode a service-token request reports. Called by the service-token
 * branch of the API authentication only; a request without the header (an
 * older MCP server, a script using the token) records nothing.
 */
function poznoteRecordMcpServerStatus($headerValue): void
{
    $mode = poznoteNormalizeMcpAuthMode($headerValue);
    if ($mode === null || !function_exists('setGlobalSetting')) {
        return;
    }
    $now = time();
    if (!poznoteMcpStatusNeedsWrite(poznoteReadMcpServerStatus(), $mode, $now)) {
        return;
    }
    // setGlobalSetting() swallows a busy master.db: the next report retries.
    setGlobalSetting(POZNOTE_MCP_STATUS_SETTING, json_encode(['mode' => $mode, 'at' => $now]));
}
