/**
 * Speed dial: "Change icon", in the right-click menu of a link (discussion
 * #1881), for a site whose own icon can not be read, or is not the one wanted.
 *
 * The image comes from a file, from the clipboard, or from the images already
 * attached to the note: nothing is asked of the site. A new one is attached to
 * the note, and written in it before the text of the link,
 * [![](/api/v1/notes/12/attachments/abc){width=20} Name](https://...), which
 * the note shows as a small icon and the name. "Remove icon" writes the plain
 * link back; the image stays attached to the note, where it can be picked again.
 */
(function () {
    'use strict';

    // The patterns of poznoteSpeedDialScan() (lib/speed-dial.php)
    var TARGET = '\\(\\s*<?((?:[^()\\s<>]|\\([^()\\s]*\\))+)>?(?:\\s+"([^"]*)")?\\s*\\)';
    var LABEL = '([^\\[\\]]*(?:\\[[^\\[\\]]*\\](?!\\()[^\\[\\]]*)*)';
    var LINKS = '(\\[\\s*!\\[)' + LABEL + '\\]' + TARGET + '(\\{[^{}]*\\})?' + LABEL + '\\]' + TARGET // 1-8 image in a link
        + '|!\\[[^\\]]*\\]\\((?:[^()]|\\([^()]*\\))*\\)'                                            // image alone
        + '|\\[' + LABEL + '\\]' + TARGET                                                          // 9-11 text link
        + '|https?:\\/\\/[^\\s<>"\'\\]]+';                                                         // bare address

    // What the server does not read (code, HTML), blanked at the same length
    function blanked(line) {
        function spaces(text) { return text.replace(/[^\n]/g, ' '); }
        return line.replace(/`[^`]*`/g, spaces).replace(/<(?!https?:\/\/)[a-z/!][^>]*>/gi, spaces);
    }

    function hostLabel(url) {
        try {
            return new URL(url).hostname.replace(/^www\./i, '');
        } catch (e) {
            return url;
        }
    }

    /**
     * A line of a note with the icon of one of its links changed, or taken
     * away when `src` is empty. `nth` tells apart the links of the line that
     * share the same address. Null when the link is not there any more.
     */
    function setLinkIcon(line, url, nth, src) {
        var text = blanked(line);
        var pattern = new RegExp(LINKS, 'gi');
        var seen = 0;
        var m;
        while ((m = pattern.exec(text))) {
            var bare = /^https?:/i.test(m[0]);
            var address = bare ? m[0].replace(/[.,;:!?)…]+$/, '') : (m[7] !== undefined ? m[7] : m[10]);
            if (address !== url || seen++ !== nth) continue;

            var start = m.index;
            var end = start + (bare ? address.length : m[0].length);
            var source = line.slice(start, end);
            var result;
            if (bare) {
                if (!src) return line;
                if (line[start - 1] === '<' && line[end] === '>') { start--; end++; }
                result = '[![](' + src + '){width=20} ' + hostLabel(url) + '](' + url.replace(/\(/g, '%28').replace(/\)/g, '%29') + ')';
            } else if (m[7] !== undefined) {
                // Cut out of the line as it is written, not as it was blanked:
                // the alt text, what follows the image, "](address)"
                var alt = source.slice(m[1].length, m[1].length + m[2].length);
                var tailAt = source.lastIndexOf('](');
                var after = source.slice(tailAt - m[6].length, tailAt);
                var tail = source.slice(tailAt);
                if (src) {
                    result = m[1] + alt + '](' + src + (m[4] !== undefined ? ' "' + m[4] + '"' : '') + ')' + (m[5] || '') + after + tail;
                } else {
                    var name = after.trim() || (m[4] || '').replace(/[\\[\]]/g, '\\$&') || alt.trim() || hostLabel(url);
                    result = '[' + name + tail;
                }
            } else {
                if (!src) return line;
                var label = source.slice(1, 1 + m[9].length).trim() || hostLabel(url);
                result = '[![](' + src + '){width=20} ' + label + source.slice(1 + m[9].length);
            }
            return line.slice(0, start) + result + line.slice(end);
        }
        return null;
    }

    window.poznoteSpeedDialSetLinkIcon = setLinkIcon;

    document.addEventListener('DOMContentLoaded', function () {
        var grid = document.getElementById('speedDialGrid');
        var notes = window.PoznoteSpeedDialNotes;
        if (!grid || !notes || !grid.hasAttribute('data-can-add')) return;

        function txt(name) {
            return grid.getAttribute('data-txt-icon-' + name) || '';
        }

        function urlOf(tile) {
            var link = tile.querySelector('.speed-dial-link[data-url]');
            return link ? link.getAttribute('data-url') : '';
        }

        function describe(tile) {
            var item = tile.closest('.speed-dial-item');
            var line = tile.getAttribute('data-line');
            var url = urlOf(tile);
            var twins = Array.prototype.filter.call(item.querySelectorAll('.speed-dial-tile[data-line="' + line + '"]'), function (other) {
                return urlOf(other) === url;
            });
            return {
                noteId: item.getAttribute('data-note-id'),
                line: parseInt(line, 10),
                url: url,
                nth: Math.max(0, twins.indexOf(tile)),
                ownIcon: tile.hasAttribute('data-own-icon'),
                name: (tile.querySelector('.speed-dial-label') || {}).textContent || ''
            };
        }

        function attachmentsUrl(noteId, id) {
            return '/api/v1/notes/' + encodeURIComponent(noteId) + '/attachments' + (id ? '/' + encodeURIComponent(id) : '');
        }

        function request(url, options) {
            return fetch(url, Object.assign({ credentials: 'same-origin', headers: { 'Accept': 'application/json' } }, options || {})).then(function (response) {
                return window.readApiJson(response).then(function (data) {
                    if (!response.ok || !data || data.success === false) {
                        var error = new Error((data && (data.error || data.message)) || ('HTTP ' + response.status));
                        error.httpStatus = response.status;
                        throw error;
                    }
                    return data;
                });
            });
        }

        function writeIcon(link, src, attempt) {
            return notes.read(link.noteId).then(function (note) {
                var lines = notes.linesOf(note.content);
                var line = lines[link.line];
                var changed = line ? setLinkIcon(line.text, link.url, link.nth, src) : null;
                if (changed === null) throw new Error('changed');
                line.text = changed;
                return notes.write(link.noteId, lines, note.version);
            }).catch(function (error) {
                // Changed between the read and the write: read it again, once
                if (error.httpStatus === 409 && attempt < 1) return writeIcon(link, src, attempt + 1);
                throw error;
            });
        }

        function uploadIcon(link, file) {
            var form = new FormData();
            form.append('file', file, file.name || 'icon.png');
            return request(attachmentsUrl(link.noteId), { method: 'POST', body: form }).then(function (data) {
                return data.attachment_id;
            });
        }

        function messageOf(error) {
            var detail = error.message === 'changed' ? grid.getAttribute('data-txt-link-changed') : window.apiErrorMessage(error);
            return detail ? txt('error') + ' ' + detail : txt('error');
        }

        // Same markup as js/modal-alerts.js, so it matches the app's other dialogs
        function openModal(tile) {
            var link = describe(tile);
            var overlay = document.createElement('div');
            overlay.className = 'alert-modal-overlay show';
            overlay.innerHTML =
                '<div class="alert-modal speed-dial-name-modal speed-dial-icon-modal" role="dialog" aria-modal="true">' +
                    '<div class="alert-modal-header"><h3 class="alert-modal-title"></h3></div>' +
                    '<div class="alert-modal-body">' +
                        '<div class="speed-dial-icon-pick">' +
                            '<span class="speed-dial-icon-preview"><img alt="" hidden></span>' +
                            '<button type="button" class="alert-modal-button secondary" data-role="file"></button>' +
                            '<span class="speed-dial-icon-hint"></span>' +
                            '<input type="file" accept="image/*,.ico" hidden>' +
                        '</div>' +
                        '<div class="speed-dial-icon-attachments" hidden>' +
                            '<p class="speed-dial-add-label"></p>' +
                            '<div class="speed-dial-icon-list"></div>' +
                        '</div>' +
                        '<p class="speed-dial-name-error" role="alert" hidden></p>' +
                    '</div>' +
                    '<div class="alert-modal-footer">' +
                        '<button type="button" class="alert-modal-button primary danger" data-role="remove" hidden></button>' +
                        '<button type="button" class="alert-modal-button secondary" data-role="cancel"></button>' +
                        '<button type="button" class="alert-modal-button primary" data-role="save" disabled></button>' +
                    '</div>' +
                '</div>';

            function role(name) {
                return overlay.querySelector('[data-role="' + name + '"]');
            }

            var preview = overlay.querySelector('.speed-dial-icon-preview img');
            var input = overlay.querySelector('input[type="file"]');
            var error = overlay.querySelector('.speed-dial-name-error');
            var list = overlay.querySelector('.speed-dial-icon-list');
            var save = role('save');
            var remove = role('remove');
            var chosen = null; // { file } or { src }, one of the note's images
            var busy = false;
            var objectUrl = '';

            overlay.querySelector('.alert-modal-title').textContent = txt('title') + (link.name ? ' · ' + link.name : '');
            overlay.querySelector('.speed-dial-icon-modal').setAttribute('aria-label', txt('title'));
            overlay.querySelector('.speed-dial-icon-hint').textContent = txt('paste');
            overlay.querySelector('.speed-dial-icon-attachments .speed-dial-add-label').textContent = txt('attachments');
            role('file').textContent = txt('file');
            role('cancel').textContent = txt('cancel');
            save.textContent = txt('save');
            remove.textContent = txt('remove');
            remove.hidden = !link.ownIcon;

            function fail(message) {
                error.textContent = message;
                error.hidden = false;
            }

            function setBusy(on) {
                busy = on;
                save.disabled = on || !chosen;
                remove.disabled = on;
                role('file').disabled = on;
            }

            function releasePreview() {
                if (objectUrl) URL.revokeObjectURL(objectUrl);
                objectUrl = '';
            }

            // Saved only once the browser has shown it: what it can not draw
            // here it could not draw in the speed dial either
            function choose(choice, button) {
                if (busy) return;
                releasePreview();
                chosen = null;
                save.disabled = true;
                error.hidden = true;
                list.querySelectorAll('button').forEach(function (other) {
                    other.setAttribute('aria-pressed', other === button ? 'true' : 'false');
                });
                if (choice.file) objectUrl = URL.createObjectURL(choice.file);
                preview.onload = function () {
                    preview.hidden = false;
                    chosen = choice;
                    save.disabled = busy;
                };
                preview.onerror = function () {
                    preview.hidden = true;
                    fail(txt('invalid'));
                };
                preview.src = choice.src || objectUrl;
            }

            function close() {
                document.removeEventListener('paste', onPaste, true);
                document.removeEventListener('keydown', onKeydown, true);
                preview.onload = preview.onerror = null;
                releasePreview();
                overlay.remove();
            }

            function done() {
                // Drawn again by the server, as after the + button
                return notes.keepPlace(link.noteId).catch(function () { /* the icon is changed all the same */ }).then(function () {
                    window.location.reload();
                });
            }

            function submit() {
                if (busy || !chosen) return;
                setBusy(true);
                error.hidden = true;
                var choice = chosen;
                var ready = choice.src ? Promise.resolve(choice.src) : uploadIcon(link, choice.file).then(function (id) {
                    // Kept for another try, should the note refuse the write
                    choice.uploaded = id;
                    choice.src = attachmentsUrl(link.noteId, id);
                    return choice.src;
                });
                ready.then(function (src) {
                    return writeIcon(link, src, 0);
                }).then(done).catch(function (err) {
                    // Refused for sure: the image attached for nothing goes away
                    if (choice.uploaded && (err.httpStatus || err.message === 'changed')) {
                        request(attachmentsUrl(link.noteId, choice.uploaded), { method: 'DELETE' }).catch(function () { /* it stays among the attachments */ });
                        delete choice.uploaded;
                        delete choice.src;
                    }
                    setBusy(false);
                    fail(messageOf(err));
                });
            }

            function onPaste(event) {
                var files = event.clipboardData ? Array.prototype.slice.call(event.clipboardData.files || []) : [];
                var image = files.filter(function (file) { return /^image\//i.test(file.type); })[0];
                event.preventDefault();
                event.stopPropagation();
                if (image) choose({ file: image });
                else fail(txt('invalid'));
            }

            function onKeydown(event) {
                if (event.key === 'Escape') {
                    event.preventDefault();
                    event.stopPropagation();
                    if (!busy) close();
                } else if (event.key === 'Tab') {
                    // Stays inside the dialog
                    var items = Array.prototype.filter.call(overlay.querySelectorAll('button'), function (button) {
                        return !button.disabled && !button.hidden;
                    });
                    var at = items.indexOf(document.activeElement);
                    if (at === -1 || (event.shiftKey ? at === 0 : at === items.length - 1)) {
                        event.preventDefault();
                        items[event.shiftKey ? items.length - 1 : 0].focus();
                    }
                }
            }

            role('file').addEventListener('click', function () { input.click(); });
            input.addEventListener('change', function () {
                if (input.files && input.files[0]) choose({ file: input.files[0] });
                input.value = '';
            });
            role('cancel').addEventListener('click', function () { if (!busy) close(); });
            save.addEventListener('click', submit);
            remove.addEventListener('click', function () {
                if (busy) return;
                setBusy(true);
                error.hidden = true;
                writeIcon(link, '', 0).then(done).catch(function (err) {
                    setBusy(false);
                    fail(messageOf(err));
                });
            });
            overlay.addEventListener('mousedown', function (event) {
                if (event.target === overlay && !busy) close();
            });
            document.addEventListener('paste', onPaste, true);
            document.addEventListener('keydown', onKeydown, true);

            document.body.appendChild(overlay);
            role('file').focus();

            request(attachmentsUrl(link.noteId)).then(function (data) {
                (data.attachments || []).forEach(function (attachment) {
                    var name = attachment.original_filename || attachment.filename || '';
                    if (!/^image\//i.test(attachment.file_type || '') && !/\.(avif|bmp|gif|ico|jpe?g|png|svg|webp)$/i.test(name)) return;
                    var button = document.createElement('button');
                    var image = document.createElement('img');
                    var src = attachmentsUrl(link.noteId, attachment.id);
                    button.type = 'button';
                    button.title = name;
                    button.setAttribute('aria-label', name);
                    button.setAttribute('aria-pressed', 'false');
                    image.alt = '';
                    image.loading = 'lazy';
                    image.src = src;
                    button.appendChild(image);
                    button.addEventListener('click', function () { choose({ src: src }, button); });
                    list.appendChild(button);
                });
                overlay.querySelector('.speed-dial-icon-attachments').hidden = !list.firstChild;
            }).catch(function () { /* a file or a paste still works */ });
        }

        // Before the menu of js/hide-element-menu.js, whose entry it keeps.
        // Touch screens: a long press moves the card.
        grid.addEventListener('contextmenu', function (event) {
            if (event.shiftKey || !event.target.closest || event.target.closest('.speed-dial-edit')) return;
            if (window.matchMedia && window.matchMedia('(hover: none)').matches) return;
            var tile = event.target.closest('.speed-dial-tile[data-line]');
            var menu = window.PoznoteIconContextMenu;
            if (!tile || !urlOf(tile) || !menu || typeof menu.open !== 'function') return;
            event.preventDefault();
            var visibility = window.PoznoteHideElementMenu;
            menu.open(event, tile.querySelector('.speed-dial-link'), {
                items: [{ icon: 'lucide-image', label: txt('title'), run: function () { openModal(tile); } }],
                hideKey: visibility ? visibility.visibilityKeyFor(event.target) : ''
            });
        });
    });
})();
