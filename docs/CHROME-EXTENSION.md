<!-- lang-selector -->
<p align="center">
  <b>English</b> ·
  <a href="CHROME-EXTENSION.fr.md">Français</a> ·
  <a href="CHROME-EXTENSION.de.md">Deutsch</a> ·
  <a href="CHROME-EXTENSION.es.md">Español</a> ·
  <a href="CHROME-EXTENSION.pt.md">Português</a> ·
  <a href="CHROME-EXTENSION.ru.md">Русский</a> ·
  <a href="CHROME-EXTENSION.zh-cn.md">简体中文</a> ·
  <a href="CHROME-EXTENSION.ko.md">한국어</a> ·
  <a href="CHROME-EXTENSION.ja.md">日本語</a> ·
  <a href="CHROME-EXTENSION.ca.md">Català</a> ·
  <a href="CHROME-EXTENSION.nl.md">Nederlands</a> ·
  <a href="CHROME-EXTENSION.vi.md">Tiếng Việt</a>
</p>
<!-- /lang-selector -->

# Poznote Chrome Extension

The **Poznote URL Saver** is a browser extension that saves the current page to your Poznote instance in one click: its address, its address with a screenshot, or its text as Markdown, as a new note or at the end of a note you already have.

<p align="center">
  <img src="../images/chrome-extension.png" alt="Poznote Chrome Extension" width="50%">
</p>

Install the extension directly from the Chrome Web Store: [Install extension](https://chromewebstore.google.com/detail/bmjclfamahegmgillaghhmnbkjebipbh?utm_source=item-share-cb)

## Connecting it to your instance

1. In Poznote, open **Settings > App passwords**, create one named after the extension, and copy the secret it shows. It is displayed once.
2. Click the extension's icon, then **Connect**. Its settings page opens in a tab.
3. Fill in the **Poznote address** (e.g. `https://notes.example.com`), your **Username** and the **App password** you just copied, then click **Connect** and allow the extension to reach your instance when Chrome asks.
4. Pick the **Workspace**, and optionally the **Folder**, where new notes should land. The choice is saved as you make it.

To change any of this later, click the gear icon at the top of the extension.

The address of your instance, shown next to it, is a link: click it to open Poznote in a new tab, over http or https as you typed it in the settings.

The extension speaks Chrome's language when it is English, French, German, Spanish, Portuguese, Russian, Korean, Simplified Chinese, Japanese, Catalan or Dutch, and English otherwise.

Your account password works here too, but an app password is the better credential for an extension: it reaches the API only, never the web interface or your account settings, it is limited to your own profile, and revoking it in Poznote cuts the extension off without changing anything else. See [App Passwords](../README.md#app-passwords) for the full list of limits.

> **If your instance is SSO-only,** an app password is the only way to connect the extension: the sign-in form the extension needs does not exist for your account. Create one from **Settings > App passwords** exactly as above.

## Saving a page

Click the extension's icon on the page you want to keep, then choose where it goes:

- **New note** creates a note named after the page. Before saving, you can change its **Title**, add **Tags** (separated by commas, the tags you already use are suggested as you type) and pick the workspace and folder it goes to, right in the popup. That choice is remembered: the next new notes go there too.
- **Existing note** adds the page at the end of a note you pick in the list, which shows your latest notes and searches them as you type. It lists the notes of the workspace picked in the settings; turn on **All workspaces** to pick a note anywhere. The extension remembers that note for the next page, so collecting links in a single reading list takes one click per page. HTML and Markdown notes can receive pages.

Then click **Save link** to save the page's address, or **Screenshot** to save the address followed by a picture of the visible part of the page. The confirmation has a link that opens the note in Poznote.

**Save page text** saves the text of the page itself, converted to Markdown, below its address and the date it was saved: the main content only, without menus, sidebars or footers, with its headings, lists, links, tables, code blocks and images. Select some text first and the button becomes **Save selection**, which saves only that part. A new note made this way is a Markdown note; added to an existing note, the text is written in that note's format. Because the text is read in your browser, it works for pages behind a login, it stays in the note if the page disappears, and Poznote's search, the API and the MCP server can work on it.

**Images:** the images of the saved text are stored in the note as attachments, so they stay even if the site removes them. This is on by default; the **Images of saved pages** card of the extension's settings turns it off and sets a maximum size per image, a larger image keeping its link to the site. Many sites serve their images from another address: to save those too, click **Allow images from other sites** in that card and accept Chrome's request, which lets the extension read images on any site. Without it, those images keep their link, and the extension says so after saving. Up to 30 images and 25 MB per save, in PNG, JPEG, GIF or WebP (an SVG keeps its link).

**Without opening the extension:** right-click a page, a link, an image or some selected text and choose the matching **Save … to Poznote** entry. It saves the page's link, the link you clicked, the image (stored in the note when the site lets the extension read it, otherwise shown from the site) or the selection as Markdown. The keyboard shortcut **Alt+Shift+S** saves the page's link and **Alt+Shift+O** opens the extension; a third shortcut, which saves the selection or the page text, has no key by default. Change them on Chrome's `chrome://extensions/shortcuts` page, also reachable from **Change the shortcuts** in the extension's settings. These saves go where the extension was last used: the note picked under **Existing note** when that tab was the one in use, a new note in the workspace and folder of the settings otherwise. The extension's icon shows the outcome, a ✓ when it worked and a ! when it did not, with the reason in its tooltip.
