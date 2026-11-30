/**
 * "To another account": the second tab of the move dialogs
 * (#moveNoteFolderModal for a note, #moveFolderModal for a folder; markup in
 * modals/transfer_destination.php, server side in lib/account-transfer.php).
 *
 * The first tab is the move inside the account, untouched: its own button
 * keeps doing what it did. This tab swaps that button for "Send".
 *
 * Administrators pick the recipient in the instance's user directory
 * (GET /users/profiles) and may move or copy; they are told whether it
 * arrived. Anyone else types a username and can only send a copy: the server
 * answers the same whether that account exists or not, so the toast says it
 * was sent and that it only arrives if the name is right.
 *
 * The move dialogs call PoznoteTransfer.prepare() when they open, which puts
 * the dialog back on its first tab with an empty form.
 */
(function () {
    'use strict';

    function tr(key, vars, fallback) {
        return typeof window.t === 'function' ? window.t(key, vars || {}, fallback) : fallback;
    }

    function tabsOf(modal) {
        return modal ? modal.querySelector('.move-destination-tabs') : null;
    }

    function isAdmin(modal) {
        var tabs = tabsOf(modal);
        return !!tabs && tabs.getAttribute('data-transfer-admin') === '1';
    }

    function kindOf(modal) {
        var tabs = tabsOf(modal);
        return tabs && tabs.getAttribute('data-transfer-kind') === 'folder' ? 'folder' : 'note';
    }

    function recipientField(modal) {
        return modal.querySelector('[data-transfer-recipient]');
    }

    function sendButton(modal) {
        return modal.querySelector('[data-transfer-send]');
    }

    // The dialog's own primary button (Move, Move Folder)
    function localButton(modal) {
        return modal.querySelector('.modal-buttons .btn-primary:not([data-transfer-send])');
    }

    function showError(modal, message) {
        var box = modal.querySelector('.transfer-error');
        if (!box) return;
        box.textContent = message || '';
        box.hidden = !message;
    }

    function recipientValue(modal) {
        var field = recipientField(modal);
        return field ? String(field.value || '').trim() : '';
    }

    function syncSend(modal) {
        var button = sendButton(modal);
        if (button) button.disabled = modal.dataset.transferSending === '1' || recipientValue(modal) === '';
    }

    function setDestination(modal, destination) {
        var toAccount = destination === 'account';
        var current = toAccount ? 'account' : 'here';
        modal.dataset.transferDestination = current;

        modal.querySelectorAll('.move-destination-tab').forEach(function (tab) {
            var active = tab.getAttribute('data-destination') === current;
            tab.classList.toggle('is-active', active);
            tab.setAttribute('aria-selected', active ? 'true' : 'false');
        });
        modal.querySelectorAll('.move-destination-panel').forEach(function (panel) {
            panel.hidden = panel.getAttribute('data-destination-panel') !== current;
        });

        var local = localButton(modal);
        var send = sendButton(modal);
        // hidden, not style: modals/responsive.css forces display on these
        // buttons under 800px but leaves [hidden] alone
        if (local) local.hidden = toAccount;
        if (send) send.hidden = !toAccount;

        // The note dialog's own error line belongs to the first tab
        var localError = modal.querySelector('#moveFolderErrorMessage');
        if (localError && toAccount) localError.style.display = 'none';

        if (toAccount && isAdmin(modal)) loadRecipients(modal);
        syncSend(modal);
    }

    function loadRecipients(modal) {
        var select = recipientField(modal);
        if (!select || select.tagName !== 'SELECT' || modal.dataset.transferListLoaded === '1') return;
        modal.dataset.transferListLoaded = '1';

        var own = tabsOf(modal).getAttribute('data-own-id') || '';
        fetch('/api/v1/users/profiles', {
            headers: { 'Accept': 'application/json' },
            credentials: 'same-origin'
        })
            .then(window.readApiJson)
            .then(function (users) {
                if (!Array.isArray(users)) throw new Error(window.apiErrorMessage(users));
                users.forEach(function (user) {
                    if (!user || String(user.id) === String(own)) return;
                    var option = document.createElement('option');
                    option.value = String(user.id);
                    option.textContent = String(user.username || ('#' + user.id));
                    select.appendChild(option);
                });
            })
            .catch(function (error) {
                modal.dataset.transferListLoaded = '';
                showError(modal, window.apiErrorMessage(error, tr('transfer.errors.recipients', {}, 'The list of accounts could not be loaded.')));
            });
    }

    /**
     * Back to the first tab with an empty form, for the note or folder the
     * dialog is opening on.
     */
    function prepare(modalId, id) {
        var modal = document.getElementById(modalId);
        if (!modal || !tabsOf(modal)) return;
        modal.dataset.transferId = String(id || '');
        modal.dataset.transferSending = '';

        var field = recipientField(modal);
        if (field) {
            if (field.tagName === 'SELECT') {
                var placeholder = field.querySelector('option[value=""]');
                if (placeholder) placeholder.selected = true;
            } else {
                field.value = '';
            }
        }
        var move = modal.querySelector('.transfer-modes input[type="radio"][value="move"]');
        if (move) move.checked = true;
        showError(modal, '');
        setDestination(modal, 'here');
    }

    function close(modal) {
        if (typeof window.closeModal === 'function') {
            window.closeModal(modal.id);
        } else {
            modal.style.display = 'none';
        }
    }

    function send(modal) {
        var id = modal.dataset.transferId;
        var recipient = recipientValue(modal);
        if (!id || !recipient || modal.dataset.transferSending === '1') return;

        var admin = isAdmin(modal);
        var kind = kindOf(modal);
        var checked = modal.querySelector('.transfer-modes input[type="radio"]:checked');
        var mode = admin && checked ? checked.value : 'copy';
        var body = admin ? { user_id: Number(recipient), mode: mode } : { username: recipient, mode: 'copy' };
        var field = recipientField(modal);
        var typedName = admin
            ? ((field.selectedOptions && field.selectedOptions[0]) ? field.selectedOptions[0].textContent : '')
            : recipient;

        modal.dataset.transferSending = '1';
        showError(modal, '');
        syncSend(modal);

        // What the editor has not saved yet must leave with the note
        var ready = typeof window.commitOpenNoteBeforeCopy === 'function'
            ? window.commitOpenNoteBeforeCopy()
            : Promise.resolve();

        ready.then(function () {
            return fetch('/api/v1/' + (kind === 'folder' ? 'folders' : 'notes') + '/' + encodeURIComponent(id) + '/transfer', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
                credentials: 'same-origin',
                body: JSON.stringify(body)
            });
        })
            .then(window.readApiJson)
            .then(function (data) {
                modal.dataset.transferSending = '';
                if (!data || !data.success) {
                    showError(modal, window.apiErrorMessage(data, tr('transfer.errors.failed', {}, 'The transfer failed. Nothing was changed.')));
                    syncSend(modal);
                    return;
                }
                close(modal);
                done(data, typedName);
            })
            .catch(function (error) {
                modal.dataset.transferSending = '';
                showError(modal, window.apiErrorMessage(error, tr('transfer.errors.failed', {}, 'The transfer failed. Nothing was changed.')));
                syncSend(modal);
            });
    }

    function done(data, typedName) {
        var user = (data.recipient && data.recipient.username) || typedName;
        var message;
        var options;
        if (data.delivery === 'delivered') {
            message = data.mode === 'copy'
                ? tr('transfer.done_copy', { user: user }, 'A copy was sent to {{user}}')
                : tr('transfer.done_move', { user: user }, 'Transferred to {{user}}');
            if (data.warning) {
                message += '. ' + data.warning;
                options = { variant: 'warning' };
            }
        } else {
            // Nothing says whether that account exists, on purpose
            message = tr('transfer.done_unconfirmed', { user: user }, 'Sent to {{user}}. It only arrives if an account goes by this name.');
            options = { duration: 6000 };
        }
        if (typeof window.poznoteShowToast === 'function') {
            window.poznoteShowToast(message, options);
        }

        if (data.mode !== 'move' || !data.original_trashed) return;

        // Taking the moved note off screen may load the page again (no other
        // tab to fall back on, a phone): the confirmation then goes with it
        // to the next page, through the tree's own pending toast
        // (js/tree-undo-clipboard.js shows it on load).
        var carryToast = function () {
            try { sessionStorage.setItem('poznote_tree_toast', JSON.stringify(message)); } catch (e) { /* private mode */ }
        };
        window.addEventListener('pagehide', carryToast, { once: true });
        setTimeout(function () { window.removeEventListener('pagehide', carryToast); }, 7000);

        var trashed = Array.isArray(data.trashed_note_ids) ? data.trashed_note_ids : [];
        if (typeof window.leaveTrashedNotes === 'function') {
            window.leaveTrashedNotes(trashed);
        } else if (typeof window.refreshNotesListAfterFolderAction === 'function') {
            window.refreshNotesListAfterFolderAction();
        }
    }

    // Delegated: the dialogs are in the page from the start, but nothing
    // here needs to know which one is open
    document.addEventListener('click', function (event) {
        var tab = event.target.closest('.move-destination-tab');
        if (tab) {
            var modal = tab.closest('.modal');
            if (modal) setDestination(modal, tab.getAttribute('data-destination'));
            return;
        }
        var button = event.target.closest('[data-transfer-send]');
        if (button) {
            var owner = button.closest('.modal');
            if (owner) send(owner);
        }
    });

    function onFieldChange(event) {
        var field = event.target.closest && event.target.closest('[data-transfer-recipient]');
        if (!field) return;
        var modal = field.closest('.modal');
        if (modal) {
            showError(modal, '');
            syncSend(modal);
        }
    }
    document.addEventListener('input', onFieldChange);
    document.addEventListener('change', onFieldChange);

    document.addEventListener('keydown', function (event) {
        if (event.key !== 'Enter' || event.isComposing) return;
        var field = event.target.closest && event.target.closest('input[data-transfer-recipient]');
        if (!field) return;
        event.preventDefault();
        var modal = field.closest('.modal');
        if (modal) send(modal);
    });

    window.PoznoteTransfer = { prepare: prepare };
})();
