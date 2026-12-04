// Renaming a note in Poznote.
// 
// Inline rename from the tree's note actions menu.

// ============================================
// Note rename (from the tree's note actions menu)
// ============================================

function renameNote(noteId, currentTitle) {
    // Inline in the tree row the actions menu was opened from; the modal below
    // stays for any caller that has no such row.
    if (window.PoznoteInlineTreeEdit && window.PoznoteInlineTreeEdit.renameNote(noteId, currentTitle)) {
        return;
    }

    var modal = document.getElementById('renameNoteModal');
    var input = document.getElementById('renameNoteName');
    if (!modal || !input) return;

    modal.style.display = 'flex';
    input.value = currentTitle || '';
    input.dataset.noteId = noteId;
    input.dataset.oldName = currentTitle || '';
    input.focus();
    input.select();
}

function saveNoteName() {
    var input = document.getElementById('renameNoteName');
    if (!input) return;

    var newName = input.value.trim();
    var oldName = input.dataset.oldName;
    var noteId = input.dataset.noteId;

    if (!newName) {
        showNotificationPopup(
            (window.t ? window.t('notes_list.note_actions.enter_note_name', null, 'Please enter a note title') : 'Please enter a note title'),
            'error'
        );
        return;
    }

    if (newName === oldName) {
        closeModal('renameNoteModal');
        return;
    }

    // Send the browser's editor session id so renaming a note that is open in
    // this tab passes the edit lock check; a note locked by someone else still
    // gets refused by the API.
    var editorSessionId = (typeof window.getCurrentEditorSessionId === 'function')
        ? window.getCurrentEditorSessionId()
        : '';

    var headers = { 'Content-Type': 'application/json', 'Accept': 'application/json' };
    if (editorSessionId) {
        headers['X-Editor-Session-ID'] = editorSessionId;
    }

    // Heading only: the API leaves content untouched when it is not provided.
    fetch('/api/v1/notes/' + encodeURIComponent(noteId), {
        method: 'PATCH',
        headers: headers,
        credentials: 'same-origin',
        body: JSON.stringify({ heading: newName, editor_session_id: editorSessionId })
    })
        .then(window.readApiJson)
        .then(function (data) {
            if (data && data.success) {
                if (typeof window.adoptNoteRename === 'function') {
                    window.adoptNoteRename(noteId, (data.note && data.note.heading) || newName);
                }
                closeModal('renameNoteModal');
                window.location.reload();
                return;
            }
            showNotificationPopup(window.apiErrorMessage(data, 'The note could not be renamed'), 'error');
        })
        .catch(function (error) {
            showNotificationPopup(window.apiErrorMessage(error, 'The note could not be renamed'), 'error');
            console.error('Note rename error:', error);
        });
}

window.renameNote = renameNote;
window.saveNoteName = saveNoteName;
