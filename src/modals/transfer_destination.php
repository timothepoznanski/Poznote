<?php
/**
 * The "To another account" half of the move dialogs (#moveNoteFolderModal for
 * a note, #moveFolderModal for a folder, both in modals.php).
 *
 * A move dialog opens on "In my account", the workspace and folder pickers it
 * always had. The second tab sends the note or folder to another account of
 * the instance instead (js/account-transfer.js, lib/account-transfer.php).
 * Administrators choose the recipient in a list and may move or copy;
 * anyone else types a username, which is never confirmed to exist, and can
 * only send a copy. The tabs are left out altogether when the session may not
 * transfer (an account opened through Note access, a shared workspace) or
 * when the instance has no other account.
 */
require_once __DIR__ . '/../lib/account-transfer.php';

/** Whether the move dialogs show the destination tabs at all. */
function poznoteMoveDialogsOfferTransfer(): bool
{
    return poznoteTransferAvailable();
}

/**
 * The two tabs, at the top of a move dialog.
 *
 * @param string $kind 'note' or 'folder'
 */
function poznoteRenderMoveDestinationTabs(string $kind): void
{
    if (!poznoteMoveDialogsOfferTransfer()) {
        return;
    }
    $admin = poznoteTransferRevealsRecipients();
    ?>
    <div class="move-destination-tabs" role="tablist"
         aria-label="<?php echo t_h('transfer.destination_label', [], 'Destination'); ?>"
         data-transfer-kind="<?php echo $kind === 'folder' ? 'folder' : 'note'; ?>"
         data-transfer-admin="<?php echo $admin ? '1' : '0'; ?>"
         data-own-id="<?php echo (int)(getCurrentUserId() ?? 0); ?>">
        <button type="button" role="tab" class="move-destination-tab is-active" aria-selected="true" data-destination="here">
            <i class="lucide lucide-folder-output" aria-hidden="true"></i>
            <span><?php echo t_h('transfer.tab_here', [], 'In my account'); ?></span>
        </button>
        <button type="button" role="tab" class="move-destination-tab" aria-selected="false" data-destination="account">
            <i class="lucide lucide-send" aria-hidden="true"></i>
            <span><?php echo t_h('transfer.tab_account', [], 'To another account'); ?></span>
        </button>
    </div>
    <?php
}

/**
 * The panel of the second tab: who receives it, and how.
 *
 * @param string $kind 'note' or 'folder'
 */
function poznoteRenderTransferPanel(string $kind): void
{
    if (!poznoteMoveDialogsOfferTransfer()) {
        return;
    }
    $kind = $kind === 'folder' ? 'folder' : 'note';
    $admin = poznoteTransferRevealsRecipients();
    $fieldId = $kind . 'TransferRecipient';
    ?>
    <div class="move-destination-panel transfer-panel" data-destination-panel="account" hidden>
        <div class="form-group">
            <?php if ($admin): ?>
            <label for="<?php echo $fieldId; ?>"><?php echo t_h('transfer.recipient_label', [], 'Account'); ?></label>
            <select id="<?php echo $fieldId; ?>" class="transfer-recipient" data-transfer-recipient="select">
                <option value="" disabled selected><?php echo t_h('transfer.recipient_placeholder', [], 'Choose an account...'); ?></option>
            </select>
            <?php else: ?>
            <label for="<?php echo $fieldId; ?>"><?php echo t_h('transfer.name_label', [], 'Username of the recipient'); ?></label>
            <input type="text" id="<?php echo $fieldId; ?>" class="transfer-recipient" data-transfer-recipient="name"
                   maxlength="255" autocomplete="off" autocapitalize="off" autocorrect="off" spellcheck="false"
                   placeholder="<?php echo t_h('transfer.name_placeholder', [], 'Their username'); ?>">
            <p class="transfer-hint"><?php echo t_h('transfer.name_hint', [], 'Account names are not listed, and you will not be told whether this one exists: check the spelling with the person.'); ?></p>
            <?php endif; ?>
        </div>

        <?php if ($admin): ?>
        <div class="radio-options transfer-modes" role="radiogroup" aria-label="<?php echo t_h('transfer.mode_label', [], 'What happens to the original'); ?>">
            <label class="transfer-mode">
                <input type="radio" name="transferMode-<?php echo $kind; ?>" value="move" checked>
                <span class="transfer-mode-text">
                    <span><?php echo t_h('transfer.mode_move', [], 'Move'); ?></span>
                    <span class="transfer-mode-help"><?php echo t_h('transfer.mode_move_help', [], 'The original goes to your trash, where you can restore it.'); ?></span>
                </span>
            </label>
            <label class="transfer-mode">
                <input type="radio" name="transferMode-<?php echo $kind; ?>" value="copy">
                <span class="transfer-mode-text">
                    <span><?php echo t_h('transfer.mode_copy', [], 'Send a copy'); ?></span>
                    <span class="transfer-mode-help"><?php echo t_h('transfer.mode_copy_help', [], 'The original stays where it is.'); ?></span>
                </span>
            </label>
        </div>
        <?php else: ?>
        <p class="transfer-copy-only">
            <i class="lucide lucide-copy" aria-hidden="true"></i>
            <span><?php echo $kind === 'folder'
                ? t_h('transfer.copy_only_folder', [], 'A copy is sent: the folder stays in your account.')
                : t_h('transfer.copy_only_note', [], 'A copy is sent: the note stays in your account.'); ?></span>
        </p>
        <?php endif; ?>

        <p class="transfer-help"><?php echo t_h('transfer.help', [], 'It arrives in a "Received from" folder in their default workspace, with its attachments. Public links, reminders and revisions are not transferred, and links to notes that stay with you become plain text.'); ?></p>
        <p class="transfer-error" role="alert" hidden></p>
    </div>
    <?php
}

/** The button that sends, next to the dialog's own Move button. */
function poznoteRenderTransferSendButton(): void
{
    if (!poznoteMoveDialogsOfferTransfer()) {
        return;
    }
    ?>
    <button type="button" class="btn-primary" data-transfer-send hidden disabled><?php echo t_h('transfer.send', [], 'Send'); ?></button>
    <?php
}
