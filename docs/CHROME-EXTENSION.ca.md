<!-- lang-selector -->
<p align="center">
  <a href="CHROME-EXTENSION.md">English</a> ·
  <a href="CHROME-EXTENSION.fr.md">Français</a> ·
  <a href="CHROME-EXTENSION.de.md">Deutsch</a> ·
  <a href="CHROME-EXTENSION.es.md">Español</a> ·
  <a href="CHROME-EXTENSION.pt.md">Português</a> ·
  <a href="CHROME-EXTENSION.ru.md">Русский</a> ·
  <a href="CHROME-EXTENSION.zh-cn.md">简体中文</a> ·
  <a href="CHROME-EXTENSION.ko.md">한국어</a> ·
  <a href="CHROME-EXTENSION.ja.md">日本語</a> ·
  <b>Català</b> ·
  <a href="CHROME-EXTENSION.nl.md">Nederlands</a> ·
  <a href="CHROME-EXTENSION.vi.md">Tiếng Việt</a>
</p>
<!-- /lang-selector -->

# Extensió del Poznote per al Chrome

**Poznote URL Saver** és una extensió del navegador que desa la pàgina actual a la vostra instància del Poznote amb un sol clic: la seva adreça, o l'adreça amb una captura de pantalla, com a nota nova o al final d'una nota que ja teniu.

<p align="center">
  <img src="../images/chrome-extension.png" alt="Extensió de Poznote per al Chrome" width="50%">
</p>

Instal·leu l'extensió directament des de la Chrome Web Store: [Instal·la l'extensió](https://chromewebstore.google.com/detail/bmjclfamahegmgillaghhmnbkjebipbh?utm_source=item-share-cb)

## Connexió amb la vostra instància

1. Al Poznote, obriu **Paràmetres > Contrasenyes d'aplicació**, creeu-ne una amb el nom de l'extensió i copieu el secret que mostra. Només es mostra una vegada.
2. Feu clic a la icona de l'extensió i, després, a **Connecta**. La pàgina de paràmetres de l'extensió s'obre en una pestanya.
3. Introduïu l'**Adreça del Poznote** (p. ex. `https://notes.example.com`), el vostre **Nom d'usuari** i la **Contrasenya d'aplicació** que acabeu de copiar, feu clic a **Connecta** i permeteu que l'extensió accedeixi a la instància quan el Chrome us ho demani.
4. Trieu l'**Espai de treball** i, opcionalment, la **Carpeta** on s'han de desar les notes noves. L'elecció es desa a mesura que la feu.

Per canviar-ho més endavant, feu clic a la icona de l'engranatge de la part superior de l'extensió.

L'adreça de la instància, que es mostra al costat, és un enllaç: feu-hi clic per obrir el Poznote en una pestanya nova, amb http o https tal com l'heu escrita als paràmetres.

L'extensió es mostra en la llengua del Chrome si és l'anglès, el francès, l'alemany, el castellà, el portuguès, el rus, el coreà, el xinès simplificat, el japonès, el català o el neerlandès, i en anglès en els altres casos.

La contrasenya del compte també funciona aquí, però una contrasenya d'aplicació és la millor credencial per a una extensió: només dona accés a l'API, mai a la interfície web ni als paràmetres del compte, es limita al vostre perfil i, si la revoqueu al Poznote, l'extensió queda desconnectada sense canviar res més. Vegeu [Contrasenyes d'aplicació](README.ca.md#contrasenyes-daplicació) per a la llista completa de límits.

> **Si la vostra instància només fa servir SSO,** una contrasenya d'aplicació és l'única manera de connectar l'extensió: el formulari d'inici de sessió que necessita l'extensió no existeix per al vostre compte. Creeu-ne una des de **Paràmetres > Contrasenyes d'aplicació** tal com s'ha explicat més amunt.

## Desament d'una pàgina

Feu clic a la icona de l'extensió a la pàgina que voleu conservar i trieu on va:

- **Nota nova** crea una nota amb el nom de la pàgina. Abans de desar, podeu canviar-ne el **Títol**, afegir-hi **Etiquetes** (separades per comes, mentre escriviu se us proposen les etiquetes que ja feu servir) i triar l'espai de treball i la carpeta de destinació, directament a la finestra de l'extensió. Aquesta tria es recorda: les notes noves següents també hi van.
- **Nota existent** afegeix la pàgina al final d'una nota que trieu a la llista, que mostra les notes més recents i les cerca a mesura que escriviu. Llista les notes de l'espai de treball triat als paràmetres; activeu **Tots els espais de treball** per triar una nota de qualsevol lloc. L'extensió recorda aquesta nota per a la pàgina següent, de manera que recollir enllaços en una sola llista de lectura costa un clic per pàgina. Les notes HTML i Markdown poden rebre pàgines.

Després, feu clic a **Desa l'enllaç** per desar l'adreça de la pàgina, o a **Captura de pantalla** per desar l'adreça seguida d'una imatge de la part visible de la pàgina. La confirmació inclou un enllaç que obre la nota al Poznote.

**Desa el text** desa el text de la mateixa pàgina, convertit a Markdown, sota la seva adreça i la data en què s'ha desat: només el contingut principal, sense menús, barres laterals ni peus de pàgina, amb els títols, les llistes, els enllaços, les taules, els blocs de codi i les imatges. Si abans seleccioneu un text, el botó passa a ser **Desa la selecció** i desa només aquesta part. Una nota nova creada així és una nota Markdown; afegit a una nota existent, el text s'escriu en el format d'aquesta nota. Com que el text es llegeix al navegador, funciona amb pàgines que demanen iniciar sessió, es queda a la nota encara que la pàgina desaparegui, i la cerca del Poznote, l'API i el servidor MCP hi poden treballar.

**Imatges:** les imatges del text desat es guarden a la nota com a fitxers adjunts, de manera que hi continuen encara que el lloc les retiri. Està activat per defecte; la targeta **Imatges de les pàgines desades** de la configuració de l'extensió el desactiva i fixa una mida màxima per imatge, i una imatge més gran conserva el seu enllaç al lloc. Molts llocs serveixen les imatges des d'una altra adreça: per desar-les també, feu clic a **Permet les imatges d'altres llocs** en aquesta targeta i accepteu la petició de Chrome, que permet a l'extensió llegir imatges de qualsevol lloc. Sense això, aquestes imatges conserven el seu enllaç, i l'extensió ho indica després de desar. Fins a 30 imatges i 25 MB per desada, en PNG, JPEG, GIF o WebP (un SVG conserva el seu enllaç).

**Sense obrir l'extensió:** feu clic amb el botó dret en una pàgina, un enllaç, una imatge o un text seleccionat i trieu l'entrada **Desa … al Poznote** corresponent. Desa l'enllaç de la pàgina, l'enllaç on heu fet clic, la imatge (guardada a la nota si el lloc deixa que l'extensió la llegeixi, si no es mostra des del lloc) o la selecció en Markdown. La drecera de teclat **Alt+Shift+S** desa l'enllaç de la pàgina i **Alt+Shift+O** obre l'extensió; una tercera drecera, que desa la selecció o el text de la pàgina, no té cap tecla per defecte. Canvieu-les a la pàgina `chrome://extensions/shortcuts` del Chrome, a la qual també s'arriba des de **Canvia les dreceres** als paràmetres de l'extensió. Aquests desaments van on es va fer servir l'extensió per última vegada: a la nota triada a **Nota existent** si era la pestanya en ús, si no en una nota nova a l'espai de treball i la carpeta dels paràmetres. La icona de l'extensió mostra el resultat, un ✓ quan ha funcionat i un ! quan no, amb el motiu al rètol de la icona.
