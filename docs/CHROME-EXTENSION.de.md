<!-- lang-selector -->
<p align="center">
  <a href="CHROME-EXTENSION.md">English</a> ·
  <a href="CHROME-EXTENSION.fr.md">Français</a> ·
  <b>Deutsch</b> ·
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

# Poznote Chrome-Erweiterung

**Poznote URL Saver** ist eine Browsererweiterung, die die aktuelle Seite mit einem Klick in Ihrer Poznote-Instanz speichert: ihre Adresse, allein oder mit einem Screenshot, als neue Notiz oder am Ende einer bestehenden Notiz.

<p align="center">
  <img src="../images/chrome-extension.png" alt="Poznote Chrome Extension" width="50%">
</p>

Installieren Sie die Erweiterung direkt aus dem Chrome Web Store: [Erweiterung installieren](https://chromewebstore.google.com/detail/bmjclfamahegmgillaghhmnbkjebipbh?utm_source=item-share-cb)

## Mit Ihrer Instanz verbinden

1. Öffnen Sie in Poznote **Einstellungen > App-Passwörter**, erstellen Sie eines, das Sie nach der Erweiterung benennen, und kopieren Sie das angezeigte Geheimnis. Es wird nur ein einziges Mal angezeigt.
2. Klicken Sie auf das Symbol der Erweiterung und dann auf **Connect**. Ihre Einstellungsseite öffnet sich in einem Tab.
3. Geben Sie die **Poznote address** (z. B. `https://notes.example.com`), Ihren **Username** und das soeben kopierte **App password** ein, klicken Sie auf **Connect** und erlauben Sie der Erweiterung den Zugriff auf Ihre Instanz, wenn Chrome danach fragt.
4. Wählen Sie den **Workspace** und optional den **Folder**, in dem neue Notizen landen sollen. Die Auswahl wird sofort gespeichert.

Um diese Einstellungen später zu ändern, klicken Sie oben in der Erweiterung auf das Zahnradsymbol.

Die Adresse Ihrer Instanz daneben ist ein Link: Ein Klick öffnet Poznote in einem neuen Tab, über http oder https, so wie Sie die Adresse in den Einstellungen eingegeben haben.

Die Erweiterung erscheint in der Sprache von Chrome, wenn diese Englisch, Französisch, Deutsch, Spanisch, Portugiesisch, Russisch, Koreanisch, vereinfachtes Chinesisch, Japanisch, Katalanisch oder Niederländisch ist, sonst auf Englisch.

Ihr Kontopasswort funktioniert hier ebenfalls, doch für eine Erweiterung ist ein App-Passwort die bessere Wahl: Es erreicht nur die API, nie die Weboberfläche oder Ihre Kontoeinstellungen, es ist auf Ihr eigenes Profil beschränkt, und wenn Sie es in Poznote widerrufen, ist die Erweiterung getrennt, ohne dass sich sonst etwas ändert. Die vollständige Liste der Einschränkungen finden Sie unter [App-Passwörter](README.de.md#app-passwörter).

> **Wenn Ihre Instanz nur SSO erlaubt,** ist ein App-Passwort die einzige Möglichkeit, die Erweiterung zu verbinden: Das Anmeldeformular, das die Erweiterung benötigt, existiert für Ihr Konto nicht. Erstellen Sie eines unter **Einstellungen > App-Passwörter**, genau wie oben beschrieben.

## Eine Seite speichern

Klicken Sie auf der Seite, die Sie behalten möchten, auf das Symbol der Erweiterung und wählen Sie das Ziel:

- **New note** erstellt eine Notiz mit dem Namen der Seite. Vor dem Speichern können Sie direkt im Popup ihren **Title** ändern, **Tags** hinzufügen (durch Kommas getrennt, bereits verwendete Tags werden beim Tippen vorgeschlagen) sowie den Arbeitsbereich und den Ordner wählen. Diese Auswahl wird gespeichert: Auch die nächsten neuen Notizen landen dort.
- **Existing note** fügt die Seite am Ende einer Notiz ein, die Sie in der Liste auswählen. Die Liste zeigt Ihre neuesten Notizen und durchsucht sie während der Eingabe. Sie enthält die Notizen des in den Einstellungen gewählten Arbeitsbereichs; aktivieren Sie **All workspaces**, um eine Notiz aus jedem Arbeitsbereich zu wählen. Die Erweiterung merkt sich diese Notiz für die nächste Seite, sodass das Sammeln von Links in einer Leseliste nur einen Klick pro Seite braucht. HTML- und Markdown-Notizen können Seiten aufnehmen.

Klicken Sie dann auf **Save link**, um die Adresse der Seite zu speichern, oder auf **Screenshot**, um die Adresse gefolgt von einem Bild des sichtbaren Seitenbereichs zu speichern. Die Bestätigung enthält einen Link, der die Notiz in Poznote öffnet.

**Save page text** speichert den Text der Seite selbst, in Markdown umgewandelt, unter ihrer Adresse und dem Speicherdatum: nur den Hauptinhalt, ohne Menüs, Seitenleisten oder Fußzeilen, mit Überschriften, Listen, Links, Tabellen, Codeblöcken und Bildern. Markieren Sie zuerst Text, wird der Knopf zu **Save selection** und speichert nur diesen Teil. Eine so erstellte neue Notiz ist eine Markdown-Notiz; an eine bestehende Notiz angehängt, wird der Text im Format dieser Notiz geschrieben. Da der Text in Ihrem Browser gelesen wird, funktioniert das auch für Seiten hinter einer Anmeldung, der Text bleibt in der Notiz, wenn die Seite verschwindet, und die Suche von Poznote, die API und der MCP-Server können damit arbeiten.

**Bilder:** Die Bilder des gespeicherten Textes werden als Anhänge in der Notiz abgelegt und bleiben so erhalten, auch wenn die Website sie entfernt. Das ist standardmäßig eingeschaltet; die Karte **Images of saved pages** in den Einstellungen der Erweiterung schaltet es aus und legt eine maximale Größe pro Bild fest, ein größeres Bild behält seinen Link zur Website. Viele Websites liefern ihre Bilder von einer anderen Adresse aus: Um auch diese zu speichern, klicken Sie in dieser Karte auf **Allow images from other sites** und bestätigen die Anfrage von Chrome, die der Erweiterung erlaubt, Bilder auf jeder Website zu lesen. Ohne sie behalten diese Bilder ihren Link, und die Erweiterung weist nach dem Speichern darauf hin. Bis zu 30 Bilder und 25 MB pro Speichervorgang, in PNG, JPEG, GIF oder WebP (ein SVG behält seinen Link).

**Ohne die Erweiterung zu öffnen:** Klicken Sie mit der rechten Maustaste auf eine Seite, einen Link, ein Bild oder markierten Text und wählen Sie den passenden Eintrag **Save … to Poznote**. Er speichert den Link der Seite, den angeklickten Link, das Bild (in der Notiz abgelegt, wenn die Website der Erweiterung das Lesen erlaubt, sonst von der Website angezeigt) oder die Auswahl als Markdown. Das Tastenkürzel **Alt+Shift+S** speichert den Link der Seite, **Alt+Shift+O** öffnet die Erweiterung; ein drittes Kürzel, das die Auswahl oder den Seitentext speichert, hat standardmäßig keine Taste. Ändern Sie sie auf der Chrome-Seite `chrome://extensions/shortcuts`, die auch über **Change the shortcuts** in den Einstellungen der Erweiterung erreichbar ist. Gespeichert wird dort, wo die Erweiterung zuletzt verwendet wurde: in der unter **Existing note** gewählten Notiz, wenn dieser Reiter aktiv war, sonst in einer neuen Notiz im Arbeitsbereich und Ordner der Einstellungen. Das Symbol der Erweiterung zeigt das Ergebnis, ein ✓ bei Erfolg und ein ! bei einem Fehler, mit dem Grund im Tooltip.
