<?php
/**
 * Poznote 7.0: shown once, at the first visit after the update, to an account
 * whose rich-text notes were converted to Markdown (lib/html-note-migration.php
 * leaves the account setting POZNOTE_CONVERSION_NOTICE_SETTING behind). It
 * says what changed and why, and offers the backup of the account taken just
 * before the conversion when there is one; nothing is said when there is
 * none (not enough disk space): backing up before an update was asked for in
 * the release notes and the documentation.
 *
 * Only the owner of the account sees it, like the What's new popup. Closed by
 * js/conversion-notice.js (POST /api/v1/system/conversion-notice/seen).
 * Included by index.php only.
 */

require_once __DIR__ . '/../lib/html-note-migration.php';

$conversionNoticeOwner = function_exists('isActiveAccountOwnedByAuthenticatedUser') && isActiveAccountOwnedByAuthenticatedUser();
if (!$conversionNoticeOwner || (string)getSetting(POZNOTE_CONVERSION_NOTICE_SETTING, '') !== '1') {
    return;
}
$conversionNoticeBackup = poznotePre7BackupPath(dirname(getEntriesPath()));
$conversionNoticeHasBackup = is_file($conversionNoticeBackup);
?>
<!-- 7.0 notice: the rich-text notes became Markdown notes (js/conversion-notice.js) -->
<div id="conversionNoticeModal" class="modal" role="dialog" aria-modal="true" aria-labelledby="conversionNoticeTitle" style="display: flex;">
    <div class="modal-content conversion-notice-content" tabindex="-1">
        <h3 id="conversionNoticeTitle"><?php echo t_h('conversion_notice.title', [], 'Your notes are now Markdown notes'); ?></h3>
        <p><?php echo t_h('conversion_notice.what', [], 'Poznote 7.0 converted your rich-text notes to Markdown. They keep their text, formatting, images and attachments, and open in the Rich text view, which shows them as before.'); ?></p>
        <p><?php echo t_h('conversion_notice.why', [], 'Poznote had two editors for the same notes, so every feature was built and fixed twice. Markdown is a standard plain-text format that AI agents read and write well, and a single editor makes Poznote lighter, faster and more stable.'); ?></p>
        <?php if ($conversionNoticeHasBackup): ?>
        <p><?php echo t_h('conversion_notice.backup', [], 'A complete backup of your account, taken just before the conversion, is kept on the server. To go back to version 6, restore it in a Poznote 6 instance.'); ?></p>
        <?php endif; ?>
        <div class="modal-buttons">
            <?php if ($conversionNoticeHasBackup): ?>
            <a class="btn-cancel conversion-notice-download" href="/api/v1/system/pre-7-backup" download="<?php echo htmlspecialchars(POZNOTE_PRE_7_BACKUP_NAME, ENT_QUOTES); ?>"><i class="lucide lucide-download"></i><span><?php echo t_h('conversion_notice.download', [], 'Download the backup'); ?></span></a>
            <?php endif; ?>
            <button type="button" class="btn-primary" id="conversionNoticeClose"><?php echo t_h('conversion_notice.close', [], 'Got it'); ?></button>
        </div>
    </div>
</div>
