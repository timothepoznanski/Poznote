<!-- lang-selector -->
<p align="center">
  <a href="CHROME-EXTENSION.md">English</a> ·
  <b>Français</b> ·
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

# Extension Chrome Poznote

**Poznote URL Saver** est une extension de navigateur qui enregistre la page courante dans votre instance Poznote en un clic : son adresse, seule ou suivie d'une capture d'écran, dans une nouvelle note ou à la fin d'une note existante.

<p align="center">
  <img src="../images/chrome-extension.png" alt="Poznote Chrome Extension" width="50%">
</p>

Installez l'extension directement depuis le Chrome Web Store : [Installer l'extension](https://chromewebstore.google.com/detail/bmjclfamahegmgillaghhmnbkjebipbh?utm_source=item-share-cb)

## Connecter l'extension à votre instance

1. Dans Poznote, ouvrez **Paramètres > Mots de passe d'application**, créez-en un portant le nom de l'extension et copiez le secret affiché. Il n'est affiché qu'une seule fois.
2. Cliquez sur l'icône de l'extension, puis sur **Connect**. Sa page de réglages s'ouvre dans un onglet.
3. Renseignez la **Poznote address** (par exemple `https://notes.example.com`), votre **Username** et l'**App password** que vous venez de copier, puis cliquez sur **Connect** et autorisez l'extension à joindre votre instance quand Chrome le demande.
4. Choisissez le **Workspace**, et éventuellement le **Folder**, où les nouvelles notes doivent arriver. Le choix est enregistré aussitôt.

Pour modifier ces réglages plus tard, cliquez sur la roue dentée en haut de l'extension.

L'adresse de votre instance, affichée juste à côté, est un lien : cliquez dessus pour ouvrir Poznote dans un nouvel onglet, en http ou en https comme vous l'avez saisie dans les réglages.

L'extension s'affiche dans la langue de Chrome si c'est l'anglais, le français, l'allemand, l'espagnol, le portugais, le russe, le coréen, le chinois simplifié, le japonais, le catalan ou le néerlandais, et en anglais sinon.

Le mot de passe de votre compte fonctionne aussi ici, mais un mot de passe d'application est un meilleur choix pour une extension : il n'atteint que l'API, jamais l'interface web ni les paramètres de votre compte, il est limité à votre propre profil, et le révoquer dans Poznote coupe l'accès de l'extension sans rien changer d'autre. Consultez [Mots de passe d'application](README.fr.md#mots-de-passe-dapplication) pour la liste complète des limites.

> **Si votre instance est en SSO uniquement,** un mot de passe d'application est le seul moyen de connecter l'extension : le formulaire de connexion dont l'extension a besoin n'existe pas pour votre compte. Créez-en un depuis **Paramètres > Mots de passe d'application** exactement comme ci-dessus.

## Enregistrer une page

Cliquez sur l'icône de l'extension sur la page à garder, puis choisissez sa destination :

- **New note** crée une note qui porte le nom de la page. Avant d'enregistrer, vous pouvez modifier son **Title**, ajouter des **Tags** (séparés par des virgules, les tags que vous utilisez déjà sont proposés pendant la saisie) et choisir l'espace de travail et le dossier où elle va, directement dans la fenêtre de l'extension. Ce choix est retenu : les nouvelles notes suivantes y vont aussi.
- **Existing note** ajoute la page à la fin d'une note choisie dans la liste, qui affiche vos dernières notes et les recherche au fil de la frappe. Elle montre les notes de l'espace de travail choisi dans les réglages ; activez **All workspaces** pour choisir une note dans n'importe quel espace. L'extension retient cette note pour la page suivante : rassembler des liens dans une même liste de lecture ne demande qu'un clic par page. Les notes HTML et Markdown peuvent recevoir des pages.

Cliquez ensuite sur **Save link** pour enregistrer l'adresse de la page, ou sur **Screenshot** pour enregistrer l'adresse suivie d'une image de la partie visible de la page. La confirmation contient un lien qui ouvre la note dans Poznote.

**Save page text** enregistre le texte de la page elle-même, converti en Markdown, sous son adresse et la date d'enregistrement : le contenu principal seulement, sans menus, colonnes latérales ni pied de page, avec ses titres, listes, liens, tableaux, blocs de code et images. Sélectionnez d'abord du texte et le bouton devient **Save selection**, qui n'enregistre que cette partie. Une nouvelle note créée ainsi est une note Markdown ; ajouté à une note existante, le texte est écrit dans le format de cette note. Le texte étant lu dans votre navigateur, cela marche pour les pages qui demandent une connexion, il reste dans la note si la page disparaît, et la recherche de Poznote, l'API et le serveur MCP peuvent l'exploiter.

**Images :** les images du texte enregistré sont stockées dans la note en pièces jointes, elles restent donc même si le site les retire. C'est activé par défaut ; la carte **Images of saved pages** des réglages de l'extension le désactive et fixe une taille maximale par image, une image plus grande gardant son lien vers le site. Beaucoup de sites servent leurs images depuis une autre adresse : pour les enregistrer aussi, cliquez sur **Allow images from other sites** dans cette carte et acceptez la demande de Chrome, qui autorise l'extension à lire les images de n'importe quel site. Sans cela, ces images gardent leur lien, et l'extension le signale après l'enregistrement. Jusqu'à 30 images et 25 Mo par enregistrement, en PNG, JPEG, GIF ou WebP (un SVG garde son lien).

**Sans ouvrir l'extension :** faites un clic droit sur une page, un lien, une image ou un texte sélectionné et choisissez l'entrée **Save … to Poznote** correspondante. Elle enregistre le lien de la page, le lien cliqué, l'image (stockée dans la note quand le site laisse l'extension la lire, sinon affichée depuis le site) ou la sélection en Markdown. Le raccourci clavier **Alt+Shift+S** enregistre le lien de la page et **Alt+Shift+O** ouvre l'extension ; un troisième raccourci, qui enregistre la sélection ou le texte de la page, n'a pas de touche par défaut. Modifiez-les sur la page `chrome://extensions/shortcuts` de Chrome, accessible aussi depuis **Change the shortcuts** dans les paramètres de l'extension. Ces enregistrements vont là où l'extension a servi la dernière fois : la note choisie sous **Existing note** quand c'était cet onglet qui était actif, sinon une nouvelle note dans l'espace de travail et le dossier des paramètres. L'icône de l'extension indique le résultat, un ✓ quand c'est réussi et un ! sinon, avec la raison dans son infobulle.
