/**
 * Image context menu inside a note.
 * 
 * Mouse handling on images in note content, and the menu it opens: view larger,
 * download, and the entries that delegate to the image actions module. The menu
 * opens on right click (a tap on touch screens); a left click on an image that
 * carries a link opens that link in a new tab.
 */

/**
 * Re-initialize image click handlers for note content
 */
function reinitializeImageClickHandlers() {
    // Remove any leftover resize handles that might have been saved in HTML
    const leftoverHandles = document.querySelectorAll('.image-resize-handle');
    leftoverHandles.forEach(handle => handle.remove());

    // Find all images in the note content
    const allImages = document.querySelectorAll('img');

    // Use event delegation on document level (only set once)
    if (!imageClickHandlerInitialized) {
        // Capture phase, ahead of the attachment, table and insert menus that
        // also listen on the document
        document.addEventListener('mousedown', handleLinkedImageMouseDown, true);
        document.addEventListener('click', handleImageClick, true);
        document.addEventListener('contextmenu', handleImageContextMenu, true);

        imageClickHandlerInitialized = true;
    }

    // Ensure all images are clickable
    allImages.forEach((img) => {
        img.style.cursor = 'pointer';
    });
}

/**
 * Safely remove the image menu from the DOM.
 * @param {HTMLElement} menu - The main menu element
 */
function removeImageMenu(menu) {
    if (!menu) return;
    if (document.body.contains(menu)) {
        document.body.removeChild(menu);
    }
}

/**
 * Build the HTML for the image context menu based on image properties.
 * @param {HTMLImageElement} img - The image element
 * @returns {string} The menu innerHTML
 */
function buildImageMenuHTML(img) {
    // Check if this is an Excalidraw image
    const isExcalidraw = img.getAttribute('data-is-excalidraw') === 'true';
    // A standalone diagram carries the id of its note; one embedded in a
    // note does not, and gets its own Edit entry further down. The id opened
    // is that of the note the diagram is shown in, not the one frozen in the
    // markup: an imported or duplicated note still carries the id of the
    // note it came from, and Edit would open that one, and save into it.
    let excalidrawNoteId = img.getAttribute('data-excalidraw-note-id');
    if (excalidrawNoteId) {
        const hostEntry = img.closest('.noteentry[data-note-id]');
        if (hostEntry && !hostEntry.hasAttribute('data-linked-note-id')) {
            excalidrawNoteId = hostEntry.getAttribute('data-note-id');
        }
    }

    // Also check if this image is inside an Excalidraw container
    const excalidrawContainer = img.closest('.excalidraw-container');
    const isEmbeddedExcalidraw = excalidrawContainer !== null;
    const diagramId = excalidrawContainer ? excalidrawContainer.id : null;

    // Resize, borders and delete edit the image in its Markdown source, so
    // only an image written there gets them
    const isSourceBackedMarkdownPreviewImage = isSourceBackedMarkdownImage(img);

    // Helper function for translations
    const t = window.t || ((key, params, fallback) => fallback);

    let menuHTML = `
        <div class="image-menu-item" data-action="view-large">
            <i class="lucide-maximize-2"></i>
            ${t('image_menu.view_large', null, 'Open')}
        </div>
        <div class="image-menu-item" data-action="copy-image">
            <i class="lucide lucide-copy"></i>
            ${t('image_menu.copy_image', null, 'Copy image')}
        </div>
        <div class="image-menu-item" data-action="download">
            <i class="lucide lucide-download"></i>
            ${t('image_menu.download', null, 'Download')}
        </div>
    `;

    if (isSourceBackedMarkdownPreviewImage) {
        menuHTML += `
        <div class="image-menu-item" data-action="resize">
            <i class="lucide-maximize"></i>
            ${t('image_menu.resize', null, 'Resize')}
        </div>
    `;
    }

    // Add Edit option for Excalidraw images (standalone notes)
    if (isExcalidraw && excalidrawNoteId) {
        menuHTML = `
            <div class="image-menu-item" data-action="edit-excalidraw" data-note-id="${excalidrawNoteId}">
                <i class="lucide lucide-pencil"></i>
                ${t('image_menu.edit', null, 'Edit')}
            </div>
        ` + menuHTML;
    }

    // Add Edit option for embedded Excalidraw diagrams
    if (isEmbeddedExcalidraw && diagramId) {
        menuHTML = `
            <div class="image-menu-item" data-action="edit-embedded-excalidraw" data-diagram-id="${diagramId}">
                <i class="lucide lucide-pencil"></i>
                ${t('image_menu.edit', null, 'Edit')}
            </div>
        ` + menuHTML;
    }

    if (isSourceBackedMarkdownPreviewImage) {
        const hasBorder = img.classList.contains('img-with-border');
        const hasBorderNoPadding = img.classList.contains('img-with-border-no-padding');
        menuHTML += `
            <div class="image-menu-item" data-action="toggle-border">
                <i class="lucide lucide-square"></i>
                ${hasBorder ? t('image_menu.remove_border', null, 'Remove Border') : t('image_menu.add_border', null, 'Add Border')}
            </div>
            <div class="image-menu-item" data-action="toggle-border-no-padding">
                <i class="lucide lucide-square"></i>
                ${hasBorderNoPadding ? t('image_menu.remove_border_no_padding', null, 'Remove Border without padding') : t('image_menu.add_border_no_padding', null, 'Add Border without padding')}
            </div>
        `;
    }

    // The image's link, written around it in the Markdown source
    // ([![alt](src)](url)). A left click follows it (handleImageClick).
    const editableLink = typeof getEditableImageLink === 'function' ? getEditableImageLink(img) : null;
    if (editableLink && !editableLink.url) {
        menuHTML += `
            <div class="image-menu-item" data-action="add-link">
                <i class="lucide lucide-link"></i>
                ${t('image_menu.add_link', null, 'Add link')}
            </div>
        `;
    } else if (editableLink) {
        menuHTML += `
            <div class="image-menu-item" data-action="add-link">
                <i class="lucide lucide-link"></i>
                ${t('image_menu.edit_link', null, 'Edit link')}
            </div>
            <div class="image-menu-item" data-action="remove-link">
                <i class="lucide lucide-unlink"></i>
                ${t('image_menu.remove_link', null, 'Remove link')}
            </div>
        `;
    }

    // Delete at the end
    if (isSourceBackedMarkdownPreviewImage) {
        menuHTML += `
            <div class="image-menu-item" data-action="delete-image" style="color: #dc3545;">
                <i class="lucide lucide-trash-2"></i>
                ${t('image_menu.delete_image', null, 'Delete Image')}
            </div>
        `;
    }

    return menuHTML;
}

/**
 * Adjust the image menu position to stay within the viewport.
 * Must be called after the menu is appended to the DOM.
 * @param {HTMLElement} menu - The menu element (already in DOM)
 * @param {number} clickX - clientX of the original click
 * @param {number} clickY - clientY of the original click
 */
function adjustImageMenuPosition(menu, clickX, clickY) {
    const menuRect = menu.getBoundingClientRect();
    const viewportWidth = window.innerWidth;
    const viewportHeight = window.innerHeight;
    const padding = 8;
    const cursorOffset = 12;

    let left = clickX - (menuRect.width / 2);
    let top = clickY - menuRect.height - cursorOffset;

    if (top < padding) {
        top = clickY + cursorOffset;
    }

    if (top + menuRect.height > viewportHeight - padding) {
        top = Math.max(padding, viewportHeight - menuRect.height - padding);
    }

    left = Math.max(padding, Math.min(left, viewportWidth - menuRect.width - padding));

    menu.style.left = left + 'px';
    menu.style.top = top + 'px';
    menu.style.transform = 'none';
}

/**
 * Handle an action from the image context menu.
 * @param {string} action - The action identifier
 * @param {HTMLImageElement} img - The image element
 * @param {Event} e - The click event
 */
function handleImageMenuAction(action, img, e) {
    if (!action) return;

    if (action === 'view-large') {
        viewImageLarge(img.src);
    } else if (action === 'copy-image') {
        copyImageToClipboard(img);
    } else if (action === 'download') {
        downloadImage(img.src);
    } else if (action === 'edit-excalidraw') {
        const noteId = e.target.closest('.image-menu-item')?.getAttribute('data-note-id');
        if (noteId) {
            openExcalidrawNote(noteId);
        }
    } else if (action === 'edit-embedded-excalidraw') {
        const diagramId = e.target.closest('.image-menu-item')?.getAttribute('data-diagram-id');
        if (diagramId && window.openExcalidrawEditor) {
            openExcalidrawEditor(diagramId);
        }
    } else if (action === 'resize') {
        enableImageResize(img);
    } else if (action === 'toggle-border') {
        toggleImageBorder(img);
    } else if (action === 'toggle-border-no-padding') {
        toggleImageBorderNoPadding(img);
    } else if (action === 'delete-image') {
        deleteImage(img);
    } else if (action === 'add-link') {
        addOrEditImageLink(img);
    } else if (action === 'remove-link') {
        removeImageLink(img);
    }
}

/**
 * The image under an event target that the menu applies to, or null.
 * @param {EventTarget} target
 * @returns {HTMLImageElement|null}
 */
function getMenuImageFromTarget(target) {
    const img = target && target.closest ? target.closest('img') : null;
    if (!img || !img.src || img.src.trim() === '') return null;
    // Attachment cards have their own menu (js/note-attachment-menu.js)
    if (img.closest('.note-attachment-previews')) return null;
    // The first page of a PDF (js/pdf-preview.js) is a picture of an
    // attachment, not an image of the note: its link takes the attachment menu
    if (img.classList.contains('note-attachment-preview-pdf-image')) return null;
    if (img.classList.contains('note-attachment-preview-drawio-image')) return null;
    // Same for the preview an attachment card shows in the note: it takes the
    // attachment menu, with its "Preview size" slider, like the tiles above
    if (img.closest('figure.note-attachment-preview')) return null;
    return img;
}

/**
 * Touch screens have no right click, so a tap opens the menu there.
 */
function isTouchOnlyPointer() {
    return !!(window.matchMedia && window.matchMedia('(hover: none) and (pointer: coarse)').matches);
}

/**
 * Open an image's link in a new tab. Only web and mail links are followed.
 * @param {string} href
 */
function openImageLink(href) {
    let url;
    try {
        url = new URL(href, window.location.href);
    } catch (e) {
        return;
    }
    if (!/^(https?|mailto):$/.test(url.protocol)) return;
    window.open(url.href, '_blank', 'noopener');
}

/**
 * The address of the link an image is drawn in: its <a> in the preview. In
 * the editor's Live preview and Rich text views the picture is a widget that
 * the link's mark does not wrap, so the address is read in the source, where
 * the image is the whole text of its link ([![alt](src)](url)). Empty when
 * the image has no link.
 * @param {HTMLImageElement} img
 * @returns {string}
 */
function getImageLink(img) {
    const link = img.closest('a[href], [data-live-href]');
    if (link) return link.tagName === 'A' ? link.href : (link.getAttribute('data-live-href') || '');
    if (img.classList.contains('cm-live-image') && typeof window.getMarkdownImageLink === 'function') {
        const source = window.getMarkdownImageLink(img);
        return source && source.url ? source.url : '';
    }
    return '';
}

/**
 * The press of a left click on an image with a link: the click follows the
 * link, so the editor must not take the press first. In Live preview it put
 * the caret in the link, which showed its source in place of the picture.
 */
function handleLinkedImageMouseDown(event) {
    if (event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
    const img = getMenuImageFromTarget(event.target);
    if (!img || !img.closest('.noteentry') || !getImageLink(img)) return;
    event.preventDefault();
    event.stopPropagation();
}

/**
 * Left click on an image: follow its link in a new tab. Without a link the
 * click goes on like any other click, except on touch screens where it opens
 * the menu.
 */
function handleImageClick(event) {
    if (event.button !== 0) return;

    const img = getMenuImageFromTarget(event.target);
    if (!img) return;

    const link = getImageLink(img);
    if (link) {
        // Keeps the editor's link handling (and the browser) from acting on it too
        event.preventDefault();
        event.stopPropagation();
        event.stopImmediatePropagation();
        openImageLink(link);
        return;
    }

    if (isTouchOnlyPointer()) {
        showImageMenu(event, img);
    }
}

/**
 * Right click on an image: open the image menu instead of the browser's.
 */
function handleImageContextMenu(event) {
    const img = getMenuImageFromTarget(event.target);
    if (!img) return;

    showImageMenu(event, img);
}

/**
 * Show the image menu at the pointer
 * @param {MouseEvent} event - The click or contextmenu event
 * @param {HTMLImageElement} img - The image element
 */
function showImageMenu(event, img) {
    event.preventDefault();
    event.stopPropagation();
    event.stopImmediatePropagation();

    // Remove any existing image menu
    const existingMenu = document.querySelector('.image-menu');
    if (existingMenu) {
        removeImageMenu(existingMenu);
    }

    // Create menu element with built HTML
    const menu = document.createElement('div');
    menu.className = 'image-menu';
    menu.innerHTML = buildImageMenuHTML(img);

    // Position the menu at click coordinates
    const clickX = event.clientX;
    const clickY = event.clientY;

    menu.style.position = 'fixed';
    menu.style.left = clickX + 'px';
    menu.style.top = clickY + 'px';
    menu.style.transform = 'translate(-50%, -120%)'; // Center horizontally, position above cursor with more space
    menu.style.zIndex = '10000';

    document.body.appendChild(menu);

    // Adjust position if menu goes off-screen
    adjustImageMenuPosition(menu, clickX, clickY);

    // Handle menu item clicks
    menu.addEventListener('click', function (e) {
        const action = e.target.closest('.image-menu-item')?.getAttribute('data-action');

        handleImageMenuAction(action, img, e);
        removeImageMenu(menu);

        // Prevent event bubbling to avoid triggering the global click handler
        e.stopPropagation();
    });

    // Keep the browser menu away from the image menu itself
    menu.addEventListener('contextmenu', function (e) {
        e.preventDefault();
    });

    // Close on any press outside the menu (a right click elsewhere included) or Escape
    function closeMenu(e) {
        if (e.type === 'keydown' && e.key !== 'Escape') return;
        if (e.type === 'mousedown' && menu.contains(e.target)) return;
        removeImageMenu(menu);
        document.removeEventListener('mousedown', closeMenu, true);
        document.removeEventListener('keydown', closeMenu, true);
    }
    document.addEventListener('mousedown', closeMenu, true);
    document.addEventListener('keydown', closeMenu, true);
}

/**
 * View image in large modal
 */
function viewImageLarge(imageSrc) {
    if (imageSrc.startsWith('data:image/')) {
        // Handle base64 data URLs by creating a blob
        const mimeType = imageSrc.split(';')[0].split(':')[1];
        const base64Data = imageSrc.split(',')[1];
        const byteCharacters = atob(base64Data);
        const byteNumbers = new Array(byteCharacters.length);

        for (let i = 0; i < byteCharacters.length; i++) {
            byteNumbers[i] = byteCharacters.charCodeAt(i);
        }

        const byteArray = new Uint8Array(byteNumbers);
        const blob = new Blob([byteArray], { type: mimeType });
        const blobUrl = URL.createObjectURL(blob);

        // Open the blob URL in new tab
        window.open(blobUrl, '_blank');

        // Clean up the blob URL after a delay to let the new tab load
        setTimeout(() => {
            URL.revokeObjectURL(blobUrl);
        }, 60000);
    } else {
        // For regular URLs, open directly
        window.open(imageSrc, '_blank');
    }
}

/**
 * Copy an image to the clipboard, as the browser's own "Copy image" does,
 * which the image menu replaces. Clipboards take PNG everywhere, so the
 * image is redrawn as one.
 * @param {HTMLImageElement} img
 */
function copyImageToClipboard(img) {
    const t = window.t || ((key, params, fallback) => fallback);

    // The Clipboard API only exists over HTTPS (or localhost)
    if (!window.isSecureContext || !navigator.clipboard || typeof navigator.clipboard.write !== 'function' || typeof window.ClipboardItem !== 'function') {
        showImageCopyToast(t('image_menu.copy_blocked', null, 'The browser only lets Poznote copy images over HTTPS.'));
        return;
    }

    // The item gets a promise rather than the blob: Safari only accepts a
    // write started inside the click, and the redraw is asynchronous
    let item;
    try {
        item = new window.ClipboardItem({ 'image/png': getImagePngBlob(img) });
    } catch (e) {
        showImageCopyToast(t('image_menu.copy_failed', null, 'The image could not be copied.'));
        return;
    }

    navigator.clipboard.write([item]).then(function () {
        showImageCopyToast(t('image_menu.image_copied', null, 'Image copied'));
    }).catch(function (e) {
        console.debug('note-image-menu: copy failed:', e);
        showImageCopyToast(t('image_menu.copy_failed', null, 'The image could not be copied.'));
    });
}

/**
 * The image as a PNG blob. The image on the page is drawn first; one from
 * another site taints the canvas, and is fetched instead, which works when
 * that site allows it.
 * @param {HTMLImageElement} img
 * @returns {Promise<Blob>}
 */
async function getImagePngBlob(img) {
    if (!img.complete || !img.naturalWidth) {
        await img.decode();
    }
    try {
        return await drawImageAsPng(img, img.naturalWidth, img.naturalHeight, img);
    } catch (e) {
        if (!e || e.name !== 'SecurityError') throw e;
    }

    const response = await fetch(img.currentSrc || img.src, { mode: 'cors', credentials: 'omit' });
    if (!response.ok) throw new Error('HTTP ' + response.status);
    const blob = await response.blob();
    if (blob.type === 'image/png') return blob;
    const bitmap = await createImageBitmap(blob);
    try {
        return await drawImageAsPng(bitmap, bitmap.width, bitmap.height, img);
    } finally {
        bitmap.close();
    }
}

/**
 * Draw an image source on a canvas and read it back as PNG.
 * @param {CanvasImageSource} source
 * @param {number} width - Intrinsic width, 0 for an SVG without one
 * @param {number} height
 * @param {HTMLImageElement} img - The image on the page, for its shown size
 * @returns {Promise<Blob>}
 */
function drawImageAsPng(source, width, height, img) {
    // An SVG without a size of its own is copied at the size it is shown
    if (!width || !height) {
        const rect = img.getBoundingClientRect();
        const ratio = window.devicePixelRatio || 1;
        width = Math.round(rect.width * ratio);
        height = Math.round(rect.height * ratio);
    }
    if (!width || !height) {
        return Promise.reject(new Error('Image has no size'));
    }

    const canvas = document.createElement('canvas');
    canvas.width = width;
    canvas.height = height;
    canvas.getContext('2d').drawImage(source, 0, 0, width, height);

    return new Promise(function (resolve, reject) {
        // toBlob throws a SecurityError on a tainted canvas
        canvas.toBlob(function (blob) {
            if (blob) resolve(blob);
            else reject(new Error('Canvas export failed'));
        }, 'image/png');
    });
}

/**
 * Short message after a copy, in the toast the editor uses for its notices.
 * @param {string} message
 */
function showImageCopyToast(message) {
    let toast = document.getElementById('image-copy-toast');
    if (!toast) {
        toast = document.createElement('div');
        toast.id = 'image-copy-toast';
        toast.className = 'pz-toast pz-toast--message';
        toast.setAttribute('role', 'status');
        document.body.appendChild(toast);
    }
    toast.textContent = message;
    toast.classList.remove('pz-toast--hidden');
    toast.classList.add('pz-toast--visible');

    clearTimeout(showImageCopyToast.timer);
    showImageCopyToast.timer = setTimeout(function () {
        toast.classList.remove('pz-toast--visible');
        toast.classList.add('pz-toast--hidden');
    }, 2500);
}

/**
 * Download image
 */
function downloadImage(imageSrc) {
    // Determine filename based on image source
    let filename = 'image.png'; // Default
    if (imageSrc.includes('data:image/')) {
        // For base64 images, try to determine the format
        const mimeType = imageSrc.split(';')[0].split(':')[1];
        if (mimeType === 'image/jpeg') filename = 'image.jpg';
        else if (mimeType === 'image/png') filename = 'image.png';
        else if (mimeType === 'image/gif') filename = 'image.gif';
        else if (mimeType === 'image/webp') filename = 'image.webp';
    } else {
        // For regular URLs, extract filename from URL
        try {
            const url = new URL(imageSrc);
            const pathname = url.pathname;
            filename = pathname.substring(pathname.lastIndexOf('/') + 1) || 'image.png';
        } catch (e) {
            filename = 'image.png';
        }
    }

    // Create download link
    const link = document.createElement('a');
    link.href = imageSrc;
    link.download = filename;
    document.body.appendChild(link);
    link.click();
    document.body.removeChild(link);
}
